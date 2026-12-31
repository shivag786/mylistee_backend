<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BusinessStatus;
use App\Enums\ServiceType;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Business;
use App\Models\Order;
use App\Models\Review;
use App\Models\User;
use App\Services\OrderPaymentService;
use App\Services\OrderService;
use App\Services\PlanAccessService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Customer orders (Phase 7.5). A signed-in customer confirms a one-shop cart
 * into an order and can review their order history.
 */
class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orders) {}

    /** Resolved per call: the access picture belongs to one request. */
    private function access(): PlanAccessService
    {
        return app(PlanAccessService::class);
    }

    /** GET /orders — the customer's orders, newest first. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $orders = $user->orders()
            ->with(['items', 'business:id,name,slug', 'diningTable:id,label'])
            ->latest('id')
            ->limit(50)
            ->get();

        $this->flagReviewed($orders, $user);

        return ApiResponse::success(OrderResource::collection($orders), 'Your orders.');
    }

    /** GET /orders/{uuid} */
    public function show(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        // The shop's GSTIN, legal name and address come along for the tax invoice.
        $order = $user->orders()->with(['items', 'business:id,name,slug,address,city,phone,gst', 'business.posSetting', 'diningTable:id,label'])->where('uuid', $uuid)->first();
        if ($order === null) {
            return ApiResponse::error('Order not found.', status: 404);
        }

        $this->flagReviewed(collect([$order]), $user);

        return ApiResponse::success(new OrderResource($order), 'Order retrieved.');
    }

    /**
     * Tag each order with `already_reviewed` (has the customer reviewed that
     * shop) in one query, so the review nudge never bothers a repeat reviewer.
     *
     * @param  Collection<int, Order>  $orders
     */
    private function flagReviewed(Collection $orders, User $user): void
    {
        if ($orders->isEmpty()) {
            return;
        }

        $reviewedBusinessIds = Review::where('customer_id', $user->id)
            ->whereIn('business_id', $orders->pluck('business_id')->unique())
            ->pluck('business_id')
            ->all();

        $orders->each(fn ($order) => $order->setAttribute(
            'already_reviewed',
            in_array($order->business_id, $reviewedBusinessIds, true),
        ));
    }

    /** POST /orders */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'business' => ['required', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.type' => ['required', Rule::in(['product', 'combo'])],
            'items.*.id' => ['required', 'string'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:50'],
            // The size and add-ons picked for a product that has them.
            'items.*.variant' => ['nullable', 'string', 'max:16'],
            'items.*.addons' => ['nullable', 'array', 'max:20'],
            'items.*.addons.*' => ['string', 'max:16'],
            'coinsToUse' => ['nullable', 'integer', 'min:0'],
            'note' => ['nullable', 'string', 'max:300'],
            'serviceType' => ['nullable', Rule::in(ServiceType::values())],
            'table' => ['nullable', 'string'],
            // The table came from its scanned QR, not picked in the cart.
            'tableScanned' => ['nullable', 'boolean'],
            'serviceAddress' => ['nullable', 'string', 'max:500'],
            // Home delivery: who to call, and the map pin when the customer set one.
            'deliveryPhone' => ['nullable', 'string', 'max:20'],
            'deliveryLat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:deliveryLng'],
            'deliveryLng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:deliveryLat'],
            // Optional: a client that predates online payment sends none, which
            // means cash. See OrderService::place().
            'paymentChoice' => ['nullable', Rule::in([OrderPaymentService::CHOICE_ONLINE, OrderPaymentService::CHOICE_COD, OrderPaymentService::CHOICE_UPI])],
            'couponCode' => ['nullable', 'string', 'max:24'],
            // A later pickup time (ISO 8601); none means as soon as possible.
            'pickupAt' => ['nullable', 'date'],
        ]);

        $business = Business::where('slug', $validated['business'])
            ->where('status', BusinessStatus::Active->value)
            ->first();
        if ($business === null) {
            return ApiResponse::error('Business not found.', status: 404);
        }

        // The shop's plan decides whether it takes orders, and delivery ones.
        if (! $this->access()->orderingOpen($business)) {
            return ApiResponse::error("{$business->name} is not taking orders right now.", ['business' => ["{$business->name} is not taking orders right now."]], 422);
        }
        if (($validated['serviceType'] ?? null) === ServiceType::Delivery->value && ! $this->access()->allows($business, 'delivery')) {
            return ApiResponse::error('This shop does not deliver right now.', ['serviceType' => ['This shop does not deliver right now.']], 422);
        }

        $order = $this->orders->place(
            $business,
            $request->user(),
            $validated['items'],
            (int) ($validated['coinsToUse'] ?? 0),
            $validated['note'] ?? null,
            isset($validated['serviceType']) ? ServiceType::from($validated['serviceType']) : null,
            $validated['table'] ?? null,
            $validated['serviceAddress'] ?? null,
            $validated['paymentChoice'] ?? null,
            $validated['couponCode'] ?? null,
            [
                'phone' => $validated['deliveryPhone'] ?? null,
                'lat' => $validated['deliveryLat'] ?? null,
                'lng' => $validated['deliveryLng'] ?? null,
            ],
            $validated['pickupAt'] ?? null,
            (bool) ($validated['tableScanned'] ?? false),
        );

        return ApiResponse::success(
            new OrderResource($order->load(['items', 'business:id,name,slug', 'diningTable:id,label'])),
            'Order placed.',
            status: 201,
        );
    }

    /**
     * POST /orders/{uuid}/items -- the customer adds more to their order while
     * it is still new or being made. The extra is paid at the counter.
     */
    public function addItems(Request $request, string $uuid): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.type' => ['required', Rule::in(['product', 'combo'])],
            'items.*.id' => ['required', 'string'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:50'],
            'items.*.variant' => ['nullable', 'string', 'max:16'],
            'items.*.addons' => ['nullable', 'array', 'max:20'],
            'items.*.addons.*' => ['string', 'max:16'],
        ]);

        $order = $request->user()->orders()->where('uuid', $uuid)->first();
        if ($order === null) {
            return ApiResponse::error('Order not found.', status: 404);
        }

        $order = $this->orders->addFromCustomer($order, $request->user(), $validated['items']);

        return ApiResponse::success(
            new OrderResource($order->load(['items', 'business:id,name,slug', 'diningTable:id,label'])),
            'Added to your order.',
        );
    }

    /** POST /orders/quote — the cart's bill, priced exactly as the order will be. */
    public function quote(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'business' => ['required', 'string'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.type' => ['required', Rule::in(['product', 'combo'])],
            'items.*.id' => ['required', 'string'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:50'],
            'items.*.variant' => ['nullable', 'string', 'max:16'],
            'items.*.addons' => ['nullable', 'array', 'max:20'],
            'items.*.addons.*' => ['string', 'max:16'],
            'couponCode' => ['nullable', 'string', 'max:24'],
            'serviceType' => ['nullable', Rule::in(ServiceType::values())],
            'coinsToUse' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'table' => ['nullable', 'string'],
            'tableScanned' => ['nullable', 'boolean'],
        ]);

        $business = Business::where('slug', $validated['business'])
            ->where('status', BusinessStatus::Active->value)
            ->first();
        if ($business === null) {
            return ApiResponse::error('Business not found.', status: 404);
        }

        $quote = $this->orders->quote(
            $business,
            $request->user('sanctum'),
            $validated['items'],
            $validated['couponCode'] ?? null,
            isset($validated['serviceType']) ? ServiceType::from($validated['serviceType']) : null,
            (int) ($validated['coinsToUse'] ?? 0),
        );
        // A plan without ordering shows the menu as a catalogue.
        $quote['acceptingOrders'] = $business->acceptsOrders(filled($validated['table'] ?? null), (bool) ($validated['tableScanned'] ?? false))
            && $this->access()->orderingOpen($business);

        // Ordering again soon: the items can go on the customer's open bill. A
        // coupon or coins belong to a bill of their own.
        $quote['joins'] = blank($validated['couponCode'] ?? null) && ($validated['coinsToUse'] ?? 0) === 0
            ? $this->orders->joinPreview($business, $request->user('sanctum'), $validated['items'], isset($validated['serviceType']) ? ServiceType::from($validated['serviceType']) : null, $validated['table'] ?? null)
            : null;

        return ApiResponse::success($quote, 'Quote.');
    }
}
