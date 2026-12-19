<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\ServiceType;
use App\Models\Business;
use App\Models\CashMovement;
use App\Models\DayClosing;
use App\Models\HiddenReportEntry;
use App\Models\KhataEntry;
use App\Models\Order;
use App\Models\User;
use App\Support\SimpleXlsx;
use App\Support\TablePdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Money history for any stretch of days: every bill payment, cash put in or
 * taken out of the drawer, khata money received and cancelled bills, plus a
 * day-by-day report with the cash count. The same numbers go to the screen,
 * a PDF and an Excel file.
 *
 * Days are business days (the shop's day-start hour), as in the day report.
 *
 * Entries the shop hid are left out of everything — list, totals, day lines
 * and files — and come back only in the Hidden transactions list
 * (`hidden` filter) until shown again.
 */
class ReportHistoryService
{
    public const KINDS = ['all', 'sales', 'cash', 'cash_in', 'cash_out', 'khata', 'cancelled'];

    public const METHODS = ['cash', 'upi', 'card', 'credit', 'app', 'online'];

    /** What a cashier without "see sales" may look at: the drawer only. */
    public const CASH_KINDS = ['cash', 'cash_in', 'cash_out'];

    public const MAX_DAYS = 366;

    private const METHOD_LABELS = [
        'cash' => 'Cash', 'upi' => 'UPI', 'card' => 'Card', 'credit' => 'Khata (udhaar)', 'app' => 'Paid in app', 'online' => 'Other online',
    ];

    private const KIND_LABELS = [
        'sale' => 'Bill paid', 'cash_in' => 'Cash in', 'cash_out' => 'Cash out', 'khata' => 'Khata received', 'cancelled' => 'Cancelled',
    ];

    /**
     * Everything for the period, before paging.
     *
     * @param  array{kind?: string, method?: ?string, staff?: ?string, hidden?: bool}  $filters
     * @return array{from: string, to: string, rows: list<array<string, mixed>>, all: list<array<string, mixed>>, summary: array<string, mixed>, days: list<array<string, mixed>>, staff: list<array{id: string, name: string}>}
     */
    public function build(Business $business, string $from, string $to, array $filters = []): array
    {
        [$start] = $business->businessDayWindow($from);
        [, $end] = $business->businessDayWindow($to);

        $paid = $business->orders()
            ->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Completed->value])
            ->where('paid_at', '>=', $start)->where('paid_at', '<', $end)
            ->with('diningTable:id,label')
            ->get();
        $cancelled = $business->orders()
            ->where('status', OrderStatus::Cancelled->value)
            ->whereNull('merged_into_id')
            ->where('cancelled_at', '>=', $start)->where('cancelled_at', '<', $end)
            ->get();
        $movements = CashMovement::where('business_id', $business->id)
            ->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
            ->get();
        $khata = KhataEntry::where('business_id', $business->id)
            ->where('type', KhataEntry::PAYMENT)
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->get();
        // Every khata payment's drawer line stays out (shown as the payment), hidden or not.
        $khataMovementIds = $khata->pluck('cash_movement_id')->filter()->all();

        // Hidden entries: out of the normal view, the only thing in the hidden one.
        $onlyHidden = (bool) ($filters['hidden'] ?? false);
        $hidden = HiddenReportEntry::where('business_id', $business->id)->get(['entry_type', 'entry_id'])
            ->groupBy('entry_type')->map(fn ($g) => array_flip($g->pluck('entry_id')->all()));
        $keep = fn (string $type) => fn ($m) => isset($hidden[$type][$m->id]) === $onlyHidden;
        $paid = $paid->filter($keep(HiddenReportEntry::ORDER))->values();
        $cancelled = $cancelled->filter($keep(HiddenReportEntry::ORDER))->values();
        $movements = $movements->filter($keep(HiddenReportEntry::CASH))->values();
        $khata = $khata->filter($keep(HiddenReportEntry::KHATA))->values();

        $userIds = collect()
            ->merge($paid->pluck('paid_by'))->merge($paid->pluck('created_by'))
            ->merge($cancelled->pluck('cancelled_by'))->merge($movements->pluck('user_id'))->merge($khata->pluck('created_by'))
            ->filter()->unique()->values();
        $users = User::whereIn('id', $userIds)->get(['id', 'uuid', 'name'])->keyBy('id');
        $name = fn (?int $id) => $id !== null ? ($users[$id]->name ?? null) : null;
        $uuid = fn (?int $id) => $id !== null ? ($users[$id]->uuid ?? null) : null;

        $rows = [];
        foreach ($paid as $o) {
            $gateway = $o->isPaidOnline() ? min((float) $o->online_amount, (float) $o->total) : 0.0;
            $counter = round((float) $o->total - $gateway, 2);
            $parts = [];
            if ($gateway > 0) {
                $parts['app'] = $gateway;
            }
            if ($counter > 0) {
                foreach (DayReportService::counterParts($o, $counter) as $method => $amount) {
                    $key = match ($method) {
                        'upi' => 'upi', 'card' => 'card', 'credit' => 'credit', 'online' => 'online', default => 'cash',
                    };
                    $parts[$key] = ($parts[$key] ?? 0) + (float) $amount;
                }
            }
            if ($parts === []) {
                $parts['cash'] = 0.0;
            }
            $by = $o->paid_by ?? $o->created_by;
            foreach ($parts as $method => $amount) {
                $rows[] = [
                    'id' => $o->uuid.':'.$method,
                    'hideId' => 'order:'.$o->uuid,
                    'orderId' => $o->uuid,
                    'at' => $o->paid_at,
                    'kind' => 'sale',
                    'title' => 'Bill #'.$o->token.($o->serial ? ' · No. '.$o->serial : ''),
                    'detail' => $this->orderDetail($o),
                    'invoiceNo' => $o->invoice_no,
                    'method' => $method,
                    'amount' => round((float) $amount, 2),
                    'billTotal' => (float) $o->total,
                    'by' => $name($by),
                    'byId' => $uuid($by),
                ];
            }
        }
        foreach ($movements as $m) {
            if (in_array($m->id, $khataMovementIds, true)) {
                continue; // shown as the khata payment itself
            }
            $rows[] = [
                'id' => $m->uuid,
                'hideId' => 'cash:'.$m->uuid,
                'orderId' => null,
                'at' => $m->created_at,
                'kind' => $m->type === 'out' ? 'cash_out' : 'cash_in',
                'title' => $m->type === 'out' ? 'Cash out' : 'Cash in',
                'detail' => (string) $m->reason,
                'invoiceNo' => null,
                'method' => 'cash',
                'amount' => (float) $m->amount,
                'billTotal' => null,
                'by' => $name($m->user_id),
                'byId' => $uuid($m->user_id),
            ];
        }
        foreach ($khata as $k) {
            $method = match ((string) $k->method) {
                'upi' => 'upi', 'card' => 'card', 'online' => 'online', default => 'cash',
            };
            $rows[] = [
                'id' => $k->uuid,
                'hideId' => 'khata:'.$k->uuid,
                'orderId' => null,
                'at' => $k->created_at,
                'kind' => 'khata',
                'title' => 'Khata received',
                'detail' => trim(($k->name ?: '').' '.self::maskPhone((string) $k->phone)).($k->note ? ' · '.$k->note : ''),
                'invoiceNo' => null,
                'method' => $method,
                'amount' => (float) $k->amount,
                'billTotal' => null,
                'by' => $name($k->created_by),
                'byId' => $uuid($k->created_by),
            ];
        }
        foreach ($cancelled as $o) {
            $rows[] = [
                'id' => $o->uuid.':cancelled',
                'hideId' => 'order:'.$o->uuid,
                'orderId' => $o->uuid,
                'at' => $o->cancelled_at,
                'kind' => 'cancelled',
                'title' => 'Bill #'.$o->token.' cancelled',
                'detail' => $o->cancel_reason ?: $this->orderDetail($o),
                'invoiceNo' => null,
                'method' => null,
                'amount' => (float) $o->total,
                'billTotal' => (float) $o->total,
                'by' => $name($o->cancelled_by),
                'byId' => $uuid($o->cancelled_by),
            ];
        }

        $zone = config('app.business_timezone', 'Asia/Kolkata');
        $rows = collect($rows)
            ->map(function (array $r) use ($business, $zone): array {
                $at = $r['at'] instanceof \DateTimeInterface ? Carbon::instance($r['at']) : now();
                $r['date'] = $business->businessDateOf($at);
                $r['at'] = $at->toIso8601String();
                $r['time'] = $at->copy()->timezone($zone)->format('d M, h:i A');
                $r['kindLabel'] = self::KIND_LABELS[$r['kind']];
                $r['methodLabel'] = $r['method'] !== null ? self::METHOD_LABELS[$r['method']] : null;
                // Money that came into the shop (a khata sale is not money yet; a cancel is not money).
                $r['in'] = in_array($r['kind'], ['sale', 'cash_in', 'khata'], true) && $r['method'] !== 'credit' ? $r['amount'] : 0.0;
                $r['out'] = $r['kind'] === 'cash_out' ? $r['amount'] : 0.0;

                return $r;
            })
            ->sortByDesc('at')->values();

        $all = $rows->all();
        $filtered = $rows->filter(fn (array $r) => $this->matches($r, $filters))->values()->all();

        return [
            'from' => $from,
            'to' => $to,
            'rows' => $filtered,
            'all' => $all,
            'summary' => $this->summary($paid, $cancelled, $movements, $khata, $filtered),
            'days' => $this->days($business, $from, $to, $rows, $paid, $movements),
            'staff' => $users->map(fn (User $u) => ['id' => (string) $u->uuid, 'name' => (string) $u->name])->sortBy('name')->values()->all(),
        ];
    }

    /** @param array<string, mixed> $r @param array{kind?: string, method?: ?string, staff?: ?string} $f */
    private function matches(array $r, array $f): bool
    {
        $kind = $f['kind'] ?? 'all';
        $ok = match ($kind) {
            'sales' => $r['kind'] === 'sale',
            'cash' => in_array($r['kind'], ['cash_in', 'cash_out'], true) || (in_array($r['kind'], ['sale', 'khata'], true) && $r['method'] === 'cash'),
            'cash_in' => $r['kind'] === 'cash_in',
            'cash_out' => $r['kind'] === 'cash_out',
            'khata' => $r['kind'] === 'khata' || ($r['kind'] === 'sale' && $r['method'] === 'credit'),
            'cancelled' => $r['kind'] === 'cancelled',
            default => true,
        };
        if ($ok && ! empty($f['method'])) {
            $ok = $r['method'] === $f['method'];
        }
        if ($ok && ! empty($f['staff'])) {
            $ok = $r['byId'] === $f['staff'];
        }

        return $ok;
    }

    /**
     * @param  Collection<int, Order>  $paid
     * @param  Collection<int, Order>  $cancelled
     * @param  Collection<int, CashMovement>  $movements
     * @param  Collection<int, KhataEntry>  $khata
     * @param  list<array<string, mixed>>  $filtered
     * @return array<string, mixed>
     */
    private function summary(Collection $paid, Collection $cancelled, Collection $movements, Collection $khata, array $filtered): array
    {
        $sum = fn (string $col) => round((float) $paid->sum(fn ($o) => (float) $o->{$col}), 2);
        $byMethod = array_fill_keys(self::METHODS, 0.0);
        foreach ($this->saleParts($paid) as [$method, $amount]) {
            $byMethod[$method] += $amount;
        }
        $khataCash = round((float) $khata->filter(fn ($k) => in_array((string) $k->method, ['', 'cod', 'cash'], true))->sum('amount'), 2);
        $cashIn = round((float) $movements->where('type', 'in')->sum('amount'), 2);
        $cashOut = round((float) $movements->where('type', 'out')->sum('amount'), 2);
        $total = $sum('total');
        $discounts = round($sum('bill_discount') + $sum('coupon_discount') + $sum('manual_discount') + $sum('coin_discount'), 2);

        return [
            'orders' => $paid->count(),
            'sales' => $total,
            'averageBill' => $paid->count() > 0 ? round($total / $paid->count(), 2) : 0.0,
            'discounts' => $discounts,
            'tax' => round($sum('cgst') + $sum('sgst'), 2),
            'byMethod' => array_map(fn ($v) => round($v, 2), $byMethod),
            'cashSales' => round($byMethod['cash'], 2),
            // Cash in includes khata money received in cash (it went into the drawer).
            'cashIn' => $cashIn,
            'cashOut' => $cashOut,
            'khataReceived' => round((float) $khata->sum('amount'), 2),
            'khataReceivedCash' => $khataCash,
            'netCash' => round($byMethod['cash'] + $cashIn - $cashOut, 2),
            'cancelled' => ['orders' => $cancelled->count(), 'amount' => round((float) $cancelled->sum('total'), 2)],
            'filtered' => [
                'count' => count($filtered),
                'in' => round(array_sum(array_column($filtered, 'in')), 2),
                'out' => round(array_sum(array_column($filtered, 'out')), 2),
                'amount' => round(array_sum(array_column($filtered, 'amount')), 2),
            ],
        ];
    }

    /** @param Collection<int, Order> $paid @return list<array{0: string, 1: float}> */
    private function saleParts(Collection $paid): array
    {
        $out = [];
        foreach ($paid as $o) {
            $gateway = $o->isPaidOnline() ? min((float) $o->online_amount, (float) $o->total) : 0.0;
            $counter = round((float) $o->total - $gateway, 2);
            if ($gateway > 0) {
                $out[] = ['app', $gateway];
            }
            if ($counter > 0) {
                foreach (DayReportService::counterParts($o, $counter) as $method => $amount) {
                    $out[] = [match ($method) {
                        'upi' => 'upi', 'card' => 'card', 'credit' => 'credit', 'online' => 'online', default => 'cash',
                    }, (float) $amount];
                }
            }
        }

        return $out;
    }

    /**
     * One line per business day, oldest first, with the cash count.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  Collection<int, Order>  $paid
     * @param  Collection<int, CashMovement>  $movements
     * @return list<array<string, mixed>>
     */
    private function days(Business $business, string $from, string $to, Collection $rows, Collection $paid, Collection $movements): array
    {
        $closings = DayClosing::where('business_id', $business->id)
            ->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
            ->with('closer:id,name')->get()->keyBy(fn ($c) => $c->business_date->toDateString());
        // Cash left at a close carries to the next day only (see DayReportService::cash).
        $before = DayClosing::where('business_id', $business->id)
            ->whereDate('business_date', Carbon::parse($from)->subDay()->toDateString())->first();
        $carry = (float) ($before?->cash_left ?? 0);

        $paidByDay = $paid->groupBy(fn (Order $o) => $business->businessDateOf($o->paid_at));
        $salesRows = $rows->where('kind', 'sale')->groupBy('date');
        $cancelRows = $rows->where('kind', 'cancelled')->groupBy('date');
        $moves = $movements->groupBy(fn ($m) => $m->business_date->toDateString());

        $out = [];
        for ($d = Carbon::parse($from); $d->toDateString() <= $to; $d->addDay()) {
            $date = $d->toDateString();
            $orders = $paidByDay->get($date, collect());
            $parts = $salesRows->get($date, collect());
            $m = $moves->get($date, collect());
            $method = fn (string $k) => round((float) $parts->where('method', $k)->sum('amount'), 2);
            $cashIn = round((float) $m->where('type', 'in')->sum('amount'), 2);
            $cashOut = round((float) $m->where('type', 'out')->sum('amount'), 2);
            $closing = $closings->get($date);
            $opening = $closing !== null ? (float) $closing->opening_cash : $carry;
            $expected = $closing !== null ? (float) $closing->expected_cash : round($opening + $method('cash') + $cashIn - $cashOut, 2);

            $out[] = [
                'date' => $date,
                'orders' => $orders->count(),
                'sales' => round((float) $orders->sum('total'), 2),
                'cash' => $method('cash'),
                'upi' => $method('upi'),
                'card' => $method('card'),
                'credit' => $method('credit'),
                'app' => $method('app'),
                'online' => $method('online'),
                'discounts' => round((float) $orders->sum(fn ($o) => (float) $o->bill_discount + (float) $o->coupon_discount + (float) $o->manual_discount + (float) $o->coin_discount), 2),
                'tax' => round((float) $orders->sum(fn ($o) => (float) $o->cgst + (float) $o->sgst), 2),
                'cancelled' => $cancelRows->get($date, collect())->count(),
                'cancelledAmount' => round((float) $cancelRows->get($date, collect())->sum('amount'), 2),
                'cashIn' => $cashIn,
                'cashOut' => $cashOut,
                'opening' => round($opening, 2),
                'expected' => round($expected, 2),
                'counted' => $closing !== null ? (float) $closing->counted_cash : null,
                'difference' => $closing !== null ? (float) $closing->difference : null,
                'cashLeft' => $closing !== null ? (float) $closing->cash_left : null,
                'closed' => $closing !== null,
                'closedBy' => $closing?->closer?->name,
            ];
            $carry = $closing !== null ? (float) $closing->cash_left : 0.0;
        }

        return array_reverse($out);
    }

    /** Only the drawer: what a cashier without "see sales" may see. @param array<string, mixed> $data @return array<string, mixed> */
    public static function cashOnly(array $data): array
    {
        $s = $data['summary'];
        $data['summary'] = array_intersect_key($s, array_flip(['cashSales', 'cashIn', 'cashOut', 'khataReceivedCash', 'netCash', 'filtered']));
        $keep = ['date', 'cash', 'cashIn', 'cashOut', 'opening', 'expected', 'counted', 'difference', 'cashLeft', 'closed', 'closedBy'];
        $data['days'] = array_map(fn ($d) => array_intersect_key($d, array_flip($keep)), $data['days']);

        return $data;
    }

    /**
     * Hide entries ("order:{uuid}", "cash:{uuid}", "khata:{uuid}") of this
     * shop, or show them again. Returns how many changed.
     *
     * @param  list<string>  $ids
     */
    public function setHidden(Business $business, array $ids, bool $hide, ?User $by): int
    {
        $wanted = ['order' => [], 'cash' => [], 'khata' => []];
        foreach ($ids as $id) {
            [$type, $uuid] = array_pad(explode(':', (string) $id, 2), 2, '');
            if (isset($wanted[$type]) && $uuid !== '') {
                $wanted[$type][] = $uuid;
            }
        }
        $found = [
            HiddenReportEntry::ORDER => $business->orders()->whereIn('uuid', $wanted['order'])->pluck('id')->all(),
            HiddenReportEntry::CASH => CashMovement::where('business_id', $business->id)->whereIn('uuid', $wanted['cash'])->pluck('id')->all(),
            HiddenReportEntry::KHATA => KhataEntry::where('business_id', $business->id)->whereIn('uuid', $wanted['khata'])->pluck('id')->all(),
        ];

        $changed = 0;
        foreach ($found as $type => $entryIds) {
            foreach ($entryIds as $entryId) {
                if ($hide) {
                    $row = HiddenReportEntry::firstOrCreate(
                        ['entry_type' => $type, 'entry_id' => $entryId],
                        ['business_id' => $business->id, 'hidden_by' => $by?->id],
                    );
                    $changed += $row->wasRecentlyCreated ? 1 : 0;
                } else {
                    $changed += HiddenReportEntry::where('business_id', $business->id)
                        ->where('entry_type', $type)->where('entry_id', $entryId)->delete();
                }
            }
        }

        return $changed;
    }

    /** How many entries this shop has hidden, all time. */
    public function hiddenCount(Business $business): int
    {
        return HiddenReportEntry::where('business_id', $business->id)->count();
    }

    // ---- Files -------------------------------------------------------------

    /** @param array<string, mixed> $data */
    public function pdf(Business $business, array $data, string $report, bool $full = true): string
    {
        $pdf = new TablePdf($business->name.' · '.($report === 'daily' ? 'Daily report' : 'Transactions'), $this->periodLabel($data).$this->filterLabel($data));
        $s = $data['summary'];
        $money = fn ($v) => self::money((float) $v);

        if ($full) {
            $pdf->summary([
                'Sales' => $money($s['sales']),
                'Bills' => (string) $s['orders'],
                'Average bill' => $money($s['averageBill']),
                'Discounts' => $money($s['discounts']),
                'Cash' => $money($s['byMethod']['cash']),
                'UPI' => $money($s['byMethod']['upi']),
                'Card' => $money($s['byMethod']['card']),
                'Paid in app' => $money($s['byMethod']['app']),
                'Khata given' => $money($s['byMethod']['credit']),
                'Khata received' => $money($s['khataReceived']),
                'GST' => $money($s['tax']),
                'Cancelled' => $s['cancelled']['orders'].' · '.$money($s['cancelled']['amount']),
                'Cash in' => $money($s['cashIn']),
                'Cash out' => $money($s['cashOut']),
                'Net cash' => $money($s['netCash']),
            ]);
        } else {
            $pdf->summary(['Cash sales' => $money($s['cashSales']), 'Cash in' => $money($s['cashIn']), 'Cash out' => $money($s['cashOut']), 'Net cash' => $money($s['netCash'])]);
        }

        if ($report === 'daily') {
            $pdf->heading('Day by day');
            $columns = $full
                ? [['Date', 1.3, 'l'], ['Bills', 0.6, 'r'], ['Sales', 1.1, 'r'], ['Cash', 1, 'r'], ['UPI', 1, 'r'], ['Card', 0.9, 'r'], ['App', 0.9, 'r'], ['Khata', 0.9, 'r'], ['Disc.', 0.8, 'r'], ['Cash in', 0.9, 'r'], ['Cash out', 0.9, 'r'], ['Counted', 1, 'r'], ['Diff.', 0.8, 'r']]
                : [['Date', 1.3, 'l'], ['Opening', 1, 'r'], ['Cash sales', 1, 'r'], ['Cash in', 1, 'r'], ['Cash out', 1, 'r'], ['Counted', 1, 'r'], ['Difference', 1, 'r'], ['Closed by', 1.4, 'l']];
            $rows = [];
            foreach ($data['days'] as $d) {
                $date = Carbon::parse($d['date'])->format('D, d M Y');
                $counted = $d['counted'] !== null ? $money($d['counted']) : 'Not closed';
                $diff = $d['difference'] !== null ? $money($d['difference']) : '-';
                $rows[] = $full
                    ? [$date, (string) $d['orders'], $money($d['sales']), $money($d['cash']), $money($d['upi']), $money($d['card']), $money($d['app']), $money($d['credit']), $money($d['discounts']), $money($d['cashIn']), $money($d['cashOut']), $counted, $diff]
                    : [$date, $money($d['opening']), $money($d['cash']), $money($d['cashIn']), $money($d['cashOut']), $counted, $diff, (string) ($d['closedBy'] ?? '')];
            }
            $t = fn (string $k) => $money(array_sum(array_column($data['days'], $k)));
            $diffs = array_filter(array_column($data['days'], 'difference'), fn ($v) => $v !== null);
            $rows[] = $full
                ? ['=Total', (string) array_sum(array_column($data['days'], 'orders')), $t('sales'), $t('cash'), $t('upi'), $t('card'), $t('app'), $t('credit'), $t('discounts'), $t('cashIn'), $t('cashOut'), '', $diffs === [] ? '' : $money(array_sum($diffs))]
                : ['=Total', '', $t('cash'), $t('cashIn'), $t('cashOut'), '', $diffs === [] ? '' : $money(array_sum($diffs)), ''];
            $pdf->table($columns, $rows);
        } else {
            $pdf->heading('Transactions ('.count($data['rows']).')');
            $rows = [];
            foreach ($data['rows'] as $r) {
                $rows[] = [$r['time'], $r['kindLabel'], $r['title'].($r['invoiceNo'] ? ' · Inv '.$r['invoiceNo'] : ''), (string) $r['detail'], (string) ($r['methodLabel'] ?? ''), $r['in'] > 0 ? $money($r['in']) : '', $r['out'] > 0 ? $money($r['out']) : '', $r['in'] <= 0 && $r['out'] <= 0 ? $money($r['amount']) : '', (string) ($r['by'] ?? '')];
            }
            $f = $s['filtered'];
            $rows[] = ['=Total', '', $f['count'].' entries', '', '', $money($f['in']), $money($f['out']), '', ''];
            $pdf->table([['Time', 1.1, 'l'], ['Type', 1, 'l'], ['Bill / entry', 2.3, 'l'], ['Details', 1.8, 'l'], ['Paid by', 1, 'l'], ['Money in', 0.95, 'r'], ['Money out', 0.95, 'r'], ['Other', 0.85, 'r'], ['Staff', 1.1, 'l']], $rows);
            $pdf->note('"Other" is a khata (udhaar) sale or a cancelled bill: no money changed hands.');
        }

        return $pdf->render();
    }

    /** @param array<string, mixed> $data */
    public function xlsx(Business $business, array $data, bool $full = true): string
    {
        $s = $data['summary'];
        $xlsx = new SimpleXlsx;

        $summary = [['Report', $business->name], ['Period', $this->periodLabel($data)]];
        if (($filter = trim($this->filterLabel($data), ' ·')) !== '') {
            $summary[] = ['Filter', $filter];
        }
        $summary[] = ['', ''];
        $pairs = $full ? [
            'Sales' => $s['sales'], 'Bills' => $s['orders'], 'Average bill' => $s['averageBill'], 'Discounts' => $s['discounts'], 'GST' => $s['tax'],
            'Cash' => $s['byMethod']['cash'], 'UPI' => $s['byMethod']['upi'], 'Card' => $s['byMethod']['card'], 'Paid in app' => $s['byMethod']['app'],
            'Other online' => $s['byMethod']['online'], 'Khata given (udhaar)' => $s['byMethod']['credit'], 'Khata received' => $s['khataReceived'],
            'Cash in (incl. khata cash)' => $s['cashIn'], 'Cash out' => $s['cashOut'], 'Net cash' => $s['netCash'],
            'Cancelled bills' => $s['cancelled']['orders'], 'Cancelled amount' => $s['cancelled']['amount'],
        ] : ['Cash sales' => $s['cashSales'], 'Cash in' => $s['cashIn'], 'Cash out' => $s['cashOut'], 'Net cash' => $s['netCash']];
        foreach ($pairs as $label => $value) {
            $summary[] = [$label, is_int($value) ? $value : (float) $value];
        }
        $xlsx->sheet('Summary', $summary, [28, 22]);

        $tx = [['Date', 'Time', 'Type', 'Bill / entry', 'Invoice', 'Details', 'Paid by', 'Money in', 'Money out', 'Amount', 'Bill total', 'Staff']];
        foreach ($data['rows'] as $r) {
            $tx[] = [$r['date'], $r['time'], $r['kindLabel'], $r['title'], $r['invoiceNo'], $r['detail'], $r['methodLabel'], (float) $r['in'], (float) $r['out'], (float) $r['amount'], $r['billTotal'] !== null ? (float) $r['billTotal'] : null, $r['by']];
        }
        $f = $s['filtered'];
        $tx[] = ['=Total', '', $f['count'].' entries', '', '', '', '', (float) $f['in'], (float) $f['out'], (float) $f['amount'], null, ''];
        $xlsx->sheet('Transactions', $tx, [12, 16, 15, 22, 14, 36, 15, 12, 12, 12, 12, 18]);

        $daily = $full
            ? [['Date', 'Bills', 'Sales', 'Cash', 'UPI', 'Card', 'Paid in app', 'Other online', 'Khata given', 'Discounts', 'GST', 'Cancelled', 'Cancelled amount', 'Opening cash', 'Cash in', 'Cash out', 'Counted cash', 'Difference', 'Closed by']]
            : [['Date', 'Opening cash', 'Cash sales', 'Cash in', 'Cash out', 'Counted cash', 'Difference', 'Closed by']];
        foreach ($data['days'] as $d) {
            $daily[] = $full
                ? [$d['date'], $d['orders'], (float) $d['sales'], (float) $d['cash'], (float) $d['upi'], (float) $d['card'], (float) $d['app'], (float) $d['online'], (float) $d['credit'], (float) $d['discounts'], (float) $d['tax'], $d['cancelled'], (float) $d['cancelledAmount'], (float) $d['opening'], (float) $d['cashIn'], (float) $d['cashOut'], $d['counted'], $d['difference'], $d['closedBy']]
                : [$d['date'], (float) $d['opening'], (float) $d['cash'], (float) $d['cashIn'], (float) $d['cashOut'], $d['counted'], $d['difference'], $d['closedBy']];
        }
        $xlsx->sheet('Daily', $daily, array_fill(0, count($daily[0]), 13));

        return $xlsx->render();
    }

    // ---- Helpers -------------------------------------------------------------

    /** @param array<string, mixed> $data */
    private function periodLabel(array $data): string
    {
        $from = Carbon::parse($data['from']);
        $to = Carbon::parse($data['to']);

        return $from->equalTo($to) ? $from->format('D, d M Y') : $from->format('d M Y').' to '.$to->format('d M Y');
    }

    /** @param array<string, mixed> $data */
    private function filterLabel(array $data): string
    {
        $f = $data['filters'] ?? [];
        $parts = [];
        if (($f['kind'] ?? 'all') !== 'all') {
            $parts[] = ['sales' => 'Bills paid', 'cash' => 'Cash drawer', 'cash_in' => 'Cash in', 'cash_out' => 'Cash out', 'khata' => 'Khata', 'cancelled' => 'Cancelled'][$f['kind']] ?? $f['kind'];
        }
        if (! empty($f['method'])) {
            $parts[] = self::METHOD_LABELS[$f['method']] ?? $f['method'];
        }
        if (! empty($f['staffName'])) {
            $parts[] = 'Staff: '.$f['staffName'];
        }

        return $parts === [] ? '' : ' · '.implode(', ', $parts);
    }

    private function orderDetail(Order $o): string
    {
        $service = $o->service_type instanceof ServiceType ? $o->service_type : ServiceType::tryFrom((string) $o->service_type);

        return collect([
            $o->diningTable?->label ? 'Table '.$o->tableName() : $service?->label(),
            $o->customer_label,
            $o->source === 'counter' ? null : 'App order',
        ])->filter()->join(' · ');
    }

    public static function money(float $v): string
    {
        $neg = $v < 0;
        $s = number_format(abs($v), fmod(abs($v), 1.0) > 0.001 ? 2 : 0);

        return ($neg ? '-' : '').'₹'.$s;
    }

    private static function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';

        return strlen($digits) >= 10 ? '('.substr($digits, -10, 2).'xxxxxx'.substr($digits, -2).')' : '';
    }
}
