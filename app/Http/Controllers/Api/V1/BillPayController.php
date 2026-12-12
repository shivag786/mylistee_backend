<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Order;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

/**
 * The page behind the "Pay now" button in the payment message
 * (listee.org/pay/{order}): the shop, the bill and the shop's UPI. Anyone with
 * the link sees it, like a printed bill; the order id is a long random uuid and
 * nothing about the customer is shown.
 */
class BillPayController extends Controller
{
    /** GET /pay/{uuid} */
    public function show(string $uuid): JsonResponse
    {
        // The shop's own test message: a ₹1 sample bill with the shop's real UPI.
        if (str_starts_with($uuid, 'demo-')) {
            return $this->demo(substr($uuid, 5));
        }

        $order = Order::query()
            ->where('uuid', $uuid)
            ->with(['business:id,uuid,name,slug,logo_path', 'business.posSetting', 'items'])
            ->first();
        if ($order === null || $order->business === null) {
            return ApiResponse::error('Bill not found.', status: 404);
        }

        $settings = $order->business->posSettings();
        $open = in_array($order->status, [OrderStatus::Placed, OrderStatus::Confirmed], true);

        return ApiResponse::success([
            'shop' => [
                'name' => $order->business->name,
                'slug' => $order->business->slug,
                'logo' => $order->business->logo_path ? Storage::disk('public')->url($order->business->logo_path) : null,
            ],
            'token' => (string) $order->token,
            'placedAt' => $order->placed_at?->toIso8601String(),
            'total' => (float) $order->total,
            'amountDue' => $open ? $order->amountDue() : 0.0,
            // paid | cancelled | due
            'state' => $order->status === OrderStatus::Cancelled ? 'cancelled' : ($open && $order->amountDue() > 0 ? 'due' : 'paid'),
            'items' => $order->items->map(fn ($i) => [
                'name' => $i->name,
                'quantity' => (int) $i->quantity,
                'total' => round((float) $i->unit_price * (int) $i->quantity, 2),
            ])->values(),
            'upi' => filled($settings->upi_id) ? ['id' => $settings->upi_id, 'name' => $settings->upi_name ?: $order->business->name] : null,
        ], 'Bill.');
    }

    private function demo(string $businessUuid): JsonResponse
    {
        $business = Business::query()->where('uuid', $businessUuid)->with('posSetting')->first(['id', 'uuid', 'name', 'slug', 'logo_path']);
        if ($business === null) {
            return ApiResponse::error('Bill not found.', status: 404);
        }
        $settings = $business->posSettings();
        $upi = filled($settings->upi_id);

        return ApiResponse::success([
            'shop' => [
                'name' => $business->name,
                'slug' => $business->slug,
                'logo' => $business->logo_path ? Storage::disk('public')->url($business->logo_path) : null,
            ],
            'token' => 'TEST',
            'placedAt' => now()->toIso8601String(),
            'total' => 1.0,
            'amountDue' => $upi ? 1.0 : 0.0,
            'state' => $upi ? 'due' : 'paid',
            'demo' => true,
            'items' => [['name' => 'Test item', 'quantity' => 1, 'total' => 1.0]],
            'upi' => $upi ? ['id' => $settings->upi_id, 'name' => $settings->upi_name ?: $business->name] : null,
        ], 'Test bill.');
    }
}
