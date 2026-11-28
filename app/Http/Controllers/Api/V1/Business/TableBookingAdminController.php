<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Models\BusinessArea;
use App\Models\BusinessBookingSetting;
use App\Models\TableBooking;
use App\Services\TableBookingService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The shop's side of table booking (web panel and vendor app):
 *   GET/PUT  /business/booking/settings   every rule is the shop's choice
 *   GET/PUT  /business/booking/floor      areas + tables on the floor plan
 *   GET      /business/bookings?date=     a day's bookings
 *   POST     /business/bookings           phone / walk-in booking
 *   PATCH    /business/bookings/{uuid}    confirm, decline, seated, no-show…
 */
class TableBookingAdminController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly TableBookingService $bookings) {}

    public function settings(Request $request): JsonResponse
    {
        $business = $this->business($request);

        return ApiResponse::success($this->bookings->presentSettings($business->bookingSettings()), 'Booking settings.');
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $v = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'autoConfirm' => ['sometimes', 'boolean'],
            'slotMinutes' => ['sometimes', 'integer', Rule::in([15, 30, 45, 60, 90, 120])],
            'durationMinutes' => ['sometimes', 'integer', 'min:30', 'max:480'],
            'minNoticeMinutes' => ['sometimes', 'integer', 'min:0', 'max:2880'],
            'maxDaysAhead' => ['sometimes', 'integer', 'min:1', 'max:180'],
            'maxGuests' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'advanceMode' => ['sometimes', Rule::in(BusinessBookingSetting::ADVANCE_MODES)],
            'advanceAmount' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'cancelHours' => ['sometimes', 'integer', 'min:0', 'max:168'],
            'holdMinutes' => ['sometimes', 'integer', 'min:5', 'max:120'],
            'openTime' => ['sometimes', 'nullable', 'date_format:H:i'],
            'closeTime' => ['sometimes', 'nullable', 'date_format:H:i'],
            'addons' => ['sometimes', 'nullable', 'array', 'max:12'],
            'addons.*.name' => ['required', 'string', 'max:60'],
            'addons.*.price' => ['required', 'numeric', 'min:0', 'max:100000'],
            'addons.*.emoji' => ['nullable', 'string', 'max:8'],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
        ]);

        $map = [
            'enabled' => 'enabled', 'autoConfirm' => 'auto_confirm', 'slotMinutes' => 'slot_minutes',
            'durationMinutes' => 'duration_minutes', 'minNoticeMinutes' => 'min_notice_minutes',
            'maxDaysAhead' => 'max_days_ahead', 'maxGuests' => 'max_guests', 'advanceMode' => 'advance_mode',
            'advanceAmount' => 'advance_amount', 'cancelHours' => 'cancel_hours', 'holdMinutes' => 'hold_minutes',
            'openTime' => 'open_time', 'closeTime' => 'close_time', 'addons' => 'addons', 'note' => 'note',
        ];
        $business = $this->business($request);
        $s = $business->bookingSettings();
        foreach ($map as $in => $col) {
            if (array_key_exists($in, $v)) {
                $s->{$col} = $v[$in];
            }
        }
        $s->business_id = $business->id;
        $s->save();

        return ApiResponse::success($this->bookings->presentSettings($s->fresh()), 'Booking settings saved.');
    }

    public function floor(Request $request): JsonResponse
    {
        return ApiResponse::success($this->bookings->floor($this->business($request), true), 'Floor plan.');
    }

    public function saveFloor(Request $request): JsonResponse
    {
        $v = $request->validate([
            'areas' => ['present', 'array', 'max:12'],
            'areas.*.id' => ['nullable', 'string'],
            'areas.*.name' => ['required', 'string', 'max:60'],
            'areas.*.kind' => ['required', Rule::in(BusinessArea::KINDS)],
            'areas.*.width' => ['required', 'integer', 'min:4', 'max:40'],
            'areas.*.height' => ['required', 'integer', 'min:4', 'max:40'],
            'areas.*.active' => ['sometimes', 'boolean'],
            'areas.*.tables' => ['present', 'array', 'max:80'],
            'areas.*.tables.*.id' => ['nullable', 'string'],
            'areas.*.tables.*.label' => ['required', 'string', 'max:40'],
            'areas.*.tables.*.seats' => ['required', 'integer', 'min:1', 'max:50'],
            'areas.*.tables.*.shape' => ['required', Rule::in(['round', 'square', 'rect', 'booth', 'couple'])],
            'areas.*.tables.*.x' => ['required', 'numeric'],
            'areas.*.tables.*.y' => ['required', 'numeric'],
            'areas.*.tables.*.rotation' => ['sometimes', 'integer'],
            'areas.*.tables.*.tags' => ['sometimes', 'array', 'max:6'],
            'areas.*.tables.*.bookable' => ['sometimes', 'boolean'],
        ]);
        $business = $this->business($request);
        $this->bookings->saveFloor($business, $v['areas']);

        return ApiResponse::success($this->bookings->floor($business, true), 'Floor plan saved.');
    }

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'status' => ['nullable', 'string']]);
        $business = $this->business($request);
        $this->bookings->expireUnpaid($business);
        $tz = (string) config('app.business_timezone', 'Asia/Kolkata');
        $day = Carbon::parse($v['date'] ?? now($tz)->toDateString(), $tz);

        $items = TableBooking::where('business_id', $business->id)
            ->whereBetween('starts_at', [$day->copy()->startOfDay()->utc(), $day->copy()->endOfDay()->utc()])
            ->when(! empty($v['status']), fn ($q) => $q->where('status', $v['status']))
            ->with(['tables', 'area', 'business'])->orderBy('starts_at')->get()
            ->map(fn ($b) => $this->bookings->present($b, true))->values();

        $upcoming = TableBooking::where('business_id', $business->id)->where('status', 'pending')
            ->where('starts_at', '>=', now())->count();

        return ApiResponse::success(['date' => $day->toDateString(), 'items' => $items, 'pendingCount' => $upcoming], 'Bookings.');
    }

    public function store(Request $request): JsonResponse
    {
        $v = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'guests' => ['required', 'integer', 'min:1', 'max:500'],
            'tableIds' => ['required', 'array', 'min:1', 'max:10'],
            'tableIds.*' => ['string'],
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:20'],
            'occasion' => ['nullable', Rule::in(TableBooking::OCCASIONS)],
            'occasionNote' => ['nullable', 'string', 'max:120'],
            'request' => ['nullable', 'string', 'max:1000'],
            'source' => ['nullable', Rule::in(['phone', 'walkin'])],
        ]);
        $result = $this->bookings->create($this->business($request), null, $v, $v['source'] ?? 'phone', $request->user());

        return ApiResponse::success($this->bookings->present($result['booking'], true), 'Booking added.', 201);
    }

    public function update(Request $request, string $uuid): JsonResponse
    {
        $v = $request->validate([
            'status' => ['required', Rule::in(['confirmed', 'declined', 'cancelled', 'seated', 'completed', 'no_show'])],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);
        $booking = TableBooking::where('business_id', $this->business($request)->id)->where('uuid', $uuid)->firstOrFail();

        return ApiResponse::success(
            $this->bookings->present($this->bookings->transition($booking, $v['status'], $v['reason'] ?? null), true),
            'Booking updated.',
        );
    }
}
