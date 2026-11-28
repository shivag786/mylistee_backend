<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BusinessStatus;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\TableBooking;
use App\Services\TableBookingService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Customers booking a table from home:
 *   GET  /businesses/{slug}/booking               floor plan, rules, add-ons
 *   GET  /businesses/{slug}/booking/availability  free tables per time slot
 *   POST /businesses/{slug}/bookings              book (signed in)
 *   POST /bookings/{uuid}/verify                  settle the advance
 *   GET  /bookings, /bookings/{uuid}               my bookings
 *   POST /bookings/{uuid}/cancel                  cancel
 */
class TableBookingController extends Controller
{
    public function __construct(private readonly TableBookingService $bookings) {}

    private function shop(string $slug): Business
    {
        return Business::where('slug', $slug)->where('status', BusinessStatus::Active)->firstOrFail();
    }

    public function show(string $slug): JsonResponse
    {
        $business = $this->shop($slug);
        $s = $business->bookingSettings();

        return ApiResponse::success([
            'business' => ['slug' => $business->slug, 'name' => $business->name, 'phone' => $business->phone],
            'settings' => $this->bookings->presentSettings($s),
            'areas' => $s->enabled ? $this->bookings->floor($business) : [],
        ], 'Booking details.');
    }

    public function availability(Request $request, string $slug): JsonResponse
    {
        $v = $request->validate(['date' => ['required', 'date_format:Y-m-d']]);

        return ApiResponse::success($this->bookings->availability($this->shop($slug), $v['date']), 'Availability.');
    }

    public function store(Request $request, string $slug): JsonResponse
    {
        $business = $this->shop($slug);
        $v = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'guests' => ['required', 'integer', 'min:1', 'max:200'],
            'tableIds' => ['required', 'array', 'min:1', 'max:6'],
            'tableIds.*' => ['string'],
            'occasion' => ['nullable', Rule::in(TableBooking::OCCASIONS)],
            'occasionNote' => ['nullable', 'string', 'max:120'],
            'addons' => ['nullable', 'array', 'max:10'],
            'addons.*.name' => ['required', 'string', 'max:60'],
            'addons.*.qty' => ['nullable', 'integer', 'min:1', 'max:10'],
            'request' => ['nullable', 'string', 'max:1000'],
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'regex:/^[0-9+\-\s]{10,20}$/'],
        ], ['phone.regex' => 'Enter a valid mobile number.']);

        $result = $this->bookings->create($business, $request->user(), $v, $request->header('X-Client') === 'app' ? 'app' : 'web');

        return ApiResponse::success([
            'booking' => $this->bookings->present($result['booking']),
            'checkout' => $result['checkout'],
        ], $result['checkout'] ? 'Pay the advance to hold your table.' : 'Table booked.', 201);
    }

    private function mine(Request $request, string $uuid): TableBooking
    {
        return TableBooking::where('uuid', $uuid)->where('customer_id', $request->user()->id)->firstOrFail();
    }

    public function verify(Request $request, string $uuid): JsonResponse
    {
        $v = $request->validate([
            'razorpayOrderId' => ['required', 'string'],
            'razorpayPaymentId' => ['required', 'string'],
            'razorpaySignature' => ['required', 'string'],
        ]);
        $booking = $this->bookings->verify($this->mine($request, $uuid), $v['razorpayOrderId'], $v['razorpayPaymentId'], $v['razorpaySignature']);

        return ApiResponse::success($this->bookings->present($booking), 'Advance paid.');
    }

    /** Pay the advance again after closing Checkout (while the hold lasts). */
    public function pay(Request $request, string $uuid): JsonResponse
    {
        $booking = $this->mine($request, $uuid);
        if ($booking->advance_status !== 'due' || $booking->status !== 'pending') {
            return ApiResponse::error('Nothing to pay for this booking.', status: 422);
        }

        return ApiResponse::success(['checkout' => $this->bookings->checkout($booking)], 'Checkout.');
    }

    public function index(Request $request): JsonResponse
    {
        $items = TableBooking::where('customer_id', $request->user()->id)
            ->with(['tables', 'area', 'business'])->orderByDesc('starts_at')->limit(50)->get()
            ->map(fn ($b) => $this->bookings->present($b))->values();

        return ApiResponse::success($items, 'My bookings.');
    }

    public function showMine(Request $request, string $uuid): JsonResponse
    {
        return ApiResponse::success($this->bookings->present($this->mine($request, $uuid)), 'Booking.');
    }

    public function cancel(Request $request, string $uuid): JsonResponse
    {
        $booking = $this->bookings->cancelByCustomer($this->mine($request, $uuid)->load('business'));

        return ApiResponse::success($this->bookings->present($booking), 'Booking cancelled.');
    }
}
