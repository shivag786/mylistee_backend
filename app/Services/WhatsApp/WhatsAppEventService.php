<?php

namespace App\Services\WhatsApp;

use App\Enums\OrderStatus;
use App\Enums\ServiceType;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\Order;
use App\Models\ShopCustomer;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use Illuminate\Support\Facades\DB;

/**
 * Listee's automatic WhatsApp messages — order updates to the customer and the
 * new-order alert to the shop. Each goes out only while the admin has
 * automatic messages on and picked an approved template for it (admin →
 * WhatsApp → Auto messages); otherwise this does nothing and the app's own
 * push notifications carry on alone.
 *
 * To keep the bill small: a person who has the Listee app (and so gets a free
 * push) is skipped while "skip app users" is on, and one order never gets the
 * same update twice.
 *
 * Sending waits for the order's transaction to commit and then for the HTTP
 * response to go out, so a slow Meta never slows down placing an order.
 */
class WhatsAppEventService
{
    public function __construct(
        private readonly WhatsAppSettings $settings,
        private readonly WhatsAppSender $sender,
        private readonly WhatsAppShopWalletService $shopWallet,
    ) {}

    /**
     * The approved template set for an event, or null when it's not in use.
     * Order messages also need automatic messages switched on; the login code
     * only needs WhatsApp on.
     */
    public function templateFor(string $event): ?WhatsAppTemplate
    {
        // The login code and the shop's own payment request only need WhatsApp
        // on; the automatic order updates also need automatic messages on.
        $alwaysOn = in_array($event, ['otp', 'order_payment', 'order_receipt', 'next_visit_offer', 'shop_order_alert', 'order_update_customer', 'game_won'], true);
        if (! $this->settings->active() || (! $alwaysOn && ! $this->settings->autoMessages())) {
            return null;
        }
        $uuid = $this->settings->eventTemplate($event);
        if ($uuid === null) {
            return null;
        }

        $template = WhatsAppTemplate::query()->where('uuid', $uuid)->first();

        return $template?->isApproved() ? $template : null;
    }

    /** An order message: `order_placed_owner` goes to the shop, the rest to the customer. */
    public function order(string $event, Order $order): void
    {
        $template = $this->templateFor($event);
        if ($template === null) {
            return;
        }

        $order->loadMissing(['business.owner', 'customer:id,name,phone', 'items']);
        $business = $order->business;
        $toShop = $event === 'order_placed_owner';
        $phone = $toShop
            ? ($business?->whatsapp ?: $business?->phone ?: $business?->owner?->phone)
            : $order->customer?->phone;
        if ($business === null || blank($phone)) {
            return;
        }

        // The app already told them, for free.
        if ($this->settings->skipAppUsers() && $this->hasApp($toShop ? $business->owner : $order->customer)) {
            return;
        }

        $ref = "order:{$order->uuid}:{$event}";
        if ($this->sender->alreadySent($ref)) {
            return;
        }

        $context = WhatsAppSender::shopContext($business) + $this->orderContext($order);
        DB::afterCommit(fn () => SendWhatsAppMessage::dispatchAfterResponse($template->id, (string) $phone, $event, $context, $business->id, $ref));
    }

    /**
     * Which bill message fits the order now: a payment request (with Pay now)
     * while money is due, the paid bill once it is settled, or null for a
     * cancelled order.
     */
    public function billKind(Order $order): ?string
    {
        if ($order->status === OrderStatus::Cancelled) {
            return null;
        }
        $open = in_array($order->status, [OrderStatus::Placed, OrderStatus::Confirmed], true);

        return $open && $order->amountDue() > 0 ? 'payment' : 'receipt';
    }

    /**
     * Why the shop can't send the bill on WhatsApp for this order right now,
     * or null when it can. Shared by the button, the final bill and the
     * automatic send.
     */
    public function billBlockedReason(Order $order): ?string
    {
        $order->loadMissing(['business', 'customer:id,name,phone']);
        $business = $order->business;
        if ($business === null) {
            return 'Order not found.';
        }
        $kind = $this->billKind($order);
        $event = $kind === 'payment' ? 'order_payment' : 'order_receipt';

        return match (true) {
            ($business->posSettings()->pay_message ?? 'off') === 'off' => 'WhatsApp bill is off. Turn it on in Settings → Orders & payment.',
            $kind === null => 'This order is cancelled.',
            $this->paymentPhone($order) === null => 'This order has no customer mobile number.',
            $kind === 'payment' && blank($business->posSettings()->upi_id) => 'Add your UPI ID first (POS → UPI), so the customer can pay.',
            $this->templateFor($event) === null => $kind === 'payment'
                ? 'Payment message is not ready yet. Listee will switch it on soon.'
                : 'Paid bill message is not ready yet. Listee will switch it on soon.',
            default => $this->shopWallet->lowReason($business, 'utility'),
        };
    }

    /**
     * Send the bill now (the "WhatsApp bill" button, or the final bill), so
     * the screen can say whether it went. A second tap within a minute is the
     * same message, not a new one.
     */
    public function sendBill(Order $order): WhatsAppMessage|string
    {
        $reason = $this->billBlockedReason($order);
        if ($reason !== null) {
            return $reason;
        }
        $kind = (string) $this->billKind($order);
        $event = $kind === 'payment' ? 'order_payment' : 'order_receipt';

        return $this->sender->send(
            $this->templateFor($event),
            (string) $this->paymentPhone($order),
            $event,
            $this->billContext($order, $kind),
            [],
            $order->business_id,
            null,
            "order:{$order->uuid}:{$kind}:".now()->format('YmdHi'),
            $order->id,
        );
    }

    /**
     * The shop chose "send by itself": the bill goes out after a counter bill
     * is saved (paid, or "pay later" for takeaway) and when a counter order
     * is paid at the end. A dine-in table still eating gets nothing until its
     * final bill. One automatic bill per order, and no paid bill after a
     * payment request already went.
     */
    public function autoBill(Order $order): void
    {
        $order->loadMissing('business');
        if (($order->business?->posSettings()->pay_message ?? 'off') !== 'auto' || $order->source !== 'counter') {
            return;
        }
        $kind = $this->billKind($order);
        if ($kind === null || $this->billBlockedReason($order) !== null) {
            return;
        }
        $serviceType = $order->service_type instanceof ServiceType ? $order->service_type : ServiceType::tryFrom((string) $order->service_type);
        if ($kind === 'payment' && $serviceType === ServiceType::DineIn) {
            return;
        }
        if ($this->billSent($order)) {
            return;
        }
        // The next-visit message carries the paid bill too: one message, not two.
        if ($kind === 'receipt' && app(NextVisitService::class)->covers($order)) {
            return;
        }

        $event = $kind === 'payment' ? 'order_payment' : 'order_receipt';
        $template = $this->templateFor($event);
        $phone = (string) $this->paymentPhone($order);
        $context = $this->billContext($order, $kind);
        $businessId = $order->business_id;
        $orderId = $order->id;
        $ref = "order:{$order->uuid}:{$kind}";
        DB::afterCommit(fn () => SendWhatsAppMessage::dispatchAfterResponse($template->id, $phone, $event, $context, $businessId, $ref, $orderId));
    }

    /** A bill message for this order already went out (or is on its way). */
    public function billSent(Order $order): bool
    {
        return WhatsAppMessage::query()
            ->where('order_id', $order->id)
            ->whereIn('purpose', ['order_payment', 'order_receipt', NextVisitService::PURPOSE])
            ->where('status', '!=', 'failed')
            ->exists();
    }

    /**
     * The shop's own test: a payment request (or, with no UPI ID yet, a paid
     * bill) for ₹1 to the owner's mobile, paid from the shop's balance. Its
     * button opens a sample bill with the shop's real UPI, so the owner can
     * check Pay now end to end.
     */
    public function sendTest(Business $business, User $actor): WhatsAppMessage|string
    {
        $business->loadMissing('owner');
        $phone = ShopCustomer::normalizePhone($business->owner?->phone ?: $actor->phone ?: $business->phone);
        $kind = filled($business->posSettings()->upi_id) ? 'payment' : 'receipt';
        $template = $this->templateFor($kind === 'payment' ? 'order_payment' : 'order_receipt')
            ?? $this->templateFor($kind === 'payment' ? 'order_receipt' : 'order_payment');
        $reason = match (true) {
            ! $this->settings->active() => 'WhatsApp is not switched on yet. Please try later.',
            $phone === null => 'Add your mobile number in your profile first.',
            $template === null => 'Bill messages are not ready yet. Listee will switch them on soon.',
            default => $this->shopWallet->lowReason($business, 'utility'),
        };
        if ($reason !== null) {
            return $reason;
        }

        $context = WhatsAppSender::shopContext($business) + [
            'customer_name' => trim((string) ($business->owner?->name ?? $actor->name)) ?: null,
            'order_token' => 'TEST',
            'order_total' => '₹1',
            'bill_total' => '₹1',
            'amount_due' => '₹1',
            'order_item_list' => '1 x Test item',
            'order_amount' => '1',
            'order_items' => '1 item',
            'order_service' => 'Test',
            'order_pay_id' => 'demo-'.$business->uuid,
            'bill_pdf' => route('bill.pdf', ['uuid' => 'demo-'.$business->uuid]),
        ];

        return $this->sender->send($template, $phone, 'shop_test', $context, [], $business->id);
    }

    /** The customer's number: their account, else the mobile typed at the counter. */
    public function paymentPhone(Order $order): ?string
    {
        return ShopCustomer::normalizePhone($order->customer?->phone ?: $order->delivery_phone);
    }

    /** @return array<string, string|null> */
    public function billContext(Order $order, string $kind): array
    {
        $order->loadMissing(['business.owner', 'customer:id,name,phone', 'items']);
        $context = WhatsAppSender::shopContext($order->business) + $this->orderContext($order);
        $amount = $kind === 'payment' ? $order->amountDue() : (float) $order->total;
        $context['order_amount'] = rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');
        $context['order_total'] = '₹'.$context['order_amount'];
        $context['amount_due'] = '₹'.rtrim(rtrim(number_format($kind === 'payment' ? $order->amountDue() : 0, 2, '.', ''), '0'), '.');
        $context['bill_pdf'] = route('bill.pdf', ['uuid' => $order->uuid]);
        $context['customer_name'] = $context['customer_name'] ?? (trim((string) $order->customer_label) ?: null);

        return $context;
    }

    /** Signed in to the Listee app or web with notifications on, used in the last 30 days. */
    private function hasApp(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return DB::table('device_tokens')
            ->where('user_id', $user->id)
            ->where(fn ($q) => $q->whereNull('last_used_at')->orWhere('last_used_at', '>=', now()->subDays(30)))
            ->exists();
    }

    /**
     * "2 x Masala Chai, 1 x Samosa" on one line — WhatsApp refuses line breaks
     * inside a filled-in blank — cut short with "+3 more" when it runs long.
     */
    public static function itemList(Order $order, int $limit = 600): string
    {
        $parts = $order->items->map(fn ($i) => (int) $i->quantity.' x '.trim(preg_replace('/\s+/u', ' ', (string) $i->name) ?? ''))->values()->all();
        $out = '';
        foreach ($parts as $n => $part) {
            $next = $out === '' ? $part : $out.', '.$part;
            $left = count($parts) - $n - 1;
            if (mb_strlen($next) > $limit - ($left > 0 ? 12 : 0)) {
                return ($out === '' ? mb_substr($part, 0, $limit - 12) : $out).' +'.(count($parts) - $n).' more';
            }
            $out = $next;
        }

        return $out;
    }

    /** @return array<string, string|null> */
    private function orderContext(Order $order): array
    {
        $type = $order->service_type instanceof ServiceType ? $order->service_type : ServiceType::tryFrom((string) $order->service_type);
        $items = (int) $order->items->sum('quantity');
        $total = '₹'.rtrim(rtrim(number_format((float) $order->total, 2, '.', ''), '0'), '.');

        return [
            'customer_name' => trim((string) ($order->customer?->name ?? '')) ?: null,
            'order_token' => (string) $order->token,
            'order_total' => $total,
            'bill_total' => $total,
            'order_item_list' => self::itemList($order),
            'order_items' => $items === 1 ? '1 item' : "{$items} items",
            'order_service' => $type === ServiceType::Delivery ? 'Home delivery' : $order->serviceLabel(),
            'order_pay_id' => (string) $order->uuid,
        ];
    }
}
