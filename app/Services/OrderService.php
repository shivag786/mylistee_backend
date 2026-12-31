<?php

namespace App\Services;

use App\Enums\CoinSource;
use App\Enums\KitchenStatus;
use App\Enums\NotificationType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\RewardStatus;
use App\Enums\ServiceType;
use App\Models\Business;
use App\Models\BusinessServiceSetting;
use App\Models\BusinessTable;
use App\Models\Combo;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Reward;
use App\Models\User;
use App\Services\Payouts\RouteService;
use App\Services\WhatsApp\NextVisitService;
use App\Services\WhatsApp\WhatsAppEventService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Order lifecycle (Phase 7.5). A customer confirms a one-shop cart into an
 * order; the owner confirms, marks it paid, and completes it. Wallet coins may
 * be spent at checkout and are earned back on payment.
 *
 * An order paid online is placed in AwaitingPayment and handed to
 * OrderPaymentService; it reaches the shop only once the money lands.
 */
class OrderService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly LoyaltyService $loyalty,
        private readonly OrderPaymentService $payments,
        private readonly StockService $stock,
        private readonly RewardService $rewards,
        private readonly PlatformFeeService $fees,
        private readonly OrderAlertService $alerts,
        private readonly WhatsAppEventService $whatsapp,
        private readonly TaxService $tax,
        private readonly OwnerAlertService $ownerAlerts,
        private readonly ModuleUsageService $usage,
        private readonly RawStockService $raw,
        private readonly KhataService $khata,
    ) {}

    /**
     * Place an order. `$items` is `[{type: 'product'|'combo', id: uuid, quantity}]`.
     * Prices are snapshotted from the current effective price / combo price.
     *
     * The service context (mode / table / address) is an additive layer: it never
     * changes how items, coins, or the token work — only how the order is served.
     *
     * @param  array<int, array{type: string, id: string, quantity?: int, variant?: string|null, addons?: list<string>|null}>  $items
     *
     * @throws ValidationException
     */
    public function place(
        Business $business,
        User $customer,
        array $items,
        int $coinsToUse = 0,
        ?string $note = null,
        ?ServiceType $serviceType = null,
        ?string $tableUuid = null,
        ?string $serviceAddress = null,
        ?string $paymentChoice = null,
        ?string $couponCode = null,
        ?array $delivery = null,
        ?string $pickupAt = null,
        bool $tableScanned = false,
    ): Order {
        if ($items === []) {
            throw ValidationException::withMessages(['items' => ['Your cart is empty.']]);
        }

        if ($business->isTemporarilyClosed()) {
            $until = $business->closed_until->timezone(config('app.business_timezone'))->format('d M, h:i A');
            throw ValidationException::withMessages(['business' => ["{$business->name} is closed until {$until}."]]);
        }
        if (! $business->takesFrom(filled($tableUuid), $tableScanned)) {
            if (filled($tableUuid)) {
                throw ValidationException::withMessages(['business' => ["{$business->name} is not taking orders from the table QR right now. Please order with the staff."]]);
            }
            throw ValidationException::withMessages(['business' => ["{$business->name} is not taking orders right now. Please try again a little later."]]);
        }

        [$serviceType, $table, $serviceAddress] = $this->resolveService($business, $serviceType, $tableUuid, $serviceAddress);
        $delivery = $serviceType === ServiceType::Delivery ? $this->resolveDelivery($customer, $delivery ?? []) : [];
        $deliveryFee = $serviceType === ServiceType::Delivery ? $business->deliveryFee() : 0.0;
        $pickupTime = $this->pickupTime($business, $serviceType, $pickupAt);

        // No choice sent means a client from before online payment existed: cash,
        // exactly as every order was until now. split() refuses it with a clear
        // message if this shop no longer takes cash.
        $paymentChoice ??= OrderPaymentService::CHOICE_COD;

        return DB::transaction(function () use ($business, $customer, $items, $coinsToUse, $note, $serviceType, $table, $serviceAddress, $deliveryFee, $paymentChoice, $couponCode, $delivery, $pickupTime): Order {
            $priced = $this->priceItems($business, $items);
            $subtotal = $priced['subtotal'];

            // The shop's automatic bill discount, then the one coupon applied.
            ['billDiscount' => $billDiscount, 'coupon' => $coupon, 'couponDiscount' => $couponDiscount]
                = $this->discounts($business, $customer, $subtotal, $couponCode);
            $discounted = round($subtotal - $billDiscount - $couponDiscount, 2);

            // Apply wallet coins — capped by the balance, the bill's worth, and
            // what the cart's combos accept (0 ⇒ no coins can be spent on this order).
            $coinValue = max(1, (int) config('loyalty.coin_value', 1));
            $balance = $this->loyalty->balanceForBusiness($customer, $business);
            $maxCoins = (int) min($balance, floor($discounted / $coinValue), $priced['comboCoinCap']);
            $coinsUsed = max(0, min($coinsToUse, $maxCoins));
            $coinDiscount = round($coinsUsed * $coinValue, 2);

            // GST, service charge and round-off, when the shop bills that way.
            $bill = $this->tax->compute($business, self::taxLines($priced['lines']), $billDiscount + $couponDiscount + $coinDiscount, $deliveryFee, $this->tax->modeFor($business));
            $total = $bill['total'];
            ['online' => $online, 'fee' => $fee] = $this->payments->split($business, $total, $paymentChoice);
            // Listee's cut comes out of the shop's share, not the customer's bill.
            $fees = $this->fees->split($total, $online);

            // Anything to collect online holds the order back until it lands.
            $awaitingPayment = $online > 0;

            // The customer goes to their UPI app next; the shop checks its bank.
            $byUpi = $paymentChoice === OrderPaymentService::CHOICE_UPI && $total > 0
                ? app(UpiPaymentService::class)->asked($total)
                : [];

            // Refuses the order (with "Only N left") when a counted product is short.
            $stockTaken = $this->stock->deduct($priced['stockNeeds']);

            $order = Order::create([
                'token' => $this->uniqueToken($business),
                // Numbered when it reaches the shop (an online order: once paid).
                'serial' => $awaitingPayment ? null : Order::nextSerialFor($business->id),
                'business_id' => $business->id,
                'customer_id' => $customer->id,
                'table_id' => $table?->id,
                'status' => $awaitingPayment ? OrderStatus::AwaitingPayment : OrderStatus::Placed,
                'payment_choice' => $paymentChoice,
                ...$byUpi,
                'online_amount' => $online,
                'convenience_fee' => $fee,
                'platform_fee' => $fees['platform'],
                'gateway_fee' => $fees['gateway'],
                'vendor_earning' => $fees['vendor'],
                'service_type' => $serviceType,
                'subtotal' => $subtotal,
                'bill_discount' => $billDiscount,
                'coupon_id' => $coupon?->id,
                'coupon_discount' => $couponDiscount,
                'coins_used' => $coinsUsed,
                'coin_discount' => $coinDiscount,
                'total' => $total,
                'delivery_fee' => $deliveryFee,
                'coins_earned' => $priced['coinsEarned'],
                'stock_deducted' => $stockTaken === [] ? null : $stockTaken,
                'note' => $note,
                'service_address' => $serviceAddress,
                'delivery_phone' => $delivery['phone'] ?? null,
                'delivery_lat' => $delivery['lat'] ?? null,
                'delivery_lng' => $delivery['lng'] ?? null,
                'pickup_at' => $pickupTime,
                'placed_at' => Carbon::now(),
            ] + TaxService::orderColumns($bill));

            foreach (self::withTax($priced['lines'], $bill) as $line) {
                $order->items()->create($line);
            }
            // The recipes' raw materials come off the kitchen's stock.
            $this->raw->takeForOrder($order);

            if ($coupon !== null) {
                $this->rewards->redeem($coupon, $order, $customer, $couponDiscount);
            }

            if ($coinsUsed > 0) {
                $this->loyalty->spend($customer, $coinsUsed, $business, $order, "Paid with coins on order {$order->token}");
            }

            // An order waiting on its online payment is not an order for the shop
            // yet -- OrderPaymentService notifies them when the money lands.
            if (! $awaitingPayment) {
                $this->alerts->newOrder($order, $byUpi !== [] && ! $business->serviceSetting?->upi_auto_paid ? 'Paying by UPI. Check your bank for '.OwnerAlertService::money($total).'.' : null);
            }

            return $order->load('items');
        });
    }

    /**
     * A walk-in order the shop takes at the counter. Priced like any order (the
     * shop's bill discount applies); no coins, and the name said at the counter
     * goes in `customer_label`. The customer's mobile is kept on the order and,
     * when it belongs to a Listee account, links the order to it so the shop's
     * coupons for that customer can be applied and loyalty counts the visit.
     * The shop took it, so it starts accepted and goes to the kitchen; paid
     * straight away when [$paidWith] is given. Taken even with online orders
     * paused — the customer is standing there.
     *
     * @param  array<int, array{type: string, id: string, quantity?: int, variant?: string|null, addons?: list<string>|null}>  $items
     *
     * @throws ValidationException
     */
    public function placeAtCounter(
        Business $business,
        User $actor,
        array $items,
        ?ServiceType $serviceType = null,
        ?string $tableUuid = null,
        ?string $note = null,
        ?string $customerLabel = null,
        ?string $serviceAddress = null,
        ?PaymentMethod $paidWith = null,
        ?string $customerPhone = null,
        ?string $couponCode = null,
        ?array $discount = null,
        ?array $payments = null,
    ): Order {
        if ($items === []) {
            throw ValidationException::withMessages(['items' => ['Add at least one item.']]);
        }

        [$serviceType, $table, $serviceAddress] = $this->resolveService($business, $serviceType, $tableUuid, $serviceAddress);
        $deliveryFee = $serviceType === ServiceType::Delivery ? $business->deliveryFee() : 0.0;
        $phone = $this->counterPhone($customerPhone);
        $customer = $this->customerByPhone($phone);
        $onKhata = $paidWith === PaymentMethod::Credit
            || collect($payments ?? [])->contains(fn ($p) => ($p['method'] ?? null) === PaymentMethod::Credit->value);
        if ($onKhata && $phone === null) {
            throw ValidationException::withMessages(['customerPhone' => ['Khata needs the customer\'s mobile number.']]);
        }

        // The order and its payment stand or fall together: a payment that
        // doesn't add up must not leave an unpaid order behind.
        return DB::transaction(function () use ($business, $actor, $items, $serviceType, $table, $serviceAddress, $deliveryFee, $note, $customerLabel, $phone, $customer, $couponCode, $discount, $paidWith, $payments): Order {
            $order = DB::transaction(function () use ($business, $actor, $items, $serviceType, $table, $serviceAddress, $deliveryFee, $note, $customerLabel, $phone, $customer, $couponCode, $discount): Order {
                $priced = $this->priceItems($business, $items);
                $subtotal = $priced['subtotal'];
                ['billDiscount' => $billDiscount, 'coupon' => $coupon, 'couponDiscount' => $couponDiscount]
                    = $this->discounts($business, $customer, $subtotal, $couponCode);
                $manual = $this->manualDiscount($actor, round($subtotal - $billDiscount - $couponDiscount, 2), $discount);
                $bill = $this->tax->compute($business, self::taxLines($priced['lines']), $billDiscount + $couponDiscount + $manual['amount'], $deliveryFee, $this->tax->modeFor($business));
                $total = $bill['total'];
                $fees = $this->fees->split($total, 0.0);
                $stockTaken = $this->stock->deduct($priced['stockNeeds']);
                $now = Carbon::now();

                $order = Order::create([
                    'token' => $this->uniqueToken($business),
                    'serial' => Order::nextSerialFor($business->id),
                    'business_id' => $business->id,
                    'customer_id' => $customer?->id,
                    'source' => 'counter',
                    'customer_label' => $customerLabel !== null && trim($customerLabel) !== '' ? trim($customerLabel) : null,
                    'table_id' => $table?->id,
                    'status' => OrderStatus::Confirmed,
                    'kitchen_status' => $business->usesKitchen() ? KitchenStatus::Queued : null,
                    'payment_choice' => OrderPaymentService::CHOICE_COD,
                    'online_amount' => 0,
                    'convenience_fee' => 0,
                    'platform_fee' => $fees['platform'],
                    'gateway_fee' => $fees['gateway'],
                    'vendor_earning' => $fees['vendor'],
                    'service_type' => $serviceType,
                    'subtotal' => $subtotal,
                    'bill_discount' => $billDiscount,
                    'coupon_id' => $coupon?->id,
                    'coupon_discount' => $couponDiscount,
                    'coins_used' => 0,
                    'coin_discount' => 0,
                    'total' => $total,
                    'delivery_fee' => $deliveryFee,
                    'coins_earned' => 0,
                    'stock_deducted' => $stockTaken === [] ? null : $stockTaken,
                    'note' => $note,
                    'service_address' => $serviceAddress,
                    'delivery_phone' => $phone,
                    'placed_at' => $now,
                    'confirmed_at' => $now,
                    'prep_minutes' => $business->serviceSetting?->prepMinutes() ?? 15,
                    'ready_by' => $now->copy()->addMinutes($business->serviceSetting?->prepMinutes() ?? 15),
                    'created_by' => $actor->id,
                    'manual_discount' => $manual['amount'],
                    'manual_discount_percent' => $manual['percent'],
                    'discount_reason' => $manual['reason'],
                    'discount_by' => $manual['amount'] > 0 ? $actor->id : null,
                ] + TaxService::orderColumns($bill));

                foreach (self::withTax($priced['lines'], $bill) as $line) {
                    $order->items()->create($line);
                }
                // The recipes' raw materials come off the kitchen's stock.
                $this->raw->takeForOrder($order);

                if ($manual['amount'] > 0) {
                    $this->discountAlert($order, $actor);
                }

                if ($coupon !== null) {
                    if ($customer !== null) {
                        $this->rewards->redeem($coupon, $order, $customer, $couponDiscount);
                    } else {
                        $coupon->increment('used_count');
                    }
                }

                return $order;
            });

            if ($paidWith !== null || ! empty($payments)) {
                $order = $this->transition($order, OrderStatus::Paid, $actor, $paidWith, null, $payments);
            }

            // The mobile typed at the counter goes into the shop's customer book,
            // and the bill can go on WhatsApp by itself (shop's setting): the paid
            // bill, or a payment request for a takeaway "pay later".
            app(ShopCustomerService::class)->rememberFromBill($business, $phone, $customer?->name ?? $order->customer_label);
            $this->whatsapp->autoBill($order);

            return $order->load('items');
        });
    }

    /**
     * The counter cart priced for the customer at the counter: their coupons
     * at this shop (picked out by mobile) and what one would save.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    public function counterQuote(Business $business, array $items, ?string $customerPhone, ?string $couponCode, ?ServiceType $serviceType): array
    {
        $customer = $this->customerByPhone($this->counterPhone($customerPhone));

        return $this->quote($business, $customer, $items, $couponCode, $serviceType, phone: $this->counterPhone($customerPhone)) + [
            'customer' => $customer ? ['name' => $customer->name, 'registered' => true] : null,
        ];
    }

    /** A 10-digit Indian mobile from what was typed at the counter, or null. */
    private function counterPhone(?string $raw): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $raw);
        if ($digits === '') {
            return null;
        }
        if (strlen($digits) > 10) {
            $digits = substr($digits, -10);
        }

        return strlen($digits) === 10 ? $digits : null;
    }

    private function customerByPhone(?string $phone): ?User
    {
        return $phone === null ? null : User::where('phone', $phone)->first();
    }

    /**
     * The shop changes an order still in play (new or accepted): moves it to
     * another table, changes quantities (0 removes a line) and adds items.
     * The bill is worked out again -- bill discount, coupon, coins -- and stock
     * follows the change. An order paid online can't drop below what was paid.
     *
     * @param  array{table?: ?string, quantities?: array<int|string, int>, add?: list<array<string, mixed>>}  $changes
     *
     * @throws ValidationException
     */
    public function edit(Order $order, array $changes, ?User $actor = null, bool $byCustomer = false): Order
    {
        if (! in_array($order->status, [OrderStatus::Placed, OrderStatus::Confirmed], true)) {
            throw ValidationException::withMessages([
                'order' => ['Only new or accepted orders can be changed.'],
            ]);
        }
        $removed = [];

        [$order, $tableChanged, $itemsChanged] = DB::transaction(function () use ($order, $changes, $actor, $byCustomer, &$removed): array {
            /** @var Order $order */
            $order = Order::whereKey($order->id)->lockForUpdate()->with('items', 'business')->firstOrFail();
            $business = $order->business;
            $tableChanged = false;
            $itemsChanged = false;

            if (array_key_exists('table', $changes)) {
                $uuid = $changes['table'];
                if ($uuid === null || $uuid === '') {
                    $order->table_id = null;
                } else {
                    if ($order->service_type === ServiceType::Delivery) {
                        throw ValidationException::withMessages(['table' => ['A delivery order has no table.']]);
                    }
                    $table = $business->tables()->where('uuid', $uuid)->where('status', 'active')->first();
                    if ($table === null) {
                        throw ValidationException::withMessages(['table' => ['That table is not available.']]);
                    }
                    $order->table_id = $table->id;
                    $order->service_type = ServiceType::DineIn;
                }
                $tableChanged = $order->isDirty('table_id');
            }

            $needs = [];
            $giveBack = [];
            $rawNeeds = [];
            $rawBack = [];
            // What the kitchen must hear about: only once it has the order.
            // The customer adding more: the shop always gets a ticket for it.
            $inKitchen = ($order->kitchen_status !== null || $byCustomer) && $order->status === OrderStatus::Confirmed;
            $kitchenDelta = [];
            // More food goes in a new KOT of its own (KOT 2, 3…): a new line,
            // even for more of a dish already on the bill.
            $newKot = null;
            $kot = function () use ($order, &$newKot): int {
                if ($newKot === null) {
                    $newKot = max(1, (int) $order->kot_count) + 1;
                    $order->kot_count = $newKot;
                }

                return $newKot;
            };
            $sent = $order->status === OrderStatus::Confirmed;
            $cancelled = $order->cancelled_items ?? [];
            $reason = filled($changes['cancelReason'] ?? null) ? mb_substr(trim((string) $changes['cancelReason']), 0, 120) : null;
            foreach ($changes['quantities'] ?? [] as $itemId => $qty) {
                $line = $order->items->firstWhere('id', (int) $itemId);
                if ($line === null) {
                    throw ValidationException::withMessages(['items' => ['An item in this change is not on the order.']]);
                }
                $qty = max(0, (int) $qty);
                $delta = $qty - (int) $line->quantity;
                if ($delta === 0) {
                    continue;
                }
                // Taking food off an order the kitchen already has: only with
                // the owner's leave, and the owner hears about it.
                if ($delta < 0 && $order->status === OrderStatus::Confirmed) {
                    if ($actor !== null && ! $actor->canAtShop('cancel_orders')) {
                        throw ValidationException::withMessages(['items' => ['Only staff allowed to cancel can remove items once the kitchen has the order.']]);
                    }
                    $removed[] = -$delta.' × '.$line->name;
                }
                foreach ($this->unitsOf($line) as $productId => $units) {
                    if ($delta > 0) {
                        $needs[$productId] = ($needs[$productId] ?? 0) + $units * $delta;
                    } else {
                        $giveBack[$productId] = ($giveBack[$productId] ?? 0) + $units * -$delta;
                    }
                }
                foreach ($line->raw_per_unit ?? [] as $materialId => $perUnit) {
                    if ($delta > 0) {
                        $rawNeeds[(int) $materialId] = ($rawNeeds[(int) $materialId] ?? 0) + (float) $perUnit * $delta;
                    } else {
                        $rawBack[(int) $materialId] = ($rawBack[(int) $materialId] ?? 0) + (float) $perUnit * -$delta;
                    }
                }
                if ($inKitchen) {
                    $kitchenDelta[] = ['name' => $line->name, 'addons' => array_values($line->options['addons'] ?? []), 'note' => $line->note, 'quantity' => $delta];
                }
                if ($delta > 0 && $sent) {
                    // The kitchen has the first ones: the extra go as a new line in a new KOT.
                    $order->items()->create(array_merge(
                        $line->only(['product_id', 'combo_id', 'promotion_id', 'item_type', 'name', 'options', 'note', 'raw_per_unit', 'unit_price', 'tax_rate']),
                        ['quantity' => $delta, 'kot_no' => $kot()],
                    ));
                } else {
                    if ($delta < 0 && $sent) {
                        // Kept on the bill, struck out, out of the total.
                        $cancelled[] = [
                            'name' => $line->name,
                            'addons' => array_values($line->options['addons'] ?? []),
                            'unitPrice' => (float) $line->unit_price,
                            'quantity' => -$delta,
                            'kotNo' => (int) ($line->kot_no ?? 1),
                            'reason' => $reason,
                            'by' => $actor?->name,
                            'at' => now()->toIso8601String(),
                            // Print a cancel KOT for it? The shop answers once: see answerCancelKot().
                            'kot' => ($changes['askCancelKot'] ?? false) ? 'ask' : null,
                        ];
                    }
                    $qty === 0 ? $line->delete() : $line->update(['quantity' => $qty]);
                }
                $itemsChanged = true;
            }

            if (! empty($changes['add'])) {
                $priced = $this->priceItems($business, $changes['add']);
                foreach ($priced['lines'] as $line) {
                    $order->items()->create($line + ['kot_no' => $kot()]);
                    foreach ($line['raw_per_unit'] ?? [] as $materialId => $perUnit) {
                        $rawNeeds[(int) $materialId] = ($rawNeeds[(int) $materialId] ?? 0) + (float) $perUnit * (int) $line['quantity'];
                    }
                    if ($inKitchen) {
                        $kitchenDelta[] = ['name' => $line['name'], 'addons' => array_values($line['options']['addons'] ?? []), 'note' => $line['note'] ?? null, 'quantity' => (int) $line['quantity']];
                    }
                }
                foreach ($priced['stockNeeds'] as $productId => $units) {
                    $needs[$productId] = ($needs[$productId] ?? 0) + $units;
                }
                $itemsChanged = true;
            }

            $held = $order->stock_deducted ?? [];
            foreach ($this->stock->deduct($needs) as $productId => $units) {
                $held[$productId] = ($held[$productId] ?? 0) + $units;
            }
            foreach ($this->stock->giveBack($giveBack, $held) as $productId => $units) {
                $held[$productId] = ($held[$productId] ?? 0) - $units;
            }
            $held = array_filter($held, fn ($units) => $units > 0);
            $order->stock_deducted = $held === [] ? null : $held;
            $this->raw->adjustForOrder($order, $rawNeeds, $rawBack);

            // Who the bill is for, typed at the counter. An order from a
            // customer's own Listee account keeps their account's number.
            if (array_key_exists('customerName', $changes)) {
                $name = trim((string) $changes['customerName']);
                $order->customer_label = $name !== '' ? mb_substr($name, 0, 80) : null;
            }
            if (array_key_exists('customerPhone', $changes)) {
                $raw = trim((string) $changes['customerPhone']);
                $phone = $this->counterPhone($raw);
                if ($raw !== '' && $phone === null) {
                    throw ValidationException::withMessages(['customerPhone' => ['Enter a 10-digit mobile number.']]);
                }
                if ($order->source !== 'counter' && $order->customer_id !== null && $phone !== $order->delivery_phone) {
                    throw ValidationException::withMessages(['customerPhone' => ['This order came from the customer’s Listee account, so its number stays as it is.']]);
                }
                // A counter bill moved to another number stops counting as the old customer's.
                if ($order->source === 'counter' && $phone !== $order->delivery_phone) {
                    $order->customer_id = null;
                }
                $order->delivery_phone = $phone;
            }
            $couponChanged = $this->changeCoupon($order, $changes);
            if (array_key_exists('tableTag', $changes)) {
                $tag = trim((string) $changes['tableTag']);
                $order->table_tag = $tag !== '' ? mb_substr($tag, 0, 30) : null;
            }
            if (array_key_exists('joinTables', $changes)) {
                $order->joined_tables = $this->joinableTables($order, (array) ($changes['joinTables'] ?? []));
            }
            $customerChanged = $order->isDirty('customer_label') || $order->isDirty('delivery_phone');

            // A discount at the counter: set, changed, or taken off (value 0).
            $discountChanged = false;
            if (array_key_exists('discount', $changes) && $actor !== null) {
                $order->manual_discount_percent = null;
                $order->manual_discount = 0;
                $order->discount_reason = null;
                $order->discount_by = null;
                $wanted = $changes['discount'];
                if (is_array($wanted) && (float) ($wanted['value'] ?? 0) > 0) {
                    // One discount on a bill at a time.
                    if ($order->coupon_id !== null) {
                        throw ValidationException::withMessages(['discount' => ['A coupon is on this bill. Remove it first to give a shop discount.']]);
                    }
                    $order->setRelation('items', $order->items()->get());
                    $base = round((float) $order->items->sum(fn ($i) => (float) $i->unit_price * (int) $i->quantity)
                        - (float) $order->bill_discount - (float) $order->coupon_discount, 2);
                    $manual = $this->manualDiscount($actor, $base, $wanted);
                    $order->manual_discount = $manual['amount'];
                    $order->manual_discount_percent = $manual['percent'];
                    $order->discount_reason = $manual['reason'];
                    $order->discount_by = $actor->id;
                }
                $discountChanged = true;
            }

            $order->cancelled_items = $cancelled === [] ? null : $cancelled;
            if ($itemsChanged || $discountChanged || $couponChanged) {
                $this->reprice($order);
            }
            if ($couponChanged && $order->coupon_id !== null) {
                $this->rewards->redeemOnBill(Coupon::findOrFail($order->coupon_id), $order, (float) $order->coupon_discount);
            }
            if ($kitchenDelta !== []) {
                $this->tellKitchen($order, $kitchenDelta);
            }
            $order->save();

            if ($discountChanged && (float) $order->manual_discount > 0 && $actor !== null) {
                $this->discountAlert($order, $actor);
            }

            if ($customerChanged && filled($order->delivery_phone)) {
                app(ShopCustomerService::class)->rememberFromBill($business, $order->delivery_phone, $order->customer_label);
            }

            return [$order, $tableChanged, $itemsChanged];
        });

        $order->load('diningTable', 'customer', 'business');
        if ($removed !== [] && $actor !== null && $actor->isStaff()) {
            $this->ownerAlerts->raise(
                $order->business,
                'item_removed',
                "Item removed after KOT · Order {$order->token}",
                implode(', ', $removed)." removed by {$actor->name}. New total ".OwnerAlertService::money((float) $order->total).'.',
                'warning',
                ['orderId' => $order->uuid],
                $actor,
            );
        }
        if (($tableChanged || $itemsChanged) && $order->customer && ! $byCustomer) {
            $what = collect([
                $tableChanged ? ($order->diningTable ? "now at table {$order->tableName()}" : 'table removed') : null,
                $itemsChanged ? 'items changed, new total Rs '.(float) $order->total : null,
            ])->filter()->join(' · ');
            $this->notifications->notify(
                $order->customer,
                NotificationType::OrderUpdate,
                'Order updated',
                "{$order->business->name} updated your order {$order->token}: {$what}.",
                ['link' => '/orders'],
            );
        }

        return $order->fresh(['items', 'diningTable']);
    }

    /**
     * Two bills become one (tables joined, one bill at the end): every line of
     * [from] moves to [into] with the stock it took, and [from] closes as
     * merged. Food the kitchen still owes for [from] stays on its list.
     *
     * @throws ValidationException
     */
    /**
     * The tables a party's bill may hold besides its own: active, not already
     * running a bill of their own, nor held by another open bill.
     *
     * @param  array<int, string>  $uuids
     * @return array<int, int>|null
     */
    private function joinableTables(Order $order, array $uuids): ?array
    {
        $uuids = array_values(array_unique(array_filter(array_map('strval', $uuids))));
        if ($uuids === []) {
            return null;
        }
        if ($order->table_id === null || $order->status !== OrderStatus::Confirmed) {
            throw ValidationException::withMessages(['joinTables' => ['Only a running table bill can take more tables.']]);
        }
        $tables = $order->business->tables()->whereIn('uuid', $uuids)->where('status', 'active')->get(['id', 'uuid', 'label']);
        if ($tables->count() !== count($uuids)) {
            throw ValidationException::withMessages(['joinTables' => ['One of those tables is not available.']]);
        }

        $open = Order::where('business_id', $order->business_id)
            ->whereKeyNot($order->id)
            ->whereIn('status', [OrderStatus::Placed->value, OrderStatus::Confirmed->value])
            ->where('placed_at', '>=', now()->subHours(12))
            ->get(['id', 'table_id', 'joined_tables']);
        $ids = [];
        foreach ($tables as $t) {
            if ((int) $t->id === (int) $order->table_id) {
                continue;
            }
            if ($open->contains(fn ($o) => (int) $o->table_id === (int) $t->id)) {
                throw ValidationException::withMessages(['joinTables' => ["{$t->label} has its own bill. Use “Add its bill” to put it in this one."]]);
            }
            if ($open->contains(fn ($o) => in_array((int) $t->id, array_map('intval', $o->joined_tables ?? []), true))) {
                throw ValidationException::withMessages(['joinTables' => ["{$t->label} is already joined to another bill."]]);
            }
            $ids[] = (int) $t->id;
        }

        return $ids === [] ? null : $ids;
    }

    public function merge(Order $from, Order $into, User $actor): Order
    {
        if ($from->id === $into->id) {
            throw ValidationException::withMessages(['into' => ['Pick another bill to merge into.']]);
        }

        $merged = DB::transaction(function () use ($from, $into): Order {
            /** @var Order $from */
            $from = Order::whereKey($from->id)->lockForUpdate()->with('items')->firstOrFail();
            /** @var Order $into */
            $into = Order::whereKey($into->id)->lockForUpdate()->with('items', 'business')->firstOrFail();
            foreach ([$from, $into] as $o) {
                if ($o->status !== OrderStatus::Confirmed) {
                    throw ValidationException::withMessages(['order' => ["Order {$o->token} is not an open bill. Only accepted, unpaid bills can be merged."]]);
                }
            }
            foreach ([$from, $into] as $o) {
                if ($o->upi_state === Order::UPI_WAITING || (float) $o->upi_paid > 0) {
                    throw ValidationException::withMessages(['order' => ["Order {$o->token} has a UPI payment, so it is settled on its own."]]);
                }
            }
            if ($from->isPaidOnline() || (float) $from->online_amount > 0 || (int) $from->coins_used > 0 || $from->coupon_id !== null) {
                throw ValidationException::withMessages(['order' => ["Order {$from->token} has an online payment, coins or a coupon, so it is settled on its own."]]);
            }
            if ($from->customer_id !== null && $into->customer_id !== null && $from->customer_id !== $into->customer_id) {
                throw ValidationException::withMessages(['order' => ['These are two app customers\' orders, so they stay separate.']]);
            }

            // What the kitchen still has to make for [from] follows its dishes.
            $fromPending = $from->kitchen_status !== null && $from->kitchen_status !== KitchenStatus::Ready;
            if ($fromPending && $into->kitchen_status === KitchenStatus::Ready) {
                $this->tellKitchen($into, $from->items->map(fn ($l) => [
                    'name' => $l->name, 'addons' => array_values($l->options['addons'] ?? []), 'note' => $l->note, 'quantity' => (int) $l->quantity,
                ])->all());
            } elseif ($fromPending && $into->kitchen_status !== null) {
                $into->kitchen_status = $into->kitchen_status === KitchenStatus::Queued || $from->kitchen_status === KitchenStatus::Queued
                    ? KitchenStatus::Queued : KitchenStatus::Preparing;
                $into->kitchen_started_at ??= $from->kitchen_started_at;
                $changes = [...($into->kitchen_changes ?? []), ...($from->kitchen_changes ?? [])];
                $into->kitchen_changes = $changes === [] ? null : $changes;
            }

            OrderItem::where('order_id', $from->id)->update(['order_id' => $into->id]);

            $held = $into->stock_deducted ?? [];
            foreach ($from->stock_deducted ?? [] as $productId => $units) {
                $held[$productId] = ($held[$productId] ?? 0) + (int) $units;
            }
            $into->stock_deducted = $held === [] ? null : $held;
            $raw = [];
            foreach ([$into->raw_deducted ?? [], $from->raw_deducted ?? []] as $map) {
                foreach ($map as $id => $qty) {
                    $raw[(int) $id] = round(($raw[(int) $id] ?? 0) + (float) $qty, 4);
                }
            }
            $into->raw_deducted = $raw === [] ? null : $raw;

            // The merged bill's table (and any it held) now belongs to this party.
            if ($into->table_id !== null) {
                $joined = array_map('intval', [...($into->joined_tables ?? []), (int) $from->table_id, ...($from->joined_tables ?? [])]);
                $joined = array_values(array_unique(array_filter($joined, fn ($id) => $id > 0 && $id !== (int) $into->table_id)));
                $into->joined_tables = $joined === [] ? null : $joined;
            }

            $into->customer_id ??= $from->customer_id;
            $into->customer_label ??= $from->customer_label;
            if ($into->service_type !== ServiceType::Delivery) {
                $into->delivery_phone ??= $from->delivery_phone;
            }
            $note = trim(implode(' · ', array_filter([$into->note, $from->note])));
            $into->note = $note === '' ? null : mb_substr($note, 0, 300);

            $this->reprice($into);
            $into->save();

            $from->forceFill([
                'status' => OrderStatus::Cancelled,
                'cancelled_at' => Carbon::now(),
                'cancel_reason' => "Merged into order {$into->token}",
                'merged_into_id' => $into->id,
                'kitchen_status' => null,
                'kitchen_changes' => null,
                'stock_deducted' => null,
                'raw_deducted' => null,
            ])->save();

            return $into;
        });

        return $merged->fresh(['items', 'diningTable']);
    }

    /**
     * Part of a bill moves to a new bill at the same table, so people can pay
     * apart. [quantities] = order line id => how many of it move.
     *
     * @param  array<int|string, int>  $quantities
     * @return array{0: Order, 1: Order} the bill as left, and the new one
     *
     * @throws ValidationException
     */
    public function split(Order $order, array $quantities, User $actor): array
    {
        return DB::transaction(function () use ($order, $quantities, $actor): array {
            /** @var Order $order */
            $order = Order::whereKey($order->id)->lockForUpdate()->with('items', 'business')->firstOrFail();
            if ($order->status !== OrderStatus::Confirmed) {
                throw ValidationException::withMessages(['order' => ['Only an accepted, unpaid bill can be split.']]);
            }
            if ($order->isPaidOnline() || (float) $order->online_amount > 0 || (int) $order->coins_used > 0) {
                throw ValidationException::withMessages(['order' => ['This bill has an online payment or coins, so it can\'t be split.']]);
            }

            if ($order->upi_state === Order::UPI_WAITING || (float) $order->upi_paid > 0) {
                throw ValidationException::withMessages(['order' => ['This bill has a UPI payment, so it can\'t be split.']]);
            }

            $moving = [];
            foreach ($quantities as $lineId => $qty) {
                $qty = (int) $qty;
                if ($qty <= 0) {
                    continue;
                }
                $line = $order->items->firstWhere('id', (int) $lineId);
                if ($line === null) {
                    throw ValidationException::withMessages(['items' => ['An item in this split is not on the bill.']]);
                }
                $moving[] = [$line, min($qty, (int) $line->quantity)];
            }
            if ($moving === []) {
                throw ValidationException::withMessages(['items' => ['Pick the items for the new bill.']]);
            }
            $left = (int) $order->items->sum('quantity') - array_sum(array_column($moving, 1));
            if ($left <= 0) {
                throw ValidationException::withMessages(['items' => ['Leave at least one item on this bill.']]);
            }

            $business = $order->business;
            $percent = $order->manual_discount_percent;
            $new = Order::create([
                'token' => $this->uniqueToken($business),
                'serial' => Order::nextSerialFor($business->id),
                'business_id' => $business->id,
                'source' => 'counter',
                'table_id' => $order->table_id,
                'status' => OrderStatus::Confirmed,
                'kitchen_status' => $order->kitchen_status,
                'kitchen_started_at' => $order->kitchen_started_at,
                'ready_at' => $order->ready_at,
                'payment_choice' => OrderPaymentService::CHOICE_COD,
                'online_amount' => 0,
                'convenience_fee' => 0,
                'service_type' => $order->service_type,
                'subtotal' => 0,
                'bill_discount' => 0,
                'coupon_discount' => 0,
                'coins_used' => 0,
                'coin_discount' => 0,
                'total' => 0,
                'delivery_fee' => 0,
                'coins_earned' => 0,
                'tax_mode' => $order->tax_mode,
                'note' => "Split from order {$order->token}",
                'placed_at' => $order->placed_at ?? Carbon::now(),
                'confirmed_at' => Carbon::now(),
                // The waiter who took the order still served this part.
                'created_by' => $order->created_by ?? $actor->id,
                'manual_discount' => 0,
                'manual_discount_percent' => $percent,
                'discount_reason' => $percent !== null ? $order->discount_reason : null,
                'discount_by' => $percent !== null ? $order->discount_by : null,
            ]);

            $held = $order->stock_deducted ?? [];
            $newHeld = [];
            $raw = [];
            foreach ($order->raw_deducted ?? [] as $id => $qty) {
                $raw[(int) $id] = (float) $qty;
            }
            $newRaw = [];
            foreach ($moving as [$line, $qty]) {
                foreach ($this->unitsOf($line) as $productId => $units) {
                    $move = min($units * $qty, (int) ($held[$productId] ?? 0));
                    if ($move > 0) {
                        $held[$productId] -= $move;
                        $newHeld[$productId] = ($newHeld[$productId] ?? 0) + $move;
                    }
                }
                foreach ($line->raw_per_unit ?? [] as $id => $perUnit) {
                    $move = min((float) $perUnit * $qty, $raw[(int) $id] ?? 0.0);
                    if ($move > 0) {
                        $raw[(int) $id] = round($raw[(int) $id] - $move, 4);
                        $newRaw[(int) $id] = round(($newRaw[(int) $id] ?? 0) + $move, 4);
                    }
                }
                if ($qty === (int) $line->quantity) {
                    $line->update(['order_id' => $new->id]);
                } else {
                    $copy = $line->replicate();
                    $copy->order_id = $new->id;
                    $copy->quantity = $qty;
                    $copy->save();
                    $line->update(['quantity' => (int) $line->quantity - $qty]);
                }
            }

            $held = array_filter($held, fn ($u) => $u > 0);
            $raw = array_filter($raw, fn ($q) => $q > 0);
            $order->stock_deducted = $held === [] ? null : $held;
            $order->raw_deducted = $raw === [] ? null : $raw;
            $this->reprice($order);
            $order->save();

            $new->stock_deducted = $newHeld === [] ? null : $newHeld;
            $new->raw_deducted = $newRaw === [] ? null : $newRaw;
            $new->setRelation('business', $business);
            $this->reprice($new);
            $new->save();

            return [$order->fresh(['items', 'diningTable']), $new->fresh(['items', 'diningTable'])];
        });
    }

    /**
     * Products one unit of an order line uses (a combo: each of its items).
     *
     * @return array<int, int>
     */
    private function unitsOf(OrderItem $line): array
    {
        if ($line->product_id !== null) {
            return [$line->product_id => 1];
        }
        $units = [];
        $combo = $line->combo_id ? Combo::with('items')->find($line->combo_id) : null;
        foreach ($combo?->items ?? [] as $comboItem) {
            if ($comboItem->product_id !== null) {
                $units[$comboItem->product_id] = ($units[$comboItem->product_id] ?? 0) + max(1, (int) $comboItem->quantity);
            }
        }

        return $units;
    }

    /**
     * Put one of the customer's coupons on the bill, or take it off (an empty
     * code). A coupon replaces the shop's own discount. A bill moved to another
     * mobile loses a coupon that was the old customer's. True when it changed;
     * the caller prices the bill again and counts the coupon as used.
     *
     * @param  array<string, mixed>  $changes
     *
     * @throws ValidationException
     */
    private function changeCoupon(Order $order, array $changes): bool
    {
        $asked = array_key_exists('couponCode', $changes);
        if (! $asked && ! ($order->coupon_id !== null && $order->isDirty('delivery_phone'))) {
            return false;
        }
        $order->unsetRelation('customer');
        [$customer, $phone] = $this->billCustomer($order);
        $subtotal = round((float) $order->items()->get()->sum(fn ($i) => (float) $i->unit_price * (int) $i->quantity), 2);

        $coupon = null;
        if ($asked) {
            $code = trim((string) $changes['couponCode']);
            $coupon = $code === '' ? null : $this->rewards->couponForBill($order, $customer, $phone, $code, $subtotal);
        } else {
            $current = Coupon::withTrashed()->find($order->coupon_id);
            if ($current !== null && ! $this->rewards->belongsToAnother($current, $customer, $phone)) {
                return false;
            }
        }
        if ($coupon?->id === $order->coupon_id) {
            return false;
        }

        // Released with the customer it was counted for, before the bill changes hands.
        if ($order->coupon_id !== null) {
            $this->rewards->release((clone $order)->setRawAttributes($order->getRawOriginal()));
        }
        $order->coupon_id = $coupon?->id;
        $order->coupon_discount = $coupon?->discountFor($subtotal) ?? 0;
        $order->bill_discount = $coupon !== null ? 0 : $this->rewards->billDiscount($order->business, $subtotal);
        if ($coupon !== null) {
            $order->manual_discount = 0;
            $order->manual_discount_percent = null;
            $order->discount_reason = null;
            $order->discount_by = null;
            // As at the counter: a coupon links the bill to the customer's account.
            if ($order->customer_id === null && $customer !== null) {
                $order->customer_id = $customer->id;
                $order->unsetRelation('customer');
            }
        }

        return true;
    }

    /**
     * Whose bill it is: their account when they have one, and their mobile.
     * [$typed] is a mobile typed on the bill but not saved yet.
     *
     * @return array{0: ?User, 1: ?string}
     */
    public function billCustomer(Order $order, ?string $typed = null): array
    {
        $phone = $this->counterPhone($typed);
        if ($phone !== null && $phone !== $order->delivery_phone && $order->source === 'counter') {
            return [$this->customerByPhone($phone), $phone];
        }
        $customer = $order->customer ?? $this->customerByPhone($this->counterPhone($order->delivery_phone));

        return [$customer, $customer?->phone ?: $order->delivery_phone];
    }

    /**
     * What this order comes to with these lines on it: its own discount, coupon
     * and coins worked out again. Changes nothing.
     *
     * @param  list<array{amount: float, rate: float|null}>  $lines
     * @return array{subtotal: float, billDiscount: float, couponDiscount: float, manualDiscount: float, coinsUsed: int, coinDiscount: float, bill: array<string, mixed>}
     */
    private function billOf(Order $order, array $lines): array
    {
        $subtotal = round(array_sum(array_column($lines, 'amount')), 2);
        $billDiscount = 0.0;
        $couponDiscount = 0.0;
        if ($order->coupon_id !== null) {
            $coupon = Coupon::withTrashed()->find($order->coupon_id);
            if ($coupon !== null && ($coupon->min_bill === null || $subtotal >= (float) $coupon->min_bill)) {
                $couponDiscount = $coupon->discountFor($subtotal);
            }
        } else {
            $billDiscount = $this->rewards->billDiscount($order->business, $subtotal);
        }
        // A percent discount follows the bill; a fixed one stays, but never above it.
        $manualBase = max(0.0, round($subtotal - $billDiscount - $couponDiscount, 2));
        $manualDiscount = $order->manual_discount_percent !== null
            ? round($manualBase * (float) $order->manual_discount_percent / 100, 2)
            : min((float) $order->manual_discount, $manualBase);
        $discounted = max(0.0, round($manualBase - $manualDiscount, 2));

        $coinValue = max(1, (int) config('loyalty.coin_value', 1));
        $coinsUsed = (int) min((int) $order->coins_used, floor($discounted / $coinValue));
        $coinDiscount = round($coinsUsed * $coinValue, 2);

        return [
            'subtotal' => $subtotal,
            'billDiscount' => $billDiscount,
            'couponDiscount' => $couponDiscount,
            'manualDiscount' => $manualDiscount,
            'coinsUsed' => $coinsUsed,
            'coinDiscount' => $coinDiscount,
            // Taxed as the order was first priced (a settings change mid-meal doesn't flip it).
            'bill' => $this->tax->compute(
                $order->business,
                $lines,
                $billDiscount + $couponDiscount + $manualDiscount + $coinDiscount,
                (float) $order->delivery_fee,
                $order->tax_mode,
            ),
        ];
    }

    /**
     * Work an edited order's bill out again from its lines (their prices stay
     * as they were when added). Coins spent beyond the new bill go back.
     *
     * @throws ValidationException
     */
    private function reprice(Order $order): void
    {
        $order->load('items');
        if ($order->items->isEmpty()) {
            throw ValidationException::withMessages(['items' => ['An order needs at least one item. Cancel it instead.']]);
        }

        [
            'subtotal' => $subtotal, 'billDiscount' => $billDiscount, 'couponDiscount' => $couponDiscount,
            'manualDiscount' => $manualDiscount, 'coinsUsed' => $coinsUsed, 'coinDiscount' => $coinDiscount, 'bill' => $bill,
        ] = $this->billOf($order, $order->items->map(fn ($i) => ['amount' => (float) $i->unit_price * (int) $i->quantity, 'rate' => $i->tax_rate !== null ? (float) $i->tax_rate : null])->all());
        if ($coinsUsed < (int) $order->coins_used && $order->customer) {
            $this->loyalty->refund($order->customer, (int) $order->coins_used - $coinsUsed, $order->business, $order, "Coins back: order {$order->token} changed");
        }
        foreach ($order->items->values() as $i => $item) {
            $item->update(['tax_rate' => $bill['lines'][$i]['rate'], 'taxable_value' => $bill['lines'][$i]['taxable'], 'tax_amount' => $bill['lines'][$i]['tax']]);
        }
        $total = $bill['total'];
        $paidOnline = $order->isPaidOnline() ? (float) $order->online_amount : 0.0;
        if ($total < $paidOnline) {
            throw ValidationException::withMessages(['items' => [
                "Rs {$paidOnline} was paid online, so the bill can't go below that. Cancel the order to refund it instead.",
            ]]);
        }
        $fees = $this->fees->split($total, $paidOnline);

        $order->fill([
            'subtotal' => $subtotal,
            'bill_discount' => $billDiscount,
            'coupon_discount' => $couponDiscount,
            'manual_discount' => $manualDiscount,
            'coins_used' => $coinsUsed,
            'coin_discount' => $coinDiscount,
            'total' => $total,
            'coins_earned' => (int) $order->items->sum(fn ($i) => (int) $i->coins_earned * (int) $i->quantity),
        ] + TaxService::orderColumns($bill) + [
            'platform_fee' => $fees['platform'],
            'gateway_fee' => $fees['gateway'],
            'vendor_earning' => $fees['vendor'],
        ]);
    }

    /**
     * Note items added (+) or taken off (-) an order the kitchen already has,
     * netted per dish with what it has not yet marked ready. Food added to a
     * ready order sends it back to the kitchen, so its Ready button shows again.
     *
     * @param  list<array{name: string, addons: list<string>, note?: ?string, quantity: int}>  $delta
     */
    private function tellKitchen(Order $order, array $delta): void
    {
        $net = [];
        foreach ([...($order->kitchen_changes ?? []), ...$delta] as $c) {
            $addons = array_values($c['addons'] ?? []);
            $note = $c['note'] ?? null;
            $key = $c['name'].'|'.implode(',', $addons).'|'.$note;
            $net[$key] ??= ['name' => $c['name'], 'addons' => $addons, 'note' => $note, 'quantity' => 0];
            $net[$key]['quantity'] += (int) $c['quantity'];
        }
        $net = array_values(array_filter($net, fn (array $c): bool => $c['quantity'] !== 0));

        $order->kitchen_changes = $net === [] ? null : $net;
        $order->kitchen_updated_at = Carbon::now();

        $added = collect($delta)->contains(fn (array $c): bool => $c['quantity'] > 0);
        if ($added && $order->kitchen_status === KitchenStatus::Ready) {
            $order->kitchen_status = KitchenStatus::Preparing;
            $order->ready_at = null;
        }
    }

    /**
     * The shop needs longer: push the promised time back (from now, if it has
     * already passed) and tell the customer the new time.
     *
     * @throws ValidationException
     */
    public function extendTimer(Order $order, int $minutes): Order
    {
        if (! in_array($order->status, [OrderStatus::Confirmed, OrderStatus::Paid], true) || $order->kitchen_status === KitchenStatus::Ready) {
            throw ValidationException::withMessages(['order' => ['Only orders being made have a timer.']]);
        }
        $minutes = max(1, min(60, $minutes));
        $from = $order->ready_by !== null && $order->ready_by->isFuture() ? $order->ready_by->copy() : Carbon::now();
        $order->update([
            'ready_by' => $from->addMinutes($minutes),
            'prep_minutes' => min(BusinessServiceSetting::PREP_MAX, (int) ($order->prep_minutes ?? 0) + $minutes),
        ]);

        if ($order->customer) {
            $at = $order->ready_by->copy()->timezone(config('app.business_timezone'))->format('h:i A');
            $this->notifications->notify(
                $order->customer,
                NotificationType::OrderUpdate,
                'A few more minutes ⏳',
                "{$order->business->name} needs {$minutes} more minutes for order {$order->token}. Now ready by {$at}.",
                ['link' => '/orders'],
            );
        }

        return $order->fresh('items');
    }

    /**
     * The customer wants more on the same order (still new or being made):
     * the items join the bill, the extra is paid at the counter, and the shop
     * gets a ticket for just what was added.
     *
     * @param  list<array<string, mixed>>  $items
     *
     * @throws ValidationException
     */
    public function addFromCustomer(Order $order, User $customer, array $items): Order
    {
        if ($order->customer_id !== $customer->id) {
            throw ValidationException::withMessages(['order' => ['This is not your order.']]);
        }
        if (! in_array($order->status, [OrderStatus::Placed, OrderStatus::Confirmed], true)) {
            throw ValidationException::withMessages(['order' => ['This order is closed. Please place a new order.']]);
        }
        if ($items === []) {
            throw ValidationException::withMessages(['items' => ['Pick something to add.']]);
        }
        // The amount the customer is paying right now must not move under them.
        if ($order->upi_state === Order::UPI_WAITING) {
            throw ValidationException::withMessages(['order' => ['The shop is checking your payment for this order. Please place a new order.']]);
        }

        $before = (float) $order->total;
        $order = $this->edit($order, ['add' => $items], null, true);
        $added = round((float) $order->total - $before, 2);

        $this->alerts->itemsAdded($order, $added);

        return $order;
    }

    /**
     * The customer's open bill a new order can join: same shop, served the same
     * way (and at the same table), nothing paid on it, not complete, and placed
     * within the time the shop chose.
     */
    public function joinable(Business $business, ?User $customer, ?ServiceType $serviceType, ?string $tableUuid): ?Order
    {
        $minutes = $business->serviceSetting?->repeatMinutes() ?? (int) config('orders.repeat.minutes');
        if ($customer === null || $minutes <= 0) {
            return null;
        }
        $type = $serviceType ?? ServiceType::default();

        return $business->orders()
            ->where('customer_id', $customer->id)
            ->where(fn ($q) => $q->where('source', '!=', 'counter')->orWhereNull('source'))
            ->whereIn('status', Order::TABLE_OPEN)
            ->where('service_type', $type->value)
            ->where('placed_at', '>=', Carbon::now()->subMinutes($minutes))
            ->where('online_amount', '<=', 0)
            ->where('upi_paid', '<=', 0)
            ->where(fn ($q) => $q->whereNull('upi_state')->orWhere('upi_state', Order::UPI_MISSING))
            ->when(filled($tableUuid), fn ($q) => $q->whereHas('diningTable', fn ($t) => $t->where('uuid', $tableUuid)))
            ->with(['items', 'business'])
            ->latest('id')
            ->first();
    }

    /**
     * What the open bill comes to with these items on it, before anything is
     * placed.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{id: string, token: string, serial: int|null, placedAt: string|null, total: float, adds: float, totalAfter: float}|null
     */
    public function joinPreview(Business $business, ?User $customer, array $items, ?ServiceType $serviceType, ?string $tableUuid): ?array
    {
        $order = $this->joinable($business, $customer, $serviceType, $tableUuid);
        if ($order === null) {
            return null;
        }
        $lines = $this->priceItems($business, $items)['lines'];
        $after = $this->billOf($order, [
            ...$order->items->map(fn ($i) => ['amount' => (float) $i->unit_price * (int) $i->quantity, 'rate' => $i->tax_rate !== null ? (float) $i->tax_rate : null])->all(),
            ...self::taxLines($lines),
        ])['bill']['total'];

        return [
            'id' => $order->uuid,
            'token' => (string) $order->token,
            'serial' => $order->serial,
            'placedAt' => $order->placed_at?->toIso8601String(),
            'total' => (float) $order->total,
            'adds' => round($after - (float) $order->total, 2),
            'totalAfter' => (float) $after,
        ];
    }

    /** A making time kept inside what a shop may promise. */
    private function clampPrep(int $minutes): int
    {
        return max(BusinessServiceSetting::PREP_MIN, min(BusinessServiceSetting::PREP_MAX, $minutes));
    }

    /**
     * The later pickup time the customer asked for, if the shop allows it:
     * from a few minutes ahead up to 12 hours. Null means "as soon as possible".
     *
     * @throws ValidationException
     */
    private function pickupTime(Business $business, ServiceType $serviceType, ?string $pickupAt): ?Carbon
    {
        if ($pickupAt === null || $pickupAt === '' || ! in_array($serviceType, [ServiceType::Pickup, ServiceType::Takeaway], true)) {
            return null;
        }
        if ($business->serviceSetting !== null && $business->serviceSetting->pickup_later === false) {
            return null;
        }
        try {
            $at = Carbon::parse($pickupAt)->utc();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['pickupAt' => ['Pick a valid pickup time.']]);
        }
        if ($at->lt(Carbon::now()->addMinutes(5)) || $at->gt(Carbon::now()->addHours(12))) {
            throw ValidationException::withMessages(['pickupAt' => ['Pick a pickup time between 5 minutes and 12 hours from now.']]);
        }

        return $at;
    }

    /** Let go of an advance held for this order (Razorpay Route), now it is done. */
    private function releaseAdvance(Order $order): void
    {
        $route = app(RouteService::class);
        Payment::where('order_id', $order->id)
            ->where('transfer_on_hold', true)
            ->get()
            ->each(fn (Payment $p) => DB::afterCommit(fn () => $route->release($p)));
    }

    /**
     * Move an accepted order through the kitchen: queued → preparing → ready
     * (straight to ready is fine). Ready tells the customer to collect it.
     *
     * @throws ValidationException
     */
    public function setKitchenStatus(Order $order, KitchenStatus $to, ?User $actor = null): Order
    {
        $paidInKitchen = $order->status === OrderStatus::Completed && $order->kitchen_status !== null;
        if (! $paidInKitchen && ! in_array($order->status, [OrderStatus::Confirmed, OrderStatus::Paid], true)) {
            throw ValidationException::withMessages([
                'status' => ['Only accepted orders are in the kitchen.'],
            ]);
        }

        $order->update(match ($to) {
            KitchenStatus::Queued => ['kitchen_status' => $to, 'kitchen_started_at' => null, 'ready_at' => null],
            KitchenStatus::Preparing => ['kitchen_status' => $to, 'kitchen_started_at' => $order->kitchen_started_at ?? Carbon::now(), 'ready_at' => null],
            // Ready means every change is made too.
            KitchenStatus::Ready => ['kitchen_status' => $to, 'ready_at' => Carbon::now(), 'kitchen_changes' => null, 'kitchen_updated_at' => null],
        });

        if ($to === KitchenStatus::Ready && $order->customer) {
            $where = $order->service_type === ServiceType::Delivery ? 'It is on its way soon.' : 'Please collect it at the counter.';
            $this->notifications->notify(
                $order->customer,
                NotificationType::OrderUpdate,
                'Your order is ready 🍽️',
                "Order {$order->token} at {$order->business->name} is ready. {$where}",
                ['link' => '/orders'],
            );
            $this->whatsapp->order('order_ready', $order);
        }
        if ($to === KitchenStatus::Ready) {
            $this->tellWaiter($order, $actor);
        }

        return $order->fresh('items');
    }

    /**
     * Food is ready: the staff member who took the order hears it on their
     * phone, so they can serve it. Not the person who marked it ready, and not
     * the owner (who sees every order anyway).
     */
    private function tellWaiter(Order $order, ?User $actor): void
    {
        if ($order->created_by === null || $order->created_by === $actor?->id) {
            return;
        }
        $waiter = User::find($order->created_by);
        if ($waiter === null || ! $waiter->isStaff() || ! $waiter->isActive()) {
            return;
        }
        $order->loadMissing(['diningTable', 'items']);
        $where = $order->diningTable ? "Table {$order->tableName()}" : $order->serviceLabel();
        $dishes = $order->items->take(4)->map(fn ($i) => "{$i->quantity}× {$i->name}")->join(', ');
        if ($order->items->count() > 4) {
            $dishes .= '…';
        }

        $this->notifications->notify(
            $waiter,
            NotificationType::OrderUpdate,
            "🍽️ Food ready · {$where}",
            "Order {$order->token}".($order->serial ? " (No. {$order->serial})" : '')." is ready to serve. {$dishes}",
            ['link' => '/business/orders', 'tag' => "ready-{$order->uuid}", 'kind' => 'ready', 'orderId' => (string) $order->uuid],
        );
    }

    /**
     * What a cart costs before it is placed: the same pricing place() uses, so
     * the cart shows exactly what the order will charge. Coins and the payment
     * split are left to the cart (they depend on toggles it owns).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     *
     * @throws ValidationException for an item that can't be sold (not for a bad coupon)
     */
    public function quote(Business $business, ?User $customer, array $items, ?string $couponCode, ?ServiceType $serviceType, int $coinsToUse = 0, ?string $phone = null): array
    {
        $priced = $this->priceItems($business, $items);
        $subtotal = $priced['subtotal'];

        $couponError = null;
        try {
            $discounts = $this->discounts($business, $customer, $subtotal, $couponCode);
        } catch (ValidationException $e) {
            $couponError = collect($e->errors())->flatten()->first();
            $discounts = $this->discounts($business, $customer, $subtotal, null);
        }

        $deliveryFee = $serviceType === ServiceType::Delivery ? $business->deliveryFee() : 0.0;
        $savings = round($discounts['billDiscount'] + $discounts['couponDiscount'], 2);
        $perks = $this->rewards->perks($business, $customer);
        // Coins the cart means to spend, capped exactly as place() caps them,
        // so a GST bill's tax (worked out after coins) matches the order.
        $coinDiscount = 0.0;
        if ($coinsToUse > 0 && $customer !== null) {
            $coinValue = max(1, (int) config('loyalty.coin_value', 1));
            $maxCoins = (int) min($this->loyalty->balanceForBusiness($customer, $business), floor(($subtotal - $savings) / $coinValue), $priced['comboCoinCap']);
            $coinDiscount = round(max(0, min($coinsToUse, $maxCoins)) * $coinValue, 2);
        }
        $quoteBill = $this->tax->compute($business, self::taxLines($priced['lines']), $savings + $coinDiscount, $deliveryFee, $this->tax->modeFor($business));

        return [
            // What this order earns for next time: the come-back coupon and a stamp.
            'next' => ['comeback' => $perks['comeback'], 'loyalty' => $perks['loyalty']],
            'subtotal' => $subtotal,
            'billDiscount' => $discounts['billDiscount'],
            // The bill discount this cart would get without a coupon (a coupon replaces it).
            'billDiscountAvailable' => $this->rewards->billDiscount($business, $subtotal),
            'billNudge' => $this->rewards->billNudge($business, $subtotal),
            'coupon' => $discounts['coupon'] ? $this->rewards->couponPayload($discounts['coupon']) : null,
            'couponDiscount' => $discounts['couponDiscount'],
            'couponError' => $couponError,
            'savings' => $savings,
            'deliveryFee' => $deliveryFee,
            'comboCoinCap' => $priced['comboCoinCap'],
            // Closed or paused: the cart says so instead of letting checkout fail.
            'acceptingOrders' => $business->acceptsOrders(),
            // After the coins sent as coinsToUse (none sent: before coins). With
            // GST on, the tax lines below are part of it.
            'total' => $quoteBill['total'],
            'coinDiscount' => $coinDiscount,
            'tax' => $quoteBill['mode'] !== null ? [
                'mode' => $quoteBill['mode'],
                'taxable' => $quoteBill['taxable'] ?? null,
                'cgst' => $quoteBill['cgst'],
                'sgst' => $quoteBill['sgst'],
                'serviceCharge' => $quoteBill['serviceCharge'],
                'serviceChargePercent' => $quoteBill['serviceChargePercent'],
                'roundOff' => $quoteBill['roundOff'],
            ] : null,
            'coupons' => $this->rewards->couponsFor($business, $customer, $phone)
                ->map(fn ($c) => $this->rewards->couponPayload($c) + [
                    'minBillMet' => $c->min_bill === null || $subtotal >= (float) $c->min_bill,
                    // A coupon replaces the bill discount (one offer per order).
                    'saves' => $c->min_bill === null || $subtotal >= (float) $c->min_bill
                        ? $c->discountFor($subtotal)
                        : 0.0,
                ])->all(),
        ];
    }

    /**
     * @return array{billDiscount: float, coupon: ?Coupon, couponDiscount: float}
     *
     * @throws ValidationException when the coupon can't be used
     */
    private function discounts(Business $business, ?User $customer, float $subtotal, ?string $couponCode): array
    {
        $billDiscount = $this->rewards->billDiscount($business, $subtotal);
        $coupon = null;
        $couponDiscount = 0.0;

        // One offer per order: a coupon replaces the shop's bill discount, so it
        // is only worth applying when it saves more.
        if ($couponCode !== null && trim($couponCode) !== '') {
            $coupon = $this->rewards->couponForCheckout($business, $customer, $couponCode, $subtotal);
            $couponDiscount = $coupon->discountFor($subtotal);
            if ($billDiscount > 0 && $couponDiscount <= $billDiscount) {
                throw ValidationException::withMessages(['couponCode' => [
                    "Your ₹{$billDiscount} bill discount already saves more. Only one offer or coupon works per order.",
                ]]);
            }
            $billDiscount = 0.0;
        }

        return ['billDiscount' => $billDiscount, 'coupon' => $coupon, 'couponDiscount' => $couponDiscount];
    }

    /**
     * Price each cart line from the database (never the client's prices) and
     * gather what the order affects: coins, the coin cap, and stock.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{lines: list<array<string, mixed>>, subtotal: float, coinsEarned: int, comboCoinCap: int, stockNeeds: array<int, int>}
     *
     * @throws ValidationException
     */
    private function priceItems(Business $business, array $items): array
    {
        $lines = [];
        $subtotal = 0.0;
        // Units each product sells in this order, alone or inside combos.
        $stockNeeds = [];
        $coinsEarned = 0;
        // Coins are a combo perk: the most a customer can spend is the sum of
        // each combo's owner-set "accept up to N coins", times its quantity.
        $comboCoinCap = 0;
        // Raw materials one unit of each line uses (only at shops counting raw stock).
        $countsRaw = $this->raw->enabledFor($business);

        foreach ($items as $item) {
            $quantity = max(1, (int) ($item['quantity'] ?? 1));

            if (($item['type'] ?? null) === 'combo') {
                $combo = $business->combos()->where('uuid', $item['id'])->first();
                if ($combo === null || ! $combo->isActiveNow()) {
                    throw ValidationException::withMessages(['items' => ['A combo in your cart is no longer available.']]);
                }
                foreach ($combo->items as $comboItem) {
                    if ($comboItem->product_id !== null) {
                        $stockNeeds[$comboItem->product_id] = ($stockNeeds[$comboItem->product_id] ?? 0)
                            + max(1, (int) $comboItem->quantity) * $quantity;
                    }
                }
                $unit = (float) $combo->combo_price;
                $earn = (int) ($combo->coins_earned ?? 0);
                $coinsEarned += $earn * $quantity;
                $comboCoinCap += (int) ($combo->coins_accepted ?? 0) * $quantity;
                $lines[] = [
                    'combo_id' => $combo->id,
                    'item_type' => 'combo',
                    'note' => self::itemNote($item['note'] ?? null),
                    'raw_per_unit' => $countsRaw ? ($this->raw->perUnitOfCombo($combo) ?: null) : null,
                    'name' => $combo->name,
                    // Sizes the combo's name does not say: the kitchen must know Half from Full.
                    'options' => ($inside = $combo->contents()) !== [] ? ['variant' => null, 'addons' => $inside] : null,
                    'unit_price' => $unit,
                    'tax_rate' => $combo->tax_rate !== null ? (float) $combo->tax_rate : null,
                    'quantity' => $quantity,
                    'coins_earned' => $earn,
                ];
            } else {
                $product = $business->products()->where('uuid', $item['id'])->with('promotions')->first();
                if ($product === null || ! $product->is_visible || ! $product->in_stock) {
                    throw ValidationException::withMessages(['items' => ['A product in your cart is no longer available.']]);
                }
                $stockNeeds[$product->id] = ($stockNeeds[$product->id] ?? 0) + $quantity;
                $variantId = $item['variant'] ?? null;
                $addonIds = array_values($item['addons'] ?? []);
                try {
                    $unit = $product->priceFor($variantId, $addonIds);
                } catch (\InvalidArgumentException $e) {
                    throw ValidationException::withMessages(['items' => ["{$product->name}: {$e->getMessage()}"]]);
                }
                // Snapshot the picks by name, as the line's name and price are.
                $variant = collect($product->variants())->firstWhere('id', $variantId);
                $variantLabel = $variant ? Product::variantLabel($variant) : null;
                $addons = collect($product->addons())->whereIn('id', $addonIds)->pluck('name')->values()->all();
                $lines[] = [
                    'product_id' => $product->id,
                    'item_type' => 'product',
                    'note' => self::itemNote($item['note'] ?? null),
                    'name' => $variantLabel ? "{$product->name} ({$variantLabel})" : $product->name,
                    'options' => $variant || $addons !== []
                        ? ['variant' => $variantLabel, 'addons' => $addons]
                        : null,
                    'raw_per_unit' => $countsRaw ? ($this->raw->perUnit($product, $variant ? (string) $variantId : null) ?: null) : null,
                    // The menu offer that priced this line, for the Grow page's "used by" count.
                    'promotion_id' => $product->activePromotion($variantId)?->id,
                    'unit_price' => $unit,
                    'tax_rate' => $product->tax_rate !== null ? (float) $product->tax_rate : null,
                    'quantity' => $quantity,
                    'coins_earned' => 0,
                ];
            }

            $subtotal += $unit * $quantity;
        }

        return [
            'lines' => $lines,
            'subtotal' => round($subtotal, 2),
            'coinsEarned' => $coinsEarned,
            'comboCoinCap' => $comboCoinCap,
            'stockNeeds' => $stockNeeds,
        ];
    }

    /**
     * Validate and normalise the service context against what the business offers.
     * Returns `[ServiceType, ?BusinessTable, ?string address]`.
     *
     * @return array{0: ServiceType, 1: ?BusinessTable, 2: ?string}
     *
     * @throws ValidationException
     */
    private function resolveService(Business $business, ?ServiceType $serviceType, ?string $tableUuid, ?string $serviceAddress): array
    {
        // Default to the business's preferred mode when the client sends none.
        $serviceType ??= $business->serviceModes()[0] ?? ServiceType::default();

        if (! $business->offersService($serviceType)) {
            throw ValidationException::withMessages([
                'serviceType' => ["This shop doesn't offer {$serviceType->label()}."],
            ]);
        }

        $table = null;
        if ($tableUuid !== null && $tableUuid !== '') {
            if ($serviceType !== ServiceType::DineIn) {
                throw ValidationException::withMessages(['table' => ['A table can only be set for dine-in orders.']]);
            }
            $table = $business->tables()->where('uuid', $tableUuid)->where('status', 'active')->first();
            if ($table === null) {
                throw ValidationException::withMessages(['table' => ['That table is not available.']]);
            }
        }

        $serviceAddress = $serviceType === ServiceType::Delivery ? trim((string) $serviceAddress) : null;
        if ($serviceType === ServiceType::Delivery && $serviceAddress === '') {
            throw ValidationException::withMessages(['serviceAddress' => ['A delivery address is required.']]);
        }

        return [$serviceType, $table, $serviceAddress ?: null];
    }

    /**
     * The contact number and map pin for a home delivery. The number falls back
     * to the one on the customer's account; a pin is optional (a typed address
     * is enough) but must come as a pair.
     *
     * @param  array{phone?: ?string, lat?: float|string|null, lng?: float|string|null}  $delivery
     * @return array{phone: string, lat: ?float, lng: ?float}
     *
     * @throws ValidationException
     */
    private function resolveDelivery(User $customer, array $delivery): array
    {
        $phone = preg_replace('/\D/', '', (string) ($delivery['phone'] ?? ''));
        if ($phone === '') {
            $phone = preg_replace('/\D/', '', (string) $customer->phone);
        }
        // Keep the last ten digits so "+91 98765 43210" and "09876543210" both fit.
        $phone = strlen($phone) > 10 ? substr($phone, -10) : $phone;
        if (! preg_match('/^[6-9]\d{9}$/', $phone)) {
            throw ValidationException::withMessages(['deliveryPhone' => ['Enter a valid 10-digit mobile number for the delivery.']]);
        }

        $lat = $delivery['lat'] ?? null;
        $lng = $delivery['lng'] ?? null;
        $hasPin = $lat !== null && $lng !== null && $lat !== '' && $lng !== '';

        return [
            'phone' => $phone,
            'lat' => $hasPin ? round((float) $lat, 7) : null,
            'lng' => $hasPin ? round((float) $lng, 7) : null,
        ];
    }

    /**
     * Move an order to the next state. Enforces the allowed transitions.
     *
     * @throws ValidationException
     */
    /**
     * @param  list<array{method: string, amount?: float|int|string|null}>|null  $payments  a bill paid in parts
     */
    public function transition(Order $order, OrderStatus $to, User $actor, ?PaymentMethod $paymentMethod = null, ?string $reason = null, ?array $payments = null, ?int $prepMinutes = null): Order
    {
        $allowed = match ($order->status) {
            OrderStatus::Placed => [OrderStatus::Confirmed, OrderStatus::Cancelled],
            OrderStatus::Confirmed => [OrderStatus::Paid, OrderStatus::Cancelled],
            OrderStatus::Paid => [OrderStatus::Completed],
            default => [],
        };

        if (! in_array($to, $allowed, true)) {
            throw ValidationException::withMessages([
                'status' => ["Can't move this order from {$order->status->value} to {$to->value}."],
            ]);
        }

        return DB::transaction(function () use ($order, $to, $actor, $paymentMethod, $reason, $payments, $prepMinutes): Order {
            match ($to) {
                OrderStatus::Confirmed => $this->markConfirmed($order, $prepMinutes),
                OrderStatus::Paid => $this->markPaid($order, $actor, $paymentMethod, $payments),
                OrderStatus::Completed => $this->markCompleted($order),
                OrderStatus::Cancelled => $this->markCancelled($order, $actor, $reason),
                default => null,
            };

            return $order->fresh('items');
        });
    }

    /**
     * Close many orders whose money is in. One that can not be closed never
     * stops the others.
     *
     * @param  list<array{id: string, payment_method: string}>  $wanted
     * @return array{done: list<string>, amount: float, skipped: list<array{id: string, token: string|null, reason: string}>}
     */
    public function completeMany(Business $business, array $wanted, User $actor): array
    {
        $orders = $business->orders()->where('status', '!=', OrderStatus::AwaitingPayment->value)
            ->whereIn('uuid', array_column($wanted, 'id'))
            ->with(['items', 'diningTable:id,label', 'business'])->get()->keyBy('uuid');
        $done = [];
        $skipped = [];
        $amount = 0.0;

        foreach ($wanted as $pick) {
            $order = $orders[$pick['id']] ?? null;
            $why = match (true) {
                $order === null => 'This order was not found.',
                $order->status === OrderStatus::Placed => 'Accept it first.',
                $order->status === OrderStatus::Cancelled => 'It was cancelled.',
                $order->status === OrderStatus::Completed => 'It is already done.',
                default => null,
            };
            if ($why === null) {
                try {
                    $open = $order->status === OrderStatus::Confirmed;
                    $due = $open ? $order->amountDue() : 0.0;
                    // Already paid in full online: nothing was taken at the counter.
                    $open
                        ? $this->transition($order, OrderStatus::Paid, $actor, $due > 0 ? PaymentMethod::from($pick['payment_method']) : null)
                        : $this->transition($order, OrderStatus::Completed, $actor);
                    $amount += $due;
                    $done[] = $pick['id'];

                    continue;
                } catch (ValidationException $e) {
                    $why = collect($e->errors())->flatten()->first() ?? 'It could not be closed.';
                }
            }
            $skipped[] = ['id' => $pick['id'], 'token' => $order?->token, 'reason' => $why];
        }

        return ['done' => $done, 'amount' => round($amount, 2), 'skipped' => $skipped];
    }

    /**
     * The shop took the order and said how long it takes. The timer runs from
     * now; a pickup the customer set for later is ready by then instead.
     * Tell the customer, who may be watching the page.
     */
    private function markConfirmed(Order $order, ?int $prepMinutes = null): void
    {
        $now = Carbon::now();
        $minutes = $this->clampPrep($prepMinutes ?? $order->business->serviceSetting?->prepMinutes() ?? 15);
        $readyBy = $now->copy()->addMinutes($minutes);
        if ($order->pickup_at !== null && $order->pickup_at->gt($readyBy)) {
            $readyBy = $order->pickup_at->copy();
        }

        $order->update([
            'status' => OrderStatus::Confirmed,
            'confirmed_at' => $now,
            'prep_minutes' => $minutes,
            'ready_by' => $readyBy,
            // Accepted: straight onto the kitchen screen, where the shop has one.
            'kitchen_status' => $order->business->usesKitchen() ? KitchenStatus::Queued : null,
        ]);

        if ($order->customer) {
            $at = $readyBy->copy()->timezone(config('app.business_timezone'))->format('h:i A');
            $this->notifications->notify(
                $order->customer,
                NotificationType::OrderUpdate,
                'Order accepted 👨‍🍳',
                "{$order->business->name} accepted your order {$order->token}. It will be ready by {$at}.",
                ['link' => '/orders'],
            );
            $this->whatsapp->order('order_accepted', $order);
        }
    }

    private function markCompleted(Order $order): void
    {
        $order->update(['status' => OrderStatus::Completed, 'completed_at' => Carbon::now()]);
        $this->releaseAdvance($order);

        if ($order->customer) {
            $this->notifications->notify(
                $order->customer,
                NotificationType::OrderUpdate,
                'Order completed ✅',
                "Your order {$order->token} at {$order->business->name} is complete. Thank you!",
                ['link' => '/orders'],
            );
            $this->whatsapp->order('order_completed', $order);
        }
    }

    /** @param  list<array<string, mixed>>|null  $payments */
    private function markPaid(Order $order, User $actor, ?PaymentMethod $paymentMethod = null, ?array $payments = null): void
    {
        // The customer chose UPI and the shop closes the order without saying how.
        if ($paymentMethod === null && empty($payments) && $order->upi_state === Order::UPI_WAITING) {
            $paymentMethod = PaymentMethod::Upi;
        }
        [$method, $split, $onKhata] = $this->withUpiPaid($order, $this->settle($order, $paymentMethod, $payments));
        $order->update([
            'status' => OrderStatus::Paid,
            'paid_at' => Carbon::now(),
            'paid_by' => $actor->id,
            'payment_method' => $method,
            'payment_split' => $split,
            // Paid another way after all: that UPI payment is not missing any more.
            ...($order->upi_state !== null && $order->upi_state !== Order::UPI_RECEIVED ? ['upi_state' => null] : []),
        ]);

        // The bill's invoice number; a shop billing GST per bill pays per bill.
        $this->tax->assignInvoiceNumber($order);
        if ($onKhata > 0) {
            $this->khata->creditOrder($order, $onKhata, $actor);
        }
        if ($order->tax_mode !== null) {
            $this->usage->record($order->business, 'billing', $order->uuid);
        }

        // Credit the coins the combos promised.
        if ($order->coins_earned > 0 && $order->customer) {
            $this->loyalty->award($order->customer, CoinSource::OrderEarn, $order->business, [
                'amount' => $order->coins_earned,
                'reference' => $order,
                'description' => "Order {$order->token} reward",
            ]);
        }

        // Mint any next-visit coupons the combos offered, and the shop's own
        // come-back / loyalty coupons.
        $this->mintCoupons($order);
        $earned = $this->rewards->issueAfterPaid($order);

        // Paid is done: the order completes with the payment, so the shop has
        // no separate "Complete" step and the customer gets one message, not two.
        // Food still being made stays on the kitchen screen (see KitchenController).
        $order->update(['status' => OrderStatus::Completed, 'completed_at' => $order->paid_at]);
        // A table bill paid at the end (Quick order, waiter, POS on a table):
        // the food was eaten, so the kitchen ticket is done too. Without this
        // it sat as "In kitchen" on the order and the kitchen screen for hours.
        if ($order->table_id !== null && $order->kitchen_status !== null && $order->kitchen_status !== KitchenStatus::Ready) {
            // Ready just before the payment, so it is not "waiting for pickup" either.
            $order->update(['kitchen_status' => KitchenStatus::Ready, 'ready_at' => $order->paid_at->copy()->subSecond(), 'kitchen_changes' => null, 'kitchen_updated_at' => null]);
        }
        // An advance kept back for this order goes to the shop now.
        $this->releaseAdvance($order);
        // A POS bill with the shop's next-visit offer on: the paid bill and a
        // one-time code for the next visit go together on WhatsApp.
        app(NextVisitService::class)->afterPaid($order);
        // A counter order paid at the end gets its paid bill on WhatsApp (shop's setting).
        $this->whatsapp->autoBill($order);

        if ($order->customer) {
            $coins = $order->coins_earned > 0 ? " You earned {$order->coins_earned} coins." : '';
            if ($earned !== []) {
                $coins .= ' New reward unlocked: '.collect($earned)->map(fn ($c) => $c->label())->join(', ').' on your next order.';
            }
            $this->notifications->notify(
                $order->customer,
                NotificationType::OrderUpdate,
                (float) $order->upi_paid > 0 ? 'Order completed ✅' : 'Payment received ✅',
                "Your order {$order->token} at {$order->business->name} is ".((float) $order->upi_paid > 0 ? 'complete' : 'paid').". Thank you!{$coins}",
                ['link' => '/wallet'],
            );
        }
    }

    /**
     * How the counter part of a bill was paid: one way, or split between
     * cash / UPI / card / khata. A part without an amount takes what is left.
     * Defaults to cash -- the common counter case -- and an order already paid
     * online in full had nothing collected at the counter, so it is online.
     *
     * @param  list<array<string, mixed>>|null  $payments
     * @return array{0: PaymentMethod, 1: list<array{method: string, amount: float}>|null, 2: float}
     *
     * @throws ValidationException
     */
    private function settle(Order $order, ?PaymentMethod $single, ?array $payments): array
    {
        $due = $order->amountDue();
        if (empty($payments) || $due <= 0) {
            $method = $single ?? ($order->isPaidOnline() && $due <= 0 ? PaymentMethod::Online : PaymentMethod::Cod);

            return [$method, null, $method === PaymentMethod::Credit ? $due : 0.0];
        }

        $parts = [];
        $rest = null;
        foreach ($payments as $p) {
            $method = PaymentMethod::tryFrom((string) ($p['method'] ?? ''));
            if ($method === null) {
                throw ValidationException::withMessages(['payments' => ['Pick how each part was paid.']]);
            }
            $amount = $p['amount'] ?? null;
            if ($amount === null || $amount === '') {
                if ($rest !== null) {
                    throw ValidationException::withMessages(['payments' => ['Only one part can be "the rest".']]);
                }
                $rest = $method->value;

                continue;
            }
            $amount = round((float) $amount, 2);
            if ($amount <= 0) {
                continue;
            }
            $parts[$method->value] = round(($parts[$method->value] ?? 0) + $amount, 2);
        }

        $sum = round(array_sum($parts), 2);
        if ($rest !== null) {
            $left = round($due - $sum, 2);
            if ($left <= 0) {
                throw ValidationException::withMessages(['payments' => ["The parts already cover the bill of Rs {$due}."]]);
            }
            $parts[$rest] = round(($parts[$rest] ?? 0) + $left, 2);
            $sum = $due;
        }
        if ($parts === [] || abs($sum - $due) > 0.01) {
            throw ValidationException::withMessages(['payments' => ["The parts add up to Rs {$sum}, but the bill is Rs {$due}."]]);
        }

        arsort($parts);
        $split = count($parts) > 1
            ? array_map(fn ($m, $a) => ['method' => $m, 'amount' => (float) $a], array_keys($parts), array_values($parts))
            : null;

        return [PaymentMethod::from((string) array_key_first($parts)), $split, (float) ($parts[PaymentMethod::Credit->value] ?? 0)];
    }

    /**
     * What the shop already received on its UPI goes on the bill beside what
     * was collected when it closed.
     *
     * @param  array{0: PaymentMethod, 1: list<array{method: string, amount: float}>|null, 2: float}  $settled
     * @return array{0: PaymentMethod, 1: list<array{method: string, amount: float}>|null, 2: float}
     */
    private function withUpiPaid(Order $order, array $settled): array
    {
        [$method, $split, $onKhata] = $settled;
        $due = $order->amountDue();
        $online = $order->isPaidOnline() ? (float) $order->online_amount : 0.0;
        $upi = min((float) $order->upi_paid, round((float) $order->total - $online, 2));
        if ($upi <= 0) {
            return $settled;
        }
        if ($due <= 0) {
            return [PaymentMethod::Upi, null, 0.0];
        }

        $parts = [];
        foreach ($split ?? [['method' => $method->value, 'amount' => $due]] as $p) {
            $parts[$p['method']] = (float) $p['amount'];
        }
        $parts[PaymentMethod::Upi->value] = round(($parts[PaymentMethod::Upi->value] ?? 0) + $upi, 2);
        arsort($parts);

        return [
            PaymentMethod::from((string) array_key_first($parts)),
            count($parts) > 1 ? array_map(fn ($m, $a) => ['method' => $m, 'amount' => $a], array_keys($parts), array_values($parts)) : null,
            $onKhata,
        ];
    }

    private function markCancelled(Order $order, ?User $actor = null, ?string $reason = null): void
    {
        // Refund first: if the gateway refuses, the cancel is refused with it,
        // rather than the order going away with the customer's money still held.
        if ($order->isPaidOnline()) {
            $this->payments->refundFor($order);
        }

        $wasAccepted = $order->status === OrderStatus::Confirmed;
        $order->update([
            'status' => OrderStatus::Cancelled,
            'cancelled_at' => Carbon::now(),
            'cancelled_by' => $actor?->id,
            'cancel_reason' => $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 160) : null,
        ]);

        if ($actor !== null && $actor->isStaff()) {
            $this->ownerAlerts->raise(
                $order->business,
                'order_cancelled',
                "Order {$order->token} cancelled by {$actor->name}",
                trim(OwnerAlertService::money((float) $order->total).($wasAccepted ? ', after it went to the kitchen' : '').'. '
                    .($order->cancel_reason ? "Reason: {$order->cancel_reason}" : 'No reason given.')),
                $wasAccepted ? 'danger' : 'warning',
                ['orderId' => $order->uuid],
                $actor,
            );
        }
        $this->stock->restore($order);
        $this->rewards->release($order);

        // Return any coins spent on the order.
        if ($order->coins_used > 0 && $order->customer) {
            $this->loyalty->refund($order->customer, $order->coins_used, $order->business, $order, "Refund for cancelled order {$order->token}");
        }

        if ($order->customer) {
            $this->notifications->notify(
                $order->customer,
                NotificationType::OrderUpdate,
                'Order cancelled',
                "Your order {$order->token} at {$order->business->name} was cancelled."
                    .((float) $order->upi_paid > 0 ? ' Ask the shop for your '.OwnerAlertService::money((float) $order->upi_paid).' back.' : ''),
                ['link' => '/wallet'],
            );
            $this->whatsapp->order('order_cancelled', $order);
        }
    }

    /**
     * The shop's answer to "print a cancel KOT?", for the food taken off up to
     * `$upTo`: printed or not, it is never asked again. Food cancelled after
     * that moment (on another device) still waits for its own answer.
     */
    public function answerCancelKot(Order $order, bool $printed, Carbon $upTo): Order
    {
        return DB::transaction(function () use ($order, $printed, $upTo): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            $lines = array_map(function (array $c) use ($printed, $upTo): array {
                if (($c['kot'] ?? null) === 'ask' && Carbon::parse($c['at'])->lte($upTo)) {
                    $c['kot'] = $printed ? 'printed' : 'skipped';
                }

                return $c;
            }, $order->cancelled_items ?? []);
            $order->forceFill(['cancelled_items' => $lines === [] ? null : $lines])->saveQuietly();

            return $order;
        });
    }

    /** Create a reward coupon for each combo in the order that offers one. */
    private function mintCoupons(Order $order): void
    {
        if (! $order->customer) {
            return;
        }

        $comboIds = $order->items->whereNotNull('combo_id')->pluck('combo_id')->unique();
        $combos = Combo::whereIn('id', $comboIds)->whereNotNull('next_visit_coupon')->get();

        foreach ($combos as $combo) {
            Reward::create([
                'customer_id' => $order->customer_id,
                'business_id' => $order->business_id,
                'offer_id' => null,
                'title' => $combo->next_visit_coupon,
                'reward_value' => $combo->next_visit_coupon,
                'type' => 'coupon',
                'status' => RewardStatus::Active,
                'won_at' => Carbon::now(),
                'expires_at' => Carbon::now()->addDays(30),
            ]);
        }
    }

    /**
     * A discount given at the counter: a percent or a fixed amount off what is
     * left after the shop's own offers. Staff may give it only with the
     * "discount" permission and up to their limit; the owner has no limit.
     *
     * @param  array{type?: string, value?: float|int|string, reason?: ?string}|null  $wanted
     * @return array{amount: float, percent: ?float, reason: ?string}
     *
     * @throws ValidationException
     */
    private function manualDiscount(User $actor, float $base, ?array $wanted): array
    {
        $value = (float) ($wanted['value'] ?? 0);
        if ($wanted === null || $value <= 0 || $base <= 0) {
            return ['amount' => 0.0, 'percent' => null, 'reason' => null];
        }
        if (! $actor->canAtShop('discount')) {
            throw ValidationException::withMessages(['discount' => ['You are not allowed to give discounts. Please ask the owner.']]);
        }

        $isPercent = ($wanted['type'] ?? 'percent') === 'percent';
        $percent = $isPercent ? min(100.0, $value) : null;
        $amount = round($isPercent ? $base * $percent / 100 : min($value, $base), 2);
        $effective = $base > 0 ? $amount / $base * 100 : 0.0;

        $limit = $actor->isStaff() ? $actor->staffProfile?->max_discount_percent : null;
        if ($limit !== null && $effective > (float) $limit + 0.001) {
            throw ValidationException::withMessages(['discount' => ['Your discount limit is '.rtrim(rtrim(number_format((float) $limit, 2), '0'), '.').'% of the bill.']]);
        }
        $reason = trim((string) ($wanted['reason'] ?? ''));

        return ['amount' => $amount, 'percent' => $percent, 'reason' => $reason !== '' ? mb_substr($reason, 0, 120) : null];
    }

    /** Tell the owner about a staff discount at or above their alert limit. */
    private function discountAlert(Order $order, User $actor): void
    {
        if (! $actor->isStaff()) {
            return;
        }
        $base = (float) $order->subtotal - (float) $order->bill_discount - (float) $order->coupon_discount;
        $percent = $base > 0 ? round((float) $order->manual_discount / $base * 100, 1) : 0.0;
        $threshold = (float) ($order->business->posSettings()->alerts()['discountPercent'] ?? 10);
        if ($percent + 0.001 < $threshold) {
            return;
        }
        $this->ownerAlerts->raise(
            $order->business,
            'discount',
            "{$percent}% discount by {$actor->name} · Order {$order->token}",
            OwnerAlertService::money((float) $order->manual_discount).' off a '.OwnerAlertService::money($base).' bill. '
                .($order->discount_reason ? "Reason: {$order->discount_reason}" : 'No reason given.'),
            'warning',
            ['orderId' => $order->uuid],
            $actor,
            "discount:{$order->uuid}:".(int) round((float) $order->manual_discount * 100),
        );
    }

    /**
     * Priced lines as TaxService reads them.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{amount: float, rate: float|null}>
     */
    private static function taxLines(array $lines): array
    {
        return array_map(fn ($l) => [
            'amount' => (float) $l['unit_price'] * (int) $l['quantity'],
            'rate' => $l['tax_rate'] ?? null,
        ], $lines);
    }

    /**
     * Priced lines with the GST each one carries, ready to save.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $bill  TaxService::compute()
     * @return list<array<string, mixed>>
     */
    private static function withTax(array $lines, array $bill): array
    {
        foreach ($lines as $i => $line) {
            $lines[$i]['tax_rate'] = $bill['lines'][$i]['rate'] ?? null;
            $lines[$i]['taxable_value'] = $bill['lines'][$i]['taxable'] ?? null;
            $lines[$i]['tax_amount'] = $bill['lines'][$i]['tax'] ?? null;
        }

        return $lines;
    }

    /** A short numeric token unique among the business's active orders. */
    /** A dish's note for the kitchen ("less spicy"), tidied; null when empty. */
    private static function itemNote(mixed $note): ?string
    {
        $note = trim(preg_replace('/\s+/', ' ', (string) $note) ?? '');

        return $note === '' ? null : mb_substr($note, 0, 120);
    }

    private function uniqueToken(Business $business): string
    {
        do {
            $token = str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT);
            // AwaitingPayment counts too: it holds its token, and once paid it
            // becomes Placed alongside whatever took the same number meanwhile.
            $exists = $business->orders()
                ->where('token', $token)
                ->where(fn ($q) => $q
                    ->whereIn('status', array_map(
                        fn ($s) => $s->value,
                        [...OrderStatus::active(), OrderStatus::AwaitingPayment],
                    ))
                    // Paid (so completed) but still being made: the kitchen calls it by token.
                    ->orWhere(fn ($k) => $k
                        ->where('status', OrderStatus::Completed->value)
                        ->whereNotNull('kitchen_status')
                        ->where('completed_at', '>=', now()->subHours(12))))
                ->exists();
        } while ($exists);

        return $token;
    }
}
