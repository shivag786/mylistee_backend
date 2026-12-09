<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\CakeOrder;
use App\Models\Order;
use App\Models\TableBooking;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The little numbers on the customer's Orders | Cakes | Table bookings tabs:
 * what is still going on in each, and whether there is anything at all.
 */
class MyOrderCountsController extends Controller
{
    /** GET /my/order-counts */
    public function __invoke(Request $request): JsonResponse
    {
        $id = $request->user()->id;

        return ApiResponse::success([
            'orders' => Order::where('customer_id', $id)->whereIn('status', OrderStatus::active())->count(),
            'cakes' => CakeOrder::where('customer_id', $id)->whereIn('status', ['requested', 'accepted', 'confirmed', 'making', 'ready'])->count(),
            'bookings' => TableBooking::where('customer_id', $id)->whereIn('status', ['pending', 'confirmed'])
                ->where('starts_at', '>=', now()->subHours(3))->count(),
            'hasCakes' => CakeOrder::where('customer_id', $id)->exists(),
            'hasBookings' => TableBooking::where('customer_id', $id)->exists(),
        ], 'Order counts.');
    }
}
