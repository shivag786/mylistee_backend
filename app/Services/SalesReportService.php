<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Business;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sales over a few business days, for the vendor app's Money tab and Sales
 * report: totals, how it was paid, a bar per day, best sellers, and the same
 * numbers for the period before so the app can say "up 12%".
 *
 * Days follow the shop's day-start hour like the day-end report, and a sale
 * counts on the day its bill was paid.
 */
class SalesReportService
{
    public const PERIODS = ['today', 'yesterday', '7d', '30d', 'month'];

    public function __construct(private readonly DayReportService $days) {}

    /** @return array<string, mixed> */
    public function report(Business $business, string $period): array
    {
        $today = Carbon::parse($business->businessDateOf());
        [$fromDate, $toDate, $prevFrom, $prevTo] = match ($period) {
            'yesterday' => [$today->copy()->subDay(), $today->copy()->subDay(), $today->copy()->subDays(2), $today->copy()->subDays(2)],
            '7d' => [$today->copy()->subDays(6), $today, $today->copy()->subDays(13), $today->copy()->subDays(7)],
            '30d' => [$today->copy()->subDays(29), $today, $today->copy()->subDays(59), $today->copy()->subDays(30)],
            'month' => [$today->copy()->startOfMonth(), $today, $today->copy()->startOfMonth()->subMonthNoOverflow(), $today->copy()->subMonthNoOverflow()],
            default => [$today, $today, $today->copy()->subDay(), $today->copy()->subDay()],
        };

        [$from, $to] = $this->window($business, $fromDate, $toDate);
        [$pFrom, $pTo] = $this->window($business, $prevFrom, $prevTo);

        $paid = $this->paid($business, $from, $to)->get();
        $previous = $this->paid($business, $pFrom, $pTo)
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(total), 0) as amount')->first();
        $cancelled = $business->orders()
            ->where('status', OrderStatus::Cancelled->value)
            ->where('cancelled_at', '>=', $from)->where('cancelled_at', '<', $to)
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(total), 0) as amount')->first();

        $sum = fn (string $col) => round((float) $paid->sum(fn ($o) => (float) $o->{$col}), 2);
        $total = $sum('total');
        $orders = $paid->count();
        $prevOrders = (int) ($previous->n ?? 0);
        $prevTotal = round((float) ($previous->amount ?? 0), 2);

        return [
            'period' => $period,
            'from' => $fromDate->toDateString(),
            'to' => $toDate->toDateString(),
            'today' => $today->toDateString(),
            'days' => (int) $fromDate->diffInDays($toDate) + 1,
            'totals' => [
                'sales' => $total,
                'orders' => $orders,
                'averageBill' => $orders > 0 ? round($total / $orders, 2) : 0.0,
                'discounts' => round($sum('bill_discount') + $sum('coupon_discount') + $sum('manual_discount') + $sum('coin_discount'), 2),
                'tax' => round($sum('cgst') + $sum('sgst'), 2),
                'deliveryFees' => $sum('delivery_fee'),
                'newCustomers' => $this->newCustomers($business, $from, $to),
            ],
            'previous' => [
                'from' => $prevFrom->toDateString(),
                'to' => $prevTo->toDateString(),
                'sales' => $prevTotal,
                'orders' => $prevOrders,
                'averageBill' => $prevOrders > 0 ? round($prevTotal / $prevOrders, 2) : 0.0,
                'newCustomers' => $this->newCustomers($business, $pFrom, $pTo),
            ],
            'payments' => $this->payments($paid),
            'cancelled' => ['orders' => (int) ($cancelled->n ?? 0), 'amount' => round((float) ($cancelled->amount ?? 0), 2)],
            'topItems' => $this->topItems($business, $from, $to),
            'series' => $this->series($business, $paid, $fromDate, $toDate),
            'hourly' => $this->hourly($paid),
        ];
    }

    /** @return array{0: Carbon, 1: Carbon} the UTC window from the first day's start to the last day's end */
    private function window(Business $business, Carbon $fromDate, Carbon $toDate): array
    {
        return [
            $business->businessDayWindow($fromDate->toDateString())[0],
            $business->businessDayWindow($toDate->toDateString())[1],
        ];
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasMany<Order, Business> */
    private function paid(Business $business, Carbon $from, Carbon $to)
    {
        return $business->orders()
            ->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Completed->value])
            ->where('paid_at', '>=', $from)->where('paid_at', '<', $to);
    }

    /**
     * Cash, Listee Pay (paid online in the app) and UPI / card at the counter.
     *
     * @return array<string, array{orders: int, amount: float}>
     */
    private function payments(Collection $paid): array
    {
        $rows = collect($this->days->payments($paid)['rows'])->keyBy('method');
        $pick = fn (array $keys) => [
            'orders' => (int) $rows->only($keys)->sum('orders'),
            'amount' => round((float) $rows->only($keys)->sum('amount'), 2),
        ];

        return [
            'cash' => $pick(['cash']),
            'listeePay' => $pick(['app']),
            'upiCard' => $pick(['upi', 'card', 'online']),
        ];
    }

    /** Customers whose first paid order here falls in the window. */
    private function newCustomers(Business $business, Carbon $from, Carbon $to): int
    {
        $firsts = Order::query()
            ->where('business_id', $business->id)
            ->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Completed->value])
            ->whereNotNull('customer_id')
            ->whereNotNull('paid_at')
            ->groupBy('customer_id')
            ->selectRaw('customer_id, MIN(paid_at) as first_paid');

        return DB::query()->fromSub($firsts, 'f')
            ->where('first_paid', '>=', $from)->where('first_paid', '<', $to)
            ->count();
    }

    /** @return list<array{name: string, quantity: int, amount: float}> */
    private function topItems(Business $business, Carbon $from, Carbon $to): array
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.business_id', $business->id)
            ->whereIn('orders.status', [OrderStatus::Paid->value, OrderStatus::Completed->value])
            ->where('orders.paid_at', '>=', $from)->where('orders.paid_at', '<', $to)
            ->groupBy('order_items.name')
            ->selectRaw('order_items.name as name, SUM(order_items.quantity) as qty, SUM(order_items.unit_price * order_items.quantity) as amt')
            ->orderByDesc('qty')->orderByDesc('amt')
            ->limit(8)
            ->get()
            ->map(fn ($r) => ['name' => (string) $r->name, 'quantity' => (int) $r->qty, 'amount' => round((float) $r->amt, 2)])
            ->values()->all();
    }

    /**
     * One row per business day, empty days included.
     *
     * @return list<array{date: string, orders: int, amount: float}>
     */
    private function series(Business $business, Collection $paid, Carbon $fromDate, Carbon $toDate): array
    {
        $byDay = $paid->groupBy(fn (Order $o) => $business->businessDateOf($o->paid_at));
        $rows = [];
        for ($d = $fromDate->copy(); $d->lte($toDate); $d->addDay()) {
            $key = $d->toDateString();
            $day = $byDay->get($key, collect());
            $rows[] = ['date' => $key, 'orders' => $day->count(), 'amount' => round((float) $day->sum('total'), 2)];
        }

        return $rows;
    }

    /** @return list<array{hour: int, orders: int, amount: float}> sales by local hour of the day */
    private function hourly(Collection $paid): array
    {
        $zone = config('app.business_timezone', 'Asia/Kolkata');

        return $paid->groupBy(fn (Order $o) => (int) $o->paid_at->copy()->timezone($zone)->format('G'))
            ->map(fn (Collection $g, $hour) => ['hour' => (int) $hour, 'orders' => $g->count(), 'amount' => round((float) $g->sum('total'), 2)])
            ->sortBy('hour')->values()->all();
    }
}
