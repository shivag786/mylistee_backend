<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ServiceType;
use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Business;
use App\Models\Order;
use App\Services\DayReportService;
use App\Services\KhataService;
use App\Services\OrderPaymentService;
use App\Services\OrderService;
use App\Services\ShopPushService;
use App\Services\UpiPaymentService;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Owner order queue (Phase 7.5). The dashboard polls `index` for new orders
 * (optionally `?since=`) and rings; the owner confirms, marks paid, completes,
 * or cancels via `status`.
 */
class OrderController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly OrderService $orders) {}

    /**
     * GET /business/orders?status=&since=&from=&to= — `from`/`to` are days
     * (Y-m-d) in the shop's timezone, both ends included.
     */
    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            // Filters for the web Orders page ("cash today", "dine-in", a token…).
            'payment' => ['nullable', Rule::in(['cash', 'upi', 'card', 'credit', 'online', 'unpaid'])],
            'service' => ['nullable', Rule::in(ServiceType::values())],
            'source' => ['nullable', Rule::in(['counter', 'customer'])],
            'q' => ['nullable', 'string', 'max:40'],
            'sort' => ['nullable', Rule::in(['newest', 'oldest'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $zone = config('app.business_timezone', 'Asia/Kolkata');
        $from = $request->filled('from') ? Carbon::parse($request->string('from')->value(), $zone)->startOfDay()->utc() : null;
        $to = $request->filled('to') ? Carbon::parse($request->string('to')->value(), $zone)->endOfDay()->utc() : null;

        $query = $business->orders()
            // Never an order still waiting on its online payment -- not through
            // any filter. `?since=` and `?status=` skip the active() default
            // below, and an unpaid order must not reach the shop by either road:
            // it is not an order yet, and the customer may never pay for it.
            ->where('status', '!=', OrderStatus::AwaitingPayment->value)
            ->with(['items', 'customer:id,name,phone', 'diningTable:id,label', 'creator:id,name,role', 'creator.staffProfile:id,user_id,role', 'latestWhatsApp'])
            // `all` = every status (today's orders, say, with from/to).
            ->when($request->string('status')->trim()->value(), fn ($q, $s) => $s === 'all' ? $q : $q->where('status', $s))
            ->when(
                $request->string('since')->trim()->value(),
                fn ($q, $since) => $q->where('created_at', '>', $since),
            )
            ->when($from, fn ($q, $from) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q, $to) => $q->where('created_at', '<=', $to))
            ->when($request->string('payment')->value(), function ($q, string $pay) {
                if ($pay === 'unpaid') {
                    return $q->whereNull('payment_method')->whereNull('payment_split');
                }
                $method = $pay === 'cash' ? PaymentMethod::Cod->value : $pay;

                // Paid that way outright, or as one part of a split bill.
                return $q->where(fn ($w) => $w->where('payment_method', $method)
                    ->orWhere('payment_split', 'like', '%"'.$method.'"%'));
            })
            ->when($request->string('service')->value(), fn ($q, $s) => $q->where('service_type', $s))
            ->when($request->string('source')->value(), fn ($q, $s) => $s === 'counter'
                ? $q->where('source', 'counter')
                : $q->where(fn ($w) => $w->where('source', '!=', 'counter')->orWhereNull('source')))
            ->when($request->string('q')->trim()->value(), function ($q, string $term) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';

                return $q->where(fn ($w) => $w->where('token', 'like', $like)
                    ->orWhere('customer_label', 'like', $like)
                    ->orWhere('serial', ctype_digit($term) ? (int) $term : -1)
                    ->orWhereHas('diningTable', fn ($t) => $t->where('label', 'like', $like))
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)));
            });
        // First come, first served for the live queue; newest first otherwise.
        $request->string('sort')->value() === 'oldest' ? $query->oldest('id') : $query->latest('id');

        // Default view = active orders (needs attention) unless a status is given.
        if (! $request->filled('status') && ! $request->filled('since')) {
            $query->whereIn('status', array_map(fn ($s) => $s->value, OrderStatus::active()));
        }

        // Page by page for history, so a busy month never loads at once.
        if ($request->filled('page')) {
            // The totals over every page (not just this one), for the boxes above the list.
            $summary = $this->summary(clone $query);
            $page = $query->paginate((int) $request->integer('perPage', 30));

            return ApiResponse::success(OrderResource::collection($page->items()), 'Orders retrieved.', meta: [
                'currentPage' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'perPage' => $page->perPage(),
                'total' => $page->total(),
                'summary' => $summary,
            ]);
        }

        // A chosen date range can hold a busy month of orders.
        $limit = $from !== null || $to !== null ? 500 : 100;

        return ApiResponse::success(OrderResource::collection($query->limit($limit)->get()), 'Orders retrieved.');
    }

    /**
     * GET /business/walk-ins?page=&perPage= — people served at the counter
     * without a Listee account, one row per mobile (or name, for older orders
     * taken without a mobile), busiest first.
     */
    public function walkIns(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $data = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'perPage' => ['sometimes', 'integer', 'min:5', 'max:50'],
        ]);
        $full = (bool) $business->currentPlan()?->showsFullCustomerDetails();

        $paginator = $business->orders()
            ->toBase()
            ->where('source', 'counter')
            ->whereNull('customer_id')
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->where(fn ($q) => $q->whereNotNull('delivery_phone')->orWhereNotNull('customer_label'))
            ->selectRaw('COALESCE(delivery_phone, customer_label) as person')
            ->selectRaw('MAX(delivery_phone) as phone, MAX(customer_label) as name')
            ->selectRaw('COUNT(*) as orders, SUM(total) as spent, MAX(created_at) as last_order_at')
            ->groupByRaw('COALESCE(delivery_phone, customer_label)')
            ->orderByDesc('orders')
            ->orderByDesc('last_order_at')
            ->paginate($data['perPage'] ?? 10, page: $data['page'] ?? 1);

        return ApiResponse::success([
            'customers' => collect($paginator->items())->map(fn ($row) => [
                'name' => $row->name,
                'phone' => $full ? $row->phone : ShopPushService::maskPhone($row->phone),
                'orders' => (int) $row->orders,
                'spent' => round((float) $row->spent, 2),
                'lastOrderAt' => $row->last_order_at ? Carbon::parse($row->last_order_at)->toIso8601String() : null,
            ])->values()->all(),
            'page' => $paginator->currentPage(),
            'lastPage' => $paginator->lastPage(),
            'total' => $paginator->total(),
        ], 'Walk-in customers.');
    }

    /**
     * POST /business/orders/quote — what a counter cart costs for the customer
     * at the counter, with the shop's coupons they can use (found by mobile).
     */
    public function quote(Request $request): JsonResponse
    {
        $business = $this->business($request);

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.type' => ['required', Rule::in(['product', 'combo'])],
            'items.*.id' => ['required', 'string'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:50'],
            'items.*.variant' => ['nullable', 'string', 'max:16'],
            'items.*.addons' => ['nullable', 'array', 'max:20'],
            'items.*.addons.*' => ['string', 'max:16'],
            'items.*.note' => ['nullable', 'string', 'max:120'],
            'serviceType' => ['nullable', Rule::in(ServiceType::values())],
            'customerPhone' => ['nullable', 'string', 'max:20'],
            'couponCode' => ['nullable', 'string', 'max:40'],
        ]);

        return ApiResponse::success($this->orders->counterQuote(
            $business,
            $validated['items'],
            $validated['customerPhone'] ?? null,
            $validated['couponCode'] ?? null,
            isset($validated['serviceType']) ? ServiceType::from($validated['serviceType']) : null,
        ), 'Quote ready.');
    }

    /**
     * POST /business/orders — a walk-in order taken at the counter. Starts
     * accepted (and in the kitchen); `paid` records the payment straight away.
     */
    public function store(Request $request): JsonResponse
    {
        $business = $this->business($request);

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.type' => ['required', Rule::in(['product', 'combo'])],
            'items.*.id' => ['required', 'string'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:50'],
            'items.*.variant' => ['nullable', 'string', 'max:16'],
            'items.*.addons' => ['nullable', 'array', 'max:20'],
            'items.*.addons.*' => ['string', 'max:16'],
            'items.*.note' => ['nullable', 'string', 'max:120'],
            'serviceType' => ['nullable', Rule::in(ServiceType::values())],
            'table' => ['nullable', 'string'],
            'serviceAddress' => ['nullable', 'string', 'max:500'],
            'note' => ['nullable', 'string', 'max:300'],
            'customerName' => ['nullable', 'string', 'max:80'],
            'tableTag' => ['nullable', 'string', 'max:30'],
            // The same party also sits at these tables (uuids): one bill for all.
            'joinTables' => ['nullable', 'array', 'max:10'],
            'joinTables.*' => ['string', 'max:64'],
            'paid' => ['nullable', Rule::in(PaymentMethod::values())],
            // Paid in parts: [{method, amount}], one part may leave out the amount ("the rest").
            ...self::paymentRules(),
            'customerPhone' => ['nullable', 'string', 'regex:/^(\+?91)?[6-9]\d{9}$/'],
            'couponCode' => ['nullable', 'string', 'max:40'],
            // A discount at the counter: percent or a fixed amount, with why.
            'discount' => ['nullable', 'array'],
            'discount.type' => ['required_with:discount', Rule::in(['percent', 'amount'])],
            'discount.value' => ['required_with:discount', 'numeric', 'min:0', 'max:9999999'],
            'discount.reason' => ['nullable', 'string', 'max:120'],
        ], [
            'customerPhone.regex' => 'Enter a valid 10-digit mobile number.',
        ]);
        if ((isset($validated['paid']) || ! empty($validated['payments'])) && ! $request->user()->canAtShop('settle_bills')) {
            return ApiResponse::error('You are not allowed to collect payment. Please ask the owner.', status: 403);
        }

        $order = $this->orders->placeAtCounter(
            $business,
            $request->user(),
            $validated['items'],
            isset($validated['serviceType']) ? ServiceType::from($validated['serviceType']) : null,
            $validated['table'] ?? null,
            $validated['note'] ?? null,
            $validated['customerName'] ?? null,
            $validated['serviceAddress'] ?? null,
            isset($validated['paid']) ? PaymentMethod::from($validated['paid']) : null,
            $validated['customerPhone'] ?? null,
            $validated['couponCode'] ?? null,
            $validated['discount'] ?? null,
            $validated['payments'] ?? null,
        );
        if (filled($validated['tableTag'] ?? null) && $order->table_id !== null) {
            $order->forceFill(['table_tag' => trim((string) $validated['tableTag'])])->saveQuietly();
        }
        $joinNote = '';
        if (! empty($validated['joinTables']) && $order->table_id !== null && $order->status === OrderStatus::Confirmed) {
            try {
                $order = $this->orders->edit($order, ['joinTables' => $validated['joinTables']], $request->user());
            } catch (ValidationException $e) {
                // The bill is made; only the joining did not go through.
                $joinNote = ' '.collect($e->errors())->flatten()->first();
            }
        }

        return ApiResponse::success(
            new OrderResource($order->load(['items', 'customer:id,name,phone', 'diningTable:id,label', 'creator:id,name,role', 'creator.staffProfile:id,user_id,role', 'latestWhatsApp'])),
            "Order #{$order->token} created.".$joinNote,
            status: 201,
        );
    }

    /**
     * PATCH /business/orders/{uuid} -- change an order still in play:
     * `table` (uuid, or null to clear), `quantities` {orderItemId: qty, 0 removes},
     * `add` [cart items].
     */
    public function update(Request $request, string $uuid): JsonResponse
    {
        $order = $this->business($request)->orders()->where('uuid', $uuid)->first();
        if ($order === null) {
            return ApiResponse::error('Order not found.', status: 404);
        }

        $validated = $request->validate([
            'table' => ['sometimes', 'nullable', 'string', 'max:64'],
            'quantities' => ['sometimes', 'array', 'max:100'],
            'quantities.*' => ['integer', 'min:0', 'max:99'],
            // Why food was taken off after the kitchen had it (optional).
            'cancelReason' => ['sometimes', 'nullable', 'string', 'max:120'],
            // Ask on the bill whether to print a cancel KOT for it.
            'askCancelKot' => ['sometimes', 'boolean'],
            'add' => ['sometimes', 'array', 'max:50'],
            'add.*.type' => ['required', Rule::in(['product', 'combo'])],
            'add.*.id' => ['required', 'string'],
            'add.*.quantity' => ['nullable', 'integer', 'min:1', 'max:50'],
            'add.*.variant' => ['nullable', 'string', 'max:16'],
            'add.*.addons' => ['nullable', 'array', 'max:20'],
            'add.*.addons.*' => ['string', 'max:16'],
            'add.*.note' => ['nullable', 'string', 'max:120'],
            // Set (or, with value 0 / null, remove) a counter discount.
            'discount' => ['sometimes', 'nullable', 'array'],
            'discount.type' => ['required_with:discount.value', Rule::in(['percent', 'amount'])],
            'discount.value' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'discount.reason' => ['nullable', 'string', 'max:120'],
            // The customer at the counter: name and mobile (empty clears).
            'customerName' => ['sometimes', 'nullable', 'string', 'max:80'],
            'customerPhone' => ['sometimes', 'nullable', 'string', 'max:20'],
            // "Seat 2": the shop's label for this party at the table (empty clears).
            // One of the customer's own coupons on the bill (empty takes it off).
            'couponCode' => ['sometimes', 'nullable', 'string', 'max:40'],
            'tableTag' => ['sometimes', 'nullable', 'string', 'max:30'],
            // One party on more tables: every other table this bill holds (empty: none).
            'joinTables' => ['sometimes', 'nullable', 'array', 'max:10'],
            'joinTables.*' => ['string', 'max:64'],
        ]);
        $user = $request->user();
        $editsOrder = array_intersect_key($validated, array_flip(['table', 'quantities', 'add', 'customerName', 'customerPhone', 'couponCode', 'tableTag', 'joinTables'])) !== [];
        if ($editsOrder && ! $user->canAtShop('take_orders') && ! $user->canAtShop('cancel_orders')) {
            return ApiResponse::error('You are not allowed to change orders. Please ask the owner.', status: 403);
        }

        $order = $this->orders->edit($order, $validated, $user);

        return ApiResponse::success(
            new OrderResource($order->load(['items', 'customer:id,name,phone', 'diningTable:id,label', 'creator:id,name,role', 'creator.staffProfile:id,user_id,role', 'latestWhatsApp'])),
            "Order #{$order->token} updated.",
        );
    }

    /** PATCH /business/orders/{uuid}/kitchen — queued / preparing / ready. */
    /** PATCH /business/orders/{uuid}/timer -- a few more minutes (the customer hears it). */
    public function timer(Request $request, string $uuid): JsonResponse
    {
        $order = $this->business($request)->orders()->where('uuid', $uuid)->first();
        if ($order === null) {
            return ApiResponse::error('Order not found.', status: 404);
        }
        $validated = $request->validate([
            'addMinutes' => ['required', 'integer', 'min:1', 'max:60'],
        ]);

        $order = $this->orders->extendTimer($order, (int) $validated['addMinutes']);

        return ApiResponse::success(
            new OrderResource($order->load(['items', 'customer:id,name,phone', 'diningTable:id,label', 'creator:id,name,role', 'creator.staffProfile:id,user_id,role', 'latestWhatsApp'])),
            "Timer moved by {$validated['addMinutes']} min.",
        );
    }

    public function kitchen(Request $request, string $uuid): JsonResponse
    {
        $order = $this->business($request)->orders()->where('uuid', $uuid)->first();
        if ($order === null) {
            return ApiResponse::error('Order not found.', status: 404);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::enum(KitchenStatus::class)],
        ]);

        $order = $this->orders->setKitchenStatus($order, KitchenStatus::from($validated['status']), $request->user());

        return ApiResponse::success(
            new OrderResource($order->load(['items', 'customer:id,name,phone', 'diningTable:id,label', 'creator:id,name,role', 'creator.staffProfile:id,user_id,role', 'latestWhatsApp'])),
            $order->kitchen_status === KitchenStatus::Ready ? "Order #{$order->token} is ready." : 'Order updated.',
        );
    }

    /**
     * POST /business/orders/{uuid}/kitchen/seen — the kitchen read the
     * cancelled food (shown in red until then): it leaves the kitchen's list.
     */
    public function kitchenSeen(Request $request, string $uuid): JsonResponse
    {
        $order = $this->business($request)->orders()->where('uuid', $uuid)->first();
        if ($order === null) {
            return ApiResponse::error('Order not found.', status: 404);
        }
        $left = array_values(array_filter($order->kitchen_changes ?? [], fn (array $c): bool => (int) $c['quantity'] > 0));
        $order->forceFill(['kitchen_changes' => $left === [] ? null : $left])->saveQuietly();

        return ApiResponse::success(
            new OrderResource($order->load(['items', 'customer:id,name,phone', 'diningTable:id,label', 'creator:id,name,role', 'creator.staffProfile:id,user_id,role', 'latestWhatsApp'])),
            'Noted.',
        );
    }

    /**
     * POST /business/orders/{uuid}/cancel-kot — "print a cancel KOT?" answered:
     * `printed` yes or no, for the food cancelled up to `upTo`.
     */
    public function cancelKot(Request $request, string $uuid): JsonResponse
    {
        $validated = $request->validate([
            'printed' => ['required', 'boolean'],
            'upTo' => ['required', 'date'],
        ]);
        $order = $this->business($request)->orders()->where('uuid', $uuid)->first();
        if ($order === null) {
            return ApiResponse::error('Order not found.', status: 404);
        }
        $order = $this->orders->answerCancelKot($order, (bool) $validated['printed'], Carbon::parse($validated['upTo']));

        return ApiResponse::success(
            new OrderResource($order->load(['items', 'customer:id,name,phone', 'diningTable:id,label', 'creator:id,name,role', 'creator.staffProfile:id,user_id,role', 'latestWhatsApp'])),
            'Saved.',
        );
    }

    /**
     * POST /business/orders/complete — the money for many orders is in: mark
     * them paid and done together. Each order says how it was paid. One that
     * can not be closed (not accepted, already closed) is left as it is and
     * comes back under `skipped` with the reason.
     */
    public function completeMany(Request $request): JsonResponse
    {
        $business = $this->business($request);
        if (! $request->user()->canAtShop('settle_bills')) {
            return ApiResponse::error('You don\'t have access to this. Please ask the owner.', ['permission' => ['settle_bills']], 403);
        }
        $validated = $request->validate([
            'orders' => ['required', 'array', 'list', 'min:1', 'max:'.(int) config('orders.complete_many.max')],
            'orders.*.id' => ['required', 'uuid', 'distinct'],
            // Khata needs a mobile number for each bill, so it is not for many at once.
            'orders.*.payment_method' => ['required', Rule::in([PaymentMethod::Cod->value, PaymentMethod::Upi->value, PaymentMethod::Card->value])],
        ]);

        $result = $this->orders->completeMany($business, $validated['orders'], $request->user());
        $n = count($result['done']);

        return ApiResponse::success($result, $n === 1 ? '1 order completed.' : "{$n} orders completed.");
    }

    /**
     * GET /business/orders/upi-checks — payments to the shop's own UPI it still
     * has to find in its bank: today's, and older ones to clear.
     */
    public function upiChecks(Request $request, UpiPaymentService $upi): JsonResponse
    {
        return ApiResponse::success($this->upiPayload($this->business($request), $upi), 'UPI payments to check.');
    }

    /** POST /business/orders/upi-checks { orders: [uuid], received } — the shop's word on them. */
    public function answerUpi(Request $request, UpiPaymentService $upi): JsonResponse
    {
        $business = $this->business($request);
        $data = $request->validate([
            'orders' => ['required', 'array', 'list', 'min:1', 'max:'.(int) config('orders.upi.list')],
            'orders.*' => ['required', 'uuid', 'distinct'],
            'received' => ['required', 'boolean'],
        ]);
        $orders = $business->orders()->whereIn('uuid', $data['orders'])->get();
        if ($orders->count() !== count($data['orders'])) {
            return ApiResponse::error('Order not found.', status: 404);
        }
        foreach ($orders as $order) {
            $upi->answer($order, (bool) $data['received'], $request->user());
        }

        return ApiResponse::success($this->upiPayload($business, $upi), $data['received'] ? 'Marked received.' : 'Marked not received.');
    }

    /** @return array<string, mixed> */
    private function upiPayload(Business $business, UpiPaymentService $upi): array
    {
        $checks = $upi->checks($business);

        return [
            ...$checks,
            'waiting' => OrderResource::collection($checks['waiting']),
            'old' => OrderResource::collection($checks['old']),
            // A busy day of checking by hand, and Listee Pay (nothing to check) is not on.
            'suggestListeePay' => $checks['today'] >= (int) config('orders.upi.nudge_from')
                && ! app(OrderPaymentService::class)->optionsFor($business)['onlineAvailable'],
        ];
    }

    /** PATCH /business/orders/{uuid}/status */
    public function status(Request $request, string $uuid): JsonResponse
    {
        $order = $this->business($request)->orders()
            ->where('status', '!=', OrderStatus::AwaitingPayment->value)
            ->with(['items', 'diningTable:id,label', 'business'])->where('uuid', $uuid)->first();
        if ($order === null) {
            return ApiResponse::error('Order not found.', status: 404);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(['confirmed', 'paid', 'completed', 'cancelled'])],
            // Only meaningful when marking paid: how the customer paid at the counter.
            'payment_method' => ['nullable', Rule::in(PaymentMethod::values())],
            // Why it was cancelled — the owner sees it in the alert.
            'reason' => ['nullable', 'string', 'max:160'],
            // Paid in parts (cash + UPI, part on khata...).
            ...self::paymentRules(),
            // Who owes it, when a part goes on khata and the order has no mobile yet.
            'customerPhone' => ['nullable', 'string', 'regex:/^(\+?91)?[6-9]\d{9}$/'],
            'customerName' => ['nullable', 'string', 'max:80'],
            // Accepting: how many minutes the food takes (the timer).
            'prepMinutes' => ['nullable', 'integer', 'min:1', 'max:180'],
        ], [
            'customerPhone.regex' => 'Enter a valid 10-digit mobile number.',
        ]);

        // Staff: accepting needs "take orders", payment "collect payment",
        // cancelling "cancel orders".
        $needs = match ($validated['status']) {
            'confirmed' => 'take_orders',
            'paid', 'completed' => 'settle_bills',
            default => 'cancel_orders',
        };
        if (! $request->user()->canAtShop($needs)) {
            return ApiResponse::error('You don\'t have access to this. Please ask the owner.', ['permission' => [$needs]], 403);
        }

        $paymentMethod = isset($validated['payment_method'])
            ? PaymentMethod::from($validated['payment_method'])
            : null;

        // A bill going on khata needs to know whose khata.
        if ($validated['status'] === 'paid' && ! empty($validated['customerPhone'])) {
            $phone = KhataService::phone($validated['customerPhone']);
            $fill = [];
            if ($order->delivery_phone === null && $phone !== null) {
                $fill['delivery_phone'] = $phone;
            }
            if ($order->customer_label === null && ! empty($validated['customerName'])) {
                $fill['customer_label'] = trim($validated['customerName']);
            }
            if ($fill !== []) {
                $order->update($fill);
            }
        }

        $order = $this->orders->transition(
            $order,
            OrderStatus::from($validated['status']),
            $request->user(),
            $paymentMethod,
            $validated['reason'] ?? null,
            $validated['payments'] ?? null,
            isset($validated['prepMinutes']) ? (int) $validated['prepMinutes'] : null,
        );

        return ApiResponse::success(
            new OrderResource($order->load(['items', 'customer:id,name,phone', 'diningTable:id,label', 'creator:id,name,role', 'creator.staffProfile:id,user_id,role', 'latestWhatsApp'])),
            'Order updated.',
        );
    }

    /**
     * POST /business/orders/{uuid}/merge {into} — this bill's items join
     * another open bill (tables joined); this one closes as merged.
     */
    public function merge(Request $request, string $uuid): JsonResponse
    {
        $business = $this->business($request);
        $data = $request->validate(['into' => ['required', 'string', 'max:64']]);
        $from = $business->orders()->where('uuid', $uuid)->first();
        $into = $business->orders()->where('uuid', $data['into'])->first();
        if ($from === null || $into === null) {
            return ApiResponse::error('Order not found.', status: 404);
        }

        $order = $this->orders->merge($from, $into, $request->user());

        return ApiResponse::success(
            new OrderResource($order->load(['items', 'customer:id,name,phone', 'diningTable:id,label', 'creator:id,name,role', 'creator.staffProfile:id,user_id,role', 'latestWhatsApp'])),
            "Merged into order #{$order->token}.",
        );
    }

    /**
     * POST /business/orders/{uuid}/split {items: {orderItemId: qty}} — those
     * items move to a new bill at the same table, to be paid apart.
     */
    public function split(Request $request, string $uuid): JsonResponse
    {
        $order = $this->business($request)->orders()->where('uuid', $uuid)->first();
        if ($order === null) {
            return ApiResponse::error('Order not found.', status: 404);
        }
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*' => ['integer', 'min:0', 'max:99'],
        ]);

        [$left, $new] = $this->orders->split($order, $data['items'], $request->user());
        $with = ['items', 'customer:id,name,phone', 'diningTable:id,label', 'creator:id,name,role', 'creator.staffProfile:id,user_id,role', 'latestWhatsApp'];

        return ApiResponse::success([
            'order' => new OrderResource($left->load($with)),
            'newOrder' => new OrderResource($new->load($with)),
        ], "New bill #{$new->token} made.");
    }

    /** @return array<string, mixed> */
    private static function paymentRules(): array
    {
        return [
            'payments' => ['nullable', 'array', 'max:6'],
            'payments.*.method' => ['required', Rule::in(PaymentMethod::values())],
            'payments.*.amount' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
        ];
    }

    /**
     * Orders, sales and where the money came from, over the whole filtered list.
     * Cancelled bills count nowhere; a bill not paid yet counts as due.
     *
     * @param  Builder<Order>|HasMany<Order, Business>  $query
     * @return array{orders: int, sales: float, due: float, payments: list<array{method: string, label: string, orders: int, amount: float}>}
     */
    private function summary($query): array
    {
        $orders = $query->setEagerLoads([])->reorder()->get()
            ->filter(fn (Order $o) => $o->status !== OrderStatus::Cancelled);
        $paid = $orders->filter(fn (Order $o) => $o->payment_method !== null || ! empty($o->payment_split));

        return [
            'orders' => $orders->count(),
            'sales' => round((float) $orders->sum('total'), 2),
            'due' => round((float) $orders->diff($paid)->sum('total'), 2),
            'payments' => app(DayReportService::class)->payments($paid)['rows'],
        ];
    }
}
