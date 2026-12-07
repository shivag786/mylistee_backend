<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Business;
use App\Models\Order;
use App\Models\OwnerAlert;
use App\Models\RawMaterial;
use App\Models\TableBooking;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The owner's "today" at one glance, for the web panel's dashboard: money in
 * (cash / UPI / card / app / khata), every bill of the day, live orders and the
 * kitchen, tables and bookings, staff on duty, raw stock running low, khata,
 * reviews and alerts. Each part is only there for someone allowed to see it.
 */
class OwnerTodayService
{
    public function __construct(
        private readonly DayReportService $reports,
        private readonly AttendanceService $attendance,
        private readonly KhataService $khata,
    ) {}

    /** @return array<string, mixed> */
    public function today(Business $business, User $user): array
    {
        $date = $business->businessDateOf();
        [$from, $to] = $business->businessDayWindow($date);
        $can = fn (string $permission) => $user->canAtShop($permission);
        $owner = ! $user->isStaff();

        $out = [
            'date' => $date,
            'at' => now()->toIso8601String(),
            'live' => $this->live($business),
            'bills' => $this->bills($business, $from, $to),
            'tables' => $this->tables($business, $date),
            'menu' => $this->menu($business),
        ];

        if ($can('reports')) {
            $out['money'] = $this->money($business, $date);
            $out['week'] = $this->week($business, $date);
        } elseif ($can('cash')) {
            // A cashier with the drawer: what came in and what should be in it.
            $report = $this->reports->report($business, $date);
            $out['money'] = array_intersect_key($report, array_flip(['payments', 'cash', 'closing']));
        }
        if ($owner || $can('staff')) {
            $out['staff'] = $this->staff($business, $date);
        }
        if ($can('inventory')) {
            $out['stock'] = $this->stock($business);
        }
        if ($can('settle_bills')) {
            $khata = $this->khata->customers($business);
            $owing = array_values(array_filter($khata['customers'], fn ($c) => $c['balance'] > 0));
            $out['khata'] = [
                'totalDue' => $khata['totalDue'],
                'people' => count($owing),
                'top' => array_slice($owing, 0, 3),
            ];
        }
        if ($owner || $can('marketing')) {
            $out['customers'] = $this->customers($business, $from, $to);
        }
        if ($can('alerts')) {
            $unread = OwnerAlert::where('business_id', $business->id)->whereNull('read_at');
            $out['alerts'] = [
                'unread' => (clone $unread)->count(),
                'latest' => (clone $unread)->latest()->take(3)->get(['title', 'severity', 'created_at'])
                    ->map(fn ($a) => ['title' => $a->title, 'severity' => $a->severity, 'at' => $a->created_at?->toIso8601String()])
                    ->values()->all(),
            ];
        }

        return $out;
    }

    /** Orders waiting to be accepted, open bills, and the kitchen right now. */
    private function live(Business $business): array
    {
        $open = $business->orders()
            ->whereIn('status', [OrderStatus::Placed->value, OrderStatus::Confirmed->value])
            ->where('placed_at', '>=', now()->subDays(2))
            ->get(['id', 'status', 'kitchen_status', 'total']);
        $status = fn (Order $o) => $o->status instanceof OrderStatus ? $o->status->value : $o->status;
        $kitchen = fn (Order $o) => $o->kitchen_status?->value ?? $o->kitchen_status;
        $confirmed = $open->filter(fn ($o) => $status($o) === OrderStatus::Confirmed->value);

        return [
            'waiting' => $open->filter(fn ($o) => $status($o) === OrderStatus::Placed->value)->count(),
            'openBills' => $confirmed->count(),
            'openAmount' => round((float) $confirmed->sum('total'), 2),
            'kitchen' => $business->usesKitchen() ? [
                'queued' => $confirmed->filter(fn ($o) => $kitchen($o) === 'queued')->count(),
                'preparing' => $confirmed->filter(fn ($o) => $kitchen($o) === 'preparing')->count(),
                'ready' => $confirmed->filter(fn ($o) => $kitchen($o) === 'ready')->count(),
            ] : null,
        ];
    }

    /** Every bill of the business day, newest first: who, how much, paid how. */
    private function bills(Business $business, Carbon $from, Carbon $to): array
    {
        $orders = $business->orders()
            ->where('status', '!=', OrderStatus::AwaitingPayment->value)
            ->where('placed_at', '>=', $from)->where('placed_at', '<', $to)
            ->with(['diningTable:id,label', 'creator:id,name', 'customer:id,name'])
            ->withSum('items as item_count', 'quantity')
            ->orderByDesc('placed_at')
            ->get();
        $status = fn (Order $o) => $o->status instanceof OrderStatus ? $o->status->value : $o->status;
        $counted = $orders->filter(fn ($o) => $o->merged_into_id === null);

        return [
            'total' => $counted->filter(fn ($o) => $status($o) !== OrderStatus::Cancelled->value)->count(),
            'paid' => $counted->filter(fn ($o) => in_array($status($o), [OrderStatus::Paid->value, OrderStatus::Completed->value], true))->count(),
            'open' => $counted->filter(fn ($o) => in_array($status($o), [OrderStatus::Placed->value, OrderStatus::Confirmed->value], true))->count(),
            'cancelled' => $counted->filter(fn ($o) => $status($o) === OrderStatus::Cancelled->value)->count(),
            'list' => $orders->take(40)->map(fn (Order $o) => [
                'id' => $o->uuid,
                'token' => $o->token,
                'serial' => $o->serial,
                'status' => $status($o),
                'at' => $o->placed_at?->toIso8601String(),
                'service' => $o->serviceLabel(),
                'table' => $o->diningTable?->label,
                'source' => $o->source === 'counter' ? 'counter' : ($o->table_id ? 'table_qr' : ($o->source === 'online' ? 'link' : 'app')),
                'customer' => $o->customer_label ?? $o->customer?->name,
                'by' => $o->creator?->name,
                'items' => (int) $o->item_count,
                'total' => (float) $o->total,
                'payment' => $this->paymentLabel($o),
                'merged' => $o->merged_into_id !== null,
            ])->values()->all(),
        ];
    }

    private function paymentLabel(Order $o): ?string
    {
        if ($o->payment_split) {
            return collect($o->payment_split)
                ->map(fn ($p) => (PaymentMethod::tryFrom((string) $p['method'])?->label() ?? $p['method']).' ₹'.rtrim(rtrim(number_format((float) $p['amount'], 2, '.', ''), '0'), '.'))
                ->join(' + ');
        }
        $method = $o->payment_method instanceof PaymentMethod ? $o->payment_method : PaymentMethod::tryFrom((string) $o->payment_method);

        return $method?->label();
    }

    /** The day report's money, trimmed to what the dashboard shows. */
    private function money(Business $business, string $date): array
    {
        $r = $this->reports->report($business, $date);

        return [
            'sales' => $r['sales']['total'],
            'orders' => $r['sales']['orders'],
            'averageBill' => $r['sales']['averageBill'],
            'discounts' => $r['sales']['discounts']['total'],
            'tax' => $r['sales']['tax'],
            'lastWeek' => $r['lastWeek'],
            'payments' => $r['payments'],
            'services' => $r['services'],
            'sources' => $r['sources'],
            'hourly' => $r['hourly'],
            'topItems' => array_slice($r['topItems'], 0, 5),
            'byStaff' => $r['staff'],
            'cancelled' => ['orders' => $r['cancelled']['orders'], 'amount' => $r['cancelled']['amount']],
            'cash' => array_diff_key($r['cash'], ['movements' => true]),
            'closed' => $r['closing'] !== null,
        ];
    }

    /** Sales of the last seven business days, today last. */
    private function week(Business $business, string $date): array
    {
        [$from] = $business->businessDayWindow(Carbon::parse($date)->subDays(6)->toDateString());
        $paid = $business->orders()
            ->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Completed->value])
            ->where('paid_at', '>=', $from)
            ->get(['total', 'paid_at']);
        $byDay = [];
        foreach ($paid as $o) {
            $day = $business->businessDateOf($o->paid_at);
            $byDay[$day] = ($byDay[$day] ?? 0) + (float) $o->total;
        }
        $series = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = Carbon::parse($date)->subDays($i)->toDateString();
            $series[] = ['date' => $day, 'amount' => round($byDay[$day] ?? 0, 2)];
        }

        return $series;
    }

    /** Tables in use now and today's bookings. */
    private function tables(Business $business, string $date): ?array
    {
        $tables = $business->tables()->where('status', 'active')->count();
        [$from, $to] = $business->businessDayWindow($date);
        $bookings = TableBooking::where('business_id', $business->id)
            ->whereIn('status', TableBooking::HOLDING)
            ->where('starts_at', '>=', $from)->where('starts_at', '<', $to)
            ->orderBy('starts_at')
            ->get(['name', 'guests', 'starts_at', 'status']);
        if ($tables === 0 && $bookings->isEmpty()) {
            return null;
        }
        $busy = $business->orders()
            ->whereIn('status', [OrderStatus::Placed->value, OrderStatus::Confirmed->value])
            ->whereNotNull('table_id')
            ->where('placed_at', '>=', now()->subDays(2))
            ->distinct()->count('table_id');
        $next = $bookings->first(fn ($b) => $b->starts_at->isFuture());

        return [
            'total' => $tables,
            'busy' => min($busy, $tables),
            'free' => max(0, $tables - $busy),
            'bookings' => $bookings->count(),
            'guests' => (int) $bookings->sum('guests'),
            'next' => $next ? ['name' => $next->name, 'guests' => $next->guests, 'at' => $next->starts_at->toIso8601String()] : null,
        ];
    }

    /** Dishes switched off or sold out. */
    private function menu(Business $business): array
    {
        $products = $business->products();
        $out = (clone $products)->where('is_visible', true)
            ->where(fn ($q) => $q->where('in_stock', false)->orWhere(fn ($w) => $w->whereNotNull('stock_qty')->where('stock_qty', '<=', 0)))
            ->orderBy('name')->get(['name']);

        return [
            'items' => (clone $products)->count(),
            'hidden' => (clone $products)->where('is_visible', false)->count(),
            'soldOut' => $out->count(),
            'soldOutNames' => $out->take(6)->pluck('name')->all(),
        ];
    }

    /** Who is in, late or missing today. */
    private function staff(Business $business, string $date): array
    {
        $rows = collect($this->attendance->day($business, $date));
        $in = fn ($r) => ! empty($r['checkIn']);
        $count = fn (string ...$s) => $rows->filter(fn ($r) => in_array($r['status'], $s, true))->count();

        return [
            'total' => $rows->count(),
            'onDuty' => $rows->filter(fn ($r) => $in($r) && empty($r['checkOut']))->count(),
            'present' => $count('present', 'late', 'half_day'),
            'late' => $count('late'),
            'notIn' => $count('not_in', 'absent'),
            'yet' => $count('yet'),
            'leave' => $count('leave', 'week_off'),
            'people' => $rows->map(fn ($r) => [
                'id' => $r['staff']['id'],
                'name' => $r['staff']['name'],
                'role' => $r['staff']['role'],
                'status' => $r['status'],
                'checkIn' => $r['checkIn'] ?? null,
                'checkOut' => $r['checkOut'] ?? null,
                'lateMinutes' => $r['lateMinutes'] ?? 0,
            ])->values()->all(),
        ];
    }

    /** Raw materials at or below their low mark, lowest first. */
    private function stock(Business $business): ?array
    {
        $materials = RawMaterial::where('business_id', $business->id)->where('is_active', true)->get();
        if ($materials->isEmpty()) {
            return null;
        }
        $low = $materials->filter->isLow()
            ->sortBy(fn (RawMaterial $m) => $m->low_stock_at > 0 ? $m->stock_qty / $m->low_stock_at : $m->stock_qty)
            ->values();

        return [
            'materials' => $materials->count(),
            'low' => $low->count(),
            'out' => $materials->filter(fn ($m) => $m->stock_qty <= 0)->count(),
            'list' => $low->take(8)->map(fn (RawMaterial $m) => [
                'id' => $m->uuid,
                'name' => $m->name,
                'unit' => $m->unit,
                'qty' => round((float) $m->stock_qty, 3),
                'lowAt' => round((float) $m->low_stock_at, 3),
            ])->all(),
        ];
    }

    /** New faces and what customers said today. */
    private function customers(Business $business, Carbon $from, Carbon $to): array
    {
        $reviews = $business->reviews()->where('status', 'published');

        return [
            'newToday' => $business->shopCustomers()->where('created_at', '>=', $from)->where('created_at', '<', $to)->count(),
            'followers' => $business->followers()->count(),
            'visitsToday' => $business->visits()->where('created_at', '>=', $from)->where('created_at', '<', $to)->count(),
            'reviewsToday' => (clone $reviews)->where('created_at', '>=', $from)->where('created_at', '<', $to)->count(),
            'rating' => round((float) (clone $reviews)->avg('rating'), 1),
            'reviews' => (clone $reviews)->count(),
            'latestReview' => optional((clone $reviews)->latest()->first(['reviewer_name', 'rating', 'comment', 'created_at']), fn ($r) => [
                'name' => $r->reviewer_name,
                'rating' => $r->rating,
                'comment' => $r->comment,
                'at' => $r->created_at?->toIso8601String(),
            ]),
        ];
    }
}
