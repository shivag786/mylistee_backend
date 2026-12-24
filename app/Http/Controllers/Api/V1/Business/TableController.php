<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Enums\OrderStatus;
use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Http\Resources\BusinessTableResource;
use App\Models\Business;
use App\Models\BusinessArea;
use App\Models\BusinessTable;
use App\Models\Order;
use App\Models\TableBooking;
use App\Services\TableService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Dining tables for the owner's business. Each table carries a derived QR the
 * customer scans to open the menu pre-bound to that table. Tables are optional.
 */
class TableController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly TableService $tables) {}

    /** GET /business/tables */
    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $tables = $business->tables()->with(['business:id,slug', 'area:id,uuid,active'])->get();

        return ApiResponse::success(BusinessTableResource::collection($tables), 'Tables retrieved.');
    }

    /**
     * GET /business/tables/live — every table with what is going on at it
     * right now: free, an open bill (busy), seated or booked guests.
     */
    public function live(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $tables = $business->tables()->with('business:id,slug')->get();
        $areas = $business->areas()->get(['id', 'uuid', 'name', 'kind', 'active']);
        $areaUuid = $areas->where('active', true)->pluck('uuid', 'id');

        $openOrders = $business->orders()
            ->whereIn('table_id', $tables->pluck('id'))
            ->whereIn('status', [OrderStatus::Placed->value, OrderStatus::Confirmed->value])
            ->where('placed_at', '>=', now()->subHours(12))
            ->orderBy('placed_at')
            ->with(['customer:id,name', 'creator:id,name,role', 'creator.staffProfile:id,user_id,role'])
            ->get(['id', 'uuid', 'token', 'status', 'source', 'created_by', 'table_id', 'table_bill', 'table_tag', 'joined_tables', 'customer_id', 'customer_label', 'delivery_phone', 'total', 'placed_at', 'kitchen_status', 'bill_printed_at']);
        $open = $openOrders->groupBy('table_id');
        $label = $tables->pluck('label', 'id');
        // Tables a party joined to its bill on another table (T4 → T3-A).
        $joinedTo = [];
        foreach ($openOrders as $o) {
            foreach (array_map('intval', $o->joined_tables ?? []) as $tid) {
                $joinedTo[$tid] ??= $o;
            }
        }
        $billName = fn ($o) => $label->get($o->table_id).($o->table_bill ? "-{$o->table_bill}" : '');
        $joinedLabels = fn ($o) => collect($o->joined_tables ?? [])->map(fn ($id) => $label->get((int) $id))->filter()->values()->all();

        $tz = (string) config('app.business_timezone', 'Asia/Kolkata');
        $settings = $business->bookingSettings();
        $hold = max(5, (int) ($settings->hold_minutes ?: 15));
        [$dayStart, $dayEnd] = $business->businessDayWindow($business->businessDateOf());
        $bookings = TableBooking::where('business_id', $business->id)
            ->whereIn('status', TableBooking::HOLDING)
            ->where('starts_at', '>=', now()->subHours(12))
            ->where('starts_at', '<', $dayEnd)
            ->with('tables:id')
            ->orderBy('starts_at')
            ->get()
            ->filter(fn (TableBooking $b) => $b->status === 'seated' || $b->starts_at->gte(now()->subMinutes($hold)));

        $rows = $tables->map(function (BusinessTable $t) use ($request, $open, $bookings, $areaUuid, $tz, $joinedTo, $billName, $joinedLabels, $tables) {
            $live = ['state' => 'free'];
            $orders = $open->get($t->id);
            $mine = $bookings->filter(fn (TableBooking $b) => $b->tables->contains('id', $t->id));
            $seated = $mine->firstWhere('status', 'seated');
            $next = $mine->first(fn (TableBooking $b) => $b->status !== 'seated');

            if ($t->status !== 'active') {
                $live = ['state' => 'off'];
            } elseif ($orders !== null && $orders->isNotEmpty()) {
                $live = [
                    'state' => 'busy',
                    'orders' => $orders->count(),
                    'orderId' => $orders->last()->uuid,
                    'token' => $orders->last()->token,
                    'amount' => round((float) $orders->sum('total'), 2),
                    'since' => $orders->first()->placed_at?->toIso8601String(),
                    // Each open bill on the table (T5-A, T5-B…) and the letter a new one gets.
                    'bills' => $orders->map(fn ($o) => [
                        'id' => $o->uuid,
                        'token' => $o->token,
                        'bill' => $o->table_bill,
                        'amount' => round((float) $o->total, 2),
                        'since' => $o->placed_at?->toIso8601String(),
                        'stage' => self::billStage($o),
                        // Who is on it, the shop's label ("Seat 2"), and whether the bill is out.
                        'name' => $o->customer_label ?: $o->customer?->name,
                        'phone' => $o->delivery_phone,
                        'tag' => $o->table_tag,
                        'printed' => $o->bill_printed_at !== null,
                        // Other tables this party also sits at ("T4").
                        'joined' => $joinedLabels($o),
                        // placed: a table-QR order still to accept. channel: counter · waiter · table_qr · app.
                        'status' => $o->status->value,
                        'channel' => $o->channel(),
                    ])->values(),
                    // kot: food still with the kitchen · printed: every bill handed
                    // over, waiting for the money · running: eating.
                    'stage' => $orders->contains(fn ($o) => self::billStage($o) === 'kot') ? 'kot'
                        : ($orders->every(fn ($o) => self::billStage($o) === 'printed') ? 'printed' : 'running'),
                    'nextBill' => self::nextLetter($orders->pluck('table_bill')->filter()->all()),
                    'bookingId' => $seated?->uuid,
                    'name' => $seated?->name,
                ];
            } elseif (isset($joinedTo[$t->id])) {
                // Same party as a bill on another table: tapping this one opens that bill.
                $o = $joinedTo[$t->id];
                $live = [
                    'state' => 'busy',
                    'amount' => round((float) $o->total, 2),
                    'joinedTo' => [
                        'id' => $o->uuid,
                        'token' => $o->token,
                        'bill' => $o->table_bill,
                        'name' => $billName($o),
                        'tableId' => $tables->firstWhere('id', $o->table_id)?->uuid,
                        'amount' => round((float) $o->total, 2),
                        'stage' => self::billStage($o),
                        'printed' => $o->bill_printed_at !== null,
                    ],
                    'stage' => self::billStage($o),
                ];
            } elseif ($seated !== null) {
                $live = [
                    'state' => 'busy',
                    'bookingId' => $seated->uuid,
                    'name' => $seated->name,
                    'guests' => $seated->guests,
                    'since' => $seated->starts_at->toIso8601String(),
                ];
            } elseif ($next !== null) {
                $live = [
                    'state' => 'booked',
                    'bookingId' => $next->uuid,
                    'bookingStatus' => $next->status,
                    'name' => $next->name,
                    'guests' => $next->guests,
                    'time' => $next->starts_at->copy()->tz($tz)->format('H:i'),
                    'startsAt' => $next->starts_at->toIso8601String(),
                ];
            }

            return [
                'areaId' => $areaUuid->get($t->area_id),
                'live' => $live,
            ] + (new BusinessTableResource($t))->toArray($request);
        })->values();

        $today = TableBooking::where('business_id', $business->id)
            ->where('starts_at', '>=', $dayStart)->where('starts_at', '<', $dayEnd);

        return ApiResponse::success([
            'areas' => $areas->where('active', true)->map(fn ($a) => ['id' => $a->uuid, 'name' => $a->name, 'kind' => $a->kind])->values(),
            'tables' => $rows,
            'bookings' => [
                'on' => (bool) $settings->enabled,
                'today' => (clone $today)->whereIn('status', [...TableBooking::HOLDING, 'completed'])->count(),
                'waiting' => TableBooking::where('business_id', $business->id)->where('status', 'pending')->where('starts_at', '>=', now())->count(),
            ],
        ], 'Tables right now.');
    }

    /** GET /business/tables/areas — the shop's places (Cafe, Rooftop…) and how many tables stand in each. */
    public function areas(Request $request): JsonResponse
    {
        return ApiResponse::success($this->areaRows($this->business($request)), 'Places retrieved.');
    }

    /** POST /business/tables/areas — add a place once; every table can then use it. */
    public function storeArea(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $request->merge(['name' => trim((string) $request->input('name'))]);
        $validated = $request->validate([
            // "Other" is what a table without a place is called.
            'name' => ['required', 'string', 'max:60', 'not_regex:/^other$/i'],
            'kind' => ['sometimes', Rule::in(BusinessArea::KINDS)],
        ], ['name.not_regex' => 'Tables without a place already show under “Other”.']);

        $area = $this->tables->addArea($business, $validated['name'], $validated['kind'] ?? 'indoor');
        if ($area === null) {
            return ApiResponse::error('A shop can have up to '.TableService::MAX_AREAS.' places.', status: 422);
        }

        return ApiResponse::success(['id' => $area->uuid, 'name' => $area->name, 'kind' => $area->kind], 'Place added.', status: 201);
    }

    /** DELETE /business/tables/areas/{uuid} — only a place no table stands in. */
    public function destroyArea(Request $request, string $uuid): JsonResponse
    {
        $area = $this->area($this->business($request), $uuid);
        if ($area === null) {
            return ApiResponse::error('Place not found.', status: 404);
        }
        if ($area->tables()->exists()) {
            return ApiResponse::error('Move its tables to another place first.', status: 422);
        }
        $area->delete();

        return ApiResponse::success(message: 'Place removed.');
    }

    /** POST /business/tables */
    public function store(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $validated = $request->validate([
            'label' => ['required', 'string', 'max:40'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:100'],
            'areaId' => ['sometimes', 'nullable', 'string', $this->areaRule($business)],
        ]);

        $table = $this->tables->create($business, $validated['label'], $validated['capacity'] ?? null, $this->area($business, $validated['areaId'] ?? null));
        $table->setRelation('business', $business);

        return ApiResponse::success(new BusinessTableResource($table), 'Table added.', status: 201);
    }

    /** PUT /business/tables/{uuid} */
    public function update(Request $request, string $uuid): JsonResponse
    {
        $table = $this->find($request, $uuid);
        if ($table === null) {
            return ApiResponse::error('Table not found.', status: 404);
        }

        $business = $this->business($request);
        $validated = $request->validate([
            'label' => ['required', 'string', 'max:40'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:100'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            // Left out: the table stays where it is. Null: it goes to "Other".
            'areaId' => ['sometimes', 'nullable', 'string', $this->areaRule($business)],
        ]);

        $table = $this->tables->update($table, $validated['label'], $validated['capacity'] ?? null, $validated['status']);
        if (array_key_exists('areaId', $validated)) {
            $table = $this->tables->place($table, $this->area($business, $validated['areaId']));
        }
        $table->setRelation('business', $business);

        return ApiResponse::success(new BusinessTableResource($table), 'Table updated.');
    }

    /** DELETE /business/tables/{uuid} */
    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $table = $this->find($request, $uuid);
        if ($table === null) {
            return ApiResponse::error('Table not found.', status: 404);
        }

        $this->tables->delete($table);

        return ApiResponse::success(message: 'Table deleted.');
    }

    /** PATCH /business/tables/reorder */
    public function reorder(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $validated = $request->validate([
            'order' => ['required', 'array', 'min:1'],
            'order.*' => ['string'],
        ]);

        $this->tables->reorder($business, $validated['order']);

        return $this->index($request);
    }

    /** @return list<array<string, mixed>> */
    private function areaRows(Business $business): array
    {
        return $business->areas()->where('active', true)->withCount('tables')->get()
            ->map(fn (BusinessArea $a) => ['id' => $a->uuid, 'name' => $a->name, 'kind' => $a->kind, 'tables' => $a->tables_count])
            ->all();
    }

    private function areaRule(Business $business): Exists
    {
        return Rule::exists('business_areas', 'uuid')->where('business_id', $business->id);
    }

    private function area(Business $business, ?string $uuid): ?BusinessArea
    {
        return $uuid === null ? null : $business->areas()->where('uuid', $uuid)->first();
    }

    private function find(Request $request, string $uuid): ?BusinessTable
    {
        return $this->business($request)->tables()->where('uuid', $uuid)->first();
    }

    /** Where a bill on a table is: with the kitchen, bill printed, or eating. */
    private static function billStage(Order $o): string
    {
        if ($o->bill_printed_at !== null) {
            return 'printed';
        }
        $k = $o->kitchen_status?->value;

        return in_array($k, ['queued', 'preparing'], true) ? 'kot' : 'running';
    }

    /** The first letter not in $used: A, B, C… (same rule as Order::nextTableBill). */
    private static function nextLetter(array $used): string
    {
        foreach (range('A', 'Z') as $letter) {
            if (! in_array($letter, $used, true)) {
                return $letter;
            }
        }

        return (string) (27 + count(array_filter($used, 'is_numeric')));
    }
}
