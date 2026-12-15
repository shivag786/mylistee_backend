<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BusinessStatus;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\UpsellService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Suggestions customers see: in the cart (guests too) and on an order still
 * being made ("while you wait").
 */
class UpsellController extends Controller
{
    public function __construct(private readonly UpsellService $upsell) {}

    /** POST /orders/suggest */
    public function cart(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'business' => ['required', 'string'],
            'items' => ['present', 'array', 'max:40'],
            'items.*.type' => ['required', Rule::in(['product', 'combo'])],
            'items.*.id' => ['required', 'string'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:50'],
            'items.*.variant' => ['nullable', 'string', 'max:16'],
            'items.*.addons' => ['nullable', 'array', 'max:20'],
            'items.*.addons.*' => ['string', 'max:16'],
        ]);
        $business = Business::where('slug', $validated['business'])->where('status', BusinessStatus::Active->value)->first();
        if ($business === null) {
            return ApiResponse::error('Business not found.', status: 404);
        }

        return ApiResponse::success(['suggestions' => $this->upsell->forCart($business, $validated['items'])], 'Suggestions.');
    }

    /** GET /orders/{uuid}/suggestions */
    public function waiting(Request $request, string $uuid): JsonResponse
    {
        $order = $request->user()->orders()->with('business.serviceSetting')->where('uuid', $uuid)->first();
        if ($order === null) {
            return ApiResponse::error('Order not found.', status: 404);
        }

        return ApiResponse::success(['suggestions' => $this->upsell->forWaiting($order)], 'Suggestions.');
    }
}
