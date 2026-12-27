<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Business;
use App\Models\CakeOrder;
use App\Models\CouponRedemption;
use App\Models\DayClosing;
use App\Models\HiddenReportEntry;
use App\Models\KhataEntry;
use App\Models\Order;
use App\Models\Product;
use App\Models\RawMaterial;
use App\Models\RawMaterialMovement;
use App\Models\ShopCustomer;
use App\Models\User;
use App\Support\SimpleXlsx;
use App\Support\TablePdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Ready reports to download (Excel or PDF), each for a stretch of days:
 * item-wise, category-wise, payment-wise, GST, discounts & cancels, staff,
 * tables, khata ageing, raw stock, coupons, cakes, customers and day close.
 *
 * Every report is: a title, summary figures, and one or more tables. Bills
 * hidden from Reports & history are never counted.
 */
class ReportPackService
{
    public const KINDS = [
        'items' => 'Item-wise sales',
        'categories' => 'Category-wise sales',
        'payments' => 'Payment-wise (day by day)',
        'gst' => 'GST summary',
        'discounts' => 'Discounts & cancelled items',
        'staff' => 'Staff-wise sales',
        'tables' => 'Table-wise sales',
        'khata' => 'Khata (udhaar) ageing',
        'stock' => 'Raw stock',
        'coupons' => 'Coupons used',
        'cakes' => 'Custom cakes',
        'customers' => 'Customers (WhatsApp OK)',
        'dayclose' => 'Cash day close',
    ];

    private const METHODS = ['cash' => 'Cash', 'upi' => 'UPI', 'card' => 'Card', 'credit' => 'Khata', 'app' => 'Listee Pay', 'online' => 'Online'];

    public function __construct(private readonly ReportHistoryService $history) {}

    /**
     * @return array{title: string, summary: array<string, string>, sections: list<array{name: string, columns: list<array{0: string, 1: float, 2: string}>, rows: list<list<string|int|float|null>>}>, note?: string}
     */
    public function build(Business $business, string $kind, string $from, string $to): array
    {
        return match ($kind) {
            'items' => $this->items($business, $from, $to),
            'categories' => $this->categories($business, $from, $to),
            'payments' => $this->payments($business, $from, $to),
            'gst' => $this->gst($business, $from, $to),
            'discounts' => $this->discounts($business, $from, $to),
            'staff' => $this->staff($business, $from, $to),
            'tables' => $this->tables($business, $from, $to),
            'khata' => $this->khata($business),
            'stock' => $this->stock($business, $from, $to),
            'coupons' => $this->coupons($business, $from, $to),
            'cakes' => $this->cakes($business, $from, $to),
            'customers' => $this->customers($business, $from, $to),
            default => $this->dayClose($business, $from, $to),
        };
    }

    // ── Sources ─────────────────────────────────────────────────────────

    /** Paid bills in the period, hidden ones left out. @return Collection<int, Order> */
    private function paid(Business $business, string $from, string $to, array $with = []): Collection
    {
        [$start] = $business->businessDayWindow($from);
        [, $end] = $business->businessDayWindow($to);

        return $this->visible($business, $business->orders()
            ->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Completed->value])
            ->where('paid_at', '>=', $start)->where('paid_at', '<', $end)
            ->with($with)->get());
    }

    /** @param Collection<int, Order> $orders @return Collection<int, Order> */
    private function visible(Business $business, Collection $orders): Collection
    {
        $hidden = array_flip(HiddenReportEntry::where('business_id', $business->id)
            ->where('entry_type', HiddenReportEntry::ORDER)->pluck('entry_id')->all());

        return $orders->filter(fn (Order $o) => ! isset($hidden[$o->id]))->values();
    }

    private function m(float $v): string
    {
        return ReportHistoryService::money($v);
    }

    private function sales(Order $o): float
    {
        return (float) $o->total;
    }

    // ── Reports ─────────────────────────────────────────────────────────

    private function items(Business $business, string $from, string $to): array
    {
        $orders = $this->paid($business, $from, $to, ['items']);
        $rows = [];
        foreach ($orders as $o) {
            foreach ($o->items as $i) {
                $size = is_string($i->options['variant'] ?? null) ? $i->options['variant'] : null;
                $key = $i->name.($size ? ' ('.$size.')' : '');
                $rows[$key] ??= ['qty' => 0, 'amount' => 0.0, 'bills' => []];
                $rows[$key]['qty'] += (int) $i->quantity;
                $rows[$key]['amount'] += (float) $i->unit_price * (int) $i->quantity;
                $rows[$key]['bills'][$o->id] = true;
            }
        }
        uasort($rows, fn ($a, $b) => $b['amount'] <=> $a['amount']);
        $total = array_sum(array_column($rows, 'amount'));
        $qty = array_sum(array_column($rows, 'qty'));
        $out = [];
        foreach ($rows as $name => $r) {
            $out[] = [(string) $name, $r['qty'], count($r['bills']), round($r['amount'], 2), $total > 0 ? round($r['amount'] / $total * 100, 1) : 0];
        }
        $out[] = ['=Total', $qty, $orders->count(), round($total, 2), 100];

        return [
            'title' => self::KINDS['items'],
            'summary' => ['Items sold' => (string) $qty, 'Different items' => (string) count($rows), 'Item sales' => $this->m($total), 'Bills' => (string) $orders->count()],
            'sections' => [[
                'name' => 'Items',
                'columns' => [['Item', 5, 'l'], ['Qty', 1.2, 'r'], ['Bills', 1.2, 'r'], ['Amount', 1.8, 'r'], ['Share %', 1.3, 'r']],
                'rows' => $out,
            ]],
            'note' => 'Amount is item price × quantity, before bill discounts and tax.',
        ];
    }

    private function categories(Business $business, string $from, string $to): array
    {
        $orders = $this->paid($business, $from, $to, ['items']);
        $productIds = $orders->flatMap(fn ($o) => $o->items->pluck('product_id'))->filter()->unique();
        $catOf = Product::whereIn('id', $productIds)->with('category:id,name')->get()
            ->mapWithKeys(fn (Product $p) => [$p->id => $p->category?->name ?? 'Other']);
        $rows = [];
        foreach ($orders as $o) {
            foreach ($o->items as $i) {
                $cat = $i->combo_id ? 'Combos' : ($catOf[$i->product_id] ?? 'Other');
                $rows[$cat] ??= ['qty' => 0, 'amount' => 0.0];
                $rows[$cat]['qty'] += (int) $i->quantity;
                $rows[$cat]['amount'] += (float) $i->unit_price * (int) $i->quantity;
            }
        }
        uasort($rows, fn ($a, $b) => $b['amount'] <=> $a['amount']);
        $total = array_sum(array_column($rows, 'amount'));
        $out = [];
        foreach ($rows as $name => $r) {
            $out[] = [(string) $name, $r['qty'], round($r['amount'], 2), $total > 0 ? round($r['amount'] / $total * 100, 1) : 0];
        }
        $out[] = ['=Total', array_sum(array_column($rows, 'qty')), round($total, 2), 100];

        return [
            'title' => self::KINDS['categories'],
            'summary' => ['Categories' => (string) count($rows), 'Item sales' => $this->m($total)],
            'sections' => [['name' => 'Categories', 'columns' => [['Category', 5, 'l'], ['Qty', 1.5, 'r'], ['Amount', 2, 'r'], ['Share %', 1.5, 'r']], 'rows' => $out]],
        ];
    }

    private function payments(Business $business, string $from, string $to): array
    {
        $data = $this->history->build($business, $from, $to, ['kind' => 'all']);
        $methods = array_keys(self::METHODS);
        $days = [];
        foreach ($data['rows'] as $r) {
            if (! in_array($r['kind'], ['sale', 'khata'], true) || $r['method'] === null) {
                continue;
            }
            $days[$r['date']] ??= array_fill_keys($methods, 0.0);
            $days[$r['date']][$r['method']] = ($days[$r['date']][$r['method']] ?? 0) + (float) $r['amount'];
        }
        ksort($days);
        $used = array_values(array_filter($methods, fn ($k) => array_sum(array_column($days, $k)) > 0)) ?: ['cash'];
        $rows = [];
        $sum = array_fill_keys($used, 0.0);
        foreach ($days as $date => $by) {
            $line = [Carbon::parse($date)->format('d M Y, D')];
            foreach ($used as $k) {
                $line[] = round($by[$k], 2);
                $sum[$k] += $by[$k];
            }
            $line[] = round(array_sum(array_intersect_key($by, array_flip($used))), 2);
            $rows[] = $line;
        }
        $rows[] = array_merge(['=Total'], array_map(fn ($v) => round($v, 2), array_values($sum)), [round(array_sum($sum), 2)]);
        $cols = [['Date', 3, 'l']];
        foreach ($used as $k) {
            $cols[] = [self::METHODS[$k], 1.6, 'r'];
        }
        $cols[] = ['Total', 1.8, 'r'];
        $summary = [];
        foreach ($used as $k) {
            $summary[self::METHODS[$k]] = $this->m($sum[$k]);
        }

        return [
            'title' => self::KINDS['payments'],
            'summary' => $summary,
            'sections' => [['name' => 'By day', 'columns' => $cols, 'rows' => $rows]],
            'note' => 'Bills and khata money received, split by how it was paid. Khata = sold on udhaar (no money yet).',
        ];
    }

    /**
     * GST on the paid bills between two business days (both counted).
     *
     * @return array{taxable: float, cgst: float, sgst: float, bills: int}
     */
    public function gstTotals(Business $business, string $from, string $to): array
    {
        return $this->taxTotals($this->paid($business, $from, $to));
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array{taxable: float, cgst: float, sgst: float, bills: int}
     */
    private function taxTotals(Collection $orders): array
    {
        $taxed = $orders->filter(fn ($o) => (float) $o->cgst + (float) $o->sgst > 0);

        return [
            'taxable' => round((float) $taxed->sum('taxable_amount'), 2),
            'cgst' => round((float) $taxed->sum('cgst'), 2),
            'sgst' => round((float) $taxed->sum('sgst'), 2),
            'bills' => $taxed->count(),
        ];
    }

    private function gst(Business $business, string $from, string $to): array
    {
        $orders = $this->paid($business, $from, $to, ['items']);
        $rates = [];
        foreach ($orders as $o) {
            if ((float) $o->cgst + (float) $o->sgst <= 0) {
                continue;
            }
            foreach ($o->items as $i) {
                $rate = (string) (float) ($i->tax_rate ?? 0);
                $rates[$rate] ??= ['taxable' => 0.0, 'tax' => 0.0, 'qty' => 0];
                $rates[$rate]['taxable'] += (float) ($i->taxable_value ?? 0);
                $rates[$rate]['tax'] += (float) ($i->tax_amount ?? 0);
                $rates[$rate]['qty'] += (int) $i->quantity;
            }
        }
        ksort($rates, SORT_NUMERIC);
        $rows = [];
        foreach ($rates as $rate => $r) {
            $rows[] = [$rate.'%', $r['qty'], round($r['taxable'], 2), round($r['tax'] / 2, 2), round($r['tax'] / 2, 2), round($r['taxable'] + $r['tax'], 2)];
        }
        $taxed = $orders->filter(fn ($o) => (float) $o->cgst + (float) $o->sgst > 0);
        ['taxable' => $taxable, 'cgst' => $cgst, 'sgst' => $sgst] = $this->taxTotals($orders);
        $rows[] = ['=Total (bills)', '', $taxable, $cgst, $sgst, round($taxable + $cgst + $sgst, 2)];

        $bills = $taxed->sortBy('paid_at')->map(fn (Order $o) => [
            (string) ($o->invoice_no ?: '#'.$o->token),
            Carbon::parse($o->paid_at)->timezone(config('app.business_timezone', 'Asia/Kolkata'))->format('d M Y'),
            round((float) $o->taxable_amount, 2),
            round((float) $o->cgst, 2),
            round((float) $o->sgst, 2),
            round((float) $o->total, 2),
        ])->values()->all();

        return [
            'title' => self::KINDS['gst'],
            'summary' => ['Taxable value' => $this->m($taxable), 'CGST' => $this->m($cgst), 'SGST' => $this->m($sgst), 'Bills with GST' => (string) $taxed->count()],
            'sections' => [
                ['name' => 'By rate', 'columns' => [['GST rate', 1.5, 'l'], ['Qty', 1, 'r'], ['Taxable', 2, 'r'], ['CGST', 1.6, 'r'], ['SGST', 1.6, 'r'], ['Total', 2, 'r']], 'rows' => $rows],
                ['name' => 'Bills', 'columns' => [['Invoice', 2.4, 'l'], ['Date', 2, 'l'], ['Taxable', 2, 'r'], ['CGST', 1.6, 'r'], ['SGST', 1.6, 'r'], ['Bill total', 2, 'r']], 'rows' => $bills],
            ],
            'note' => 'For your accountant. Check with them before filing GSTR-1 / GSTR-3B.',
        ];
    }

    private function discounts(Business $business, string $from, string $to): array
    {
        [$start] = $business->businessDayWindow($from);
        [, $end] = $business->businessDayWindow($to);
        $zone = config('app.business_timezone', 'Asia/Kolkata');
        $orders = $this->paid($business, $from, $to);
        $names = User::whereIn('id', $orders->pluck('discount_by')->merge($orders->pluck('created_by'))->filter()->unique())->pluck('name', 'id');

        $disc = [];
        $sum = ['manual' => 0.0, 'coupon' => 0.0, 'coins' => 0.0];
        foreach ($orders->sortBy('paid_at') as $o) {
            $manual = (float) $o->manual_discount + (float) $o->bill_discount;
            $coupon = (float) $o->coupon_discount;
            $coins = (float) $o->coin_discount;
            if ($manual + $coupon + $coins <= 0) {
                continue;
            }
            $sum['manual'] += $manual;
            $sum['coupon'] += $coupon;
            $sum['coins'] += $coins;
            $disc[] = [
                Carbon::parse($o->paid_at)->timezone($zone)->format('d M, H:i'),
                '#'.$o->token,
                round($manual, 2),
                round($coupon, 2),
                round($coins, 2),
                (string) ($o->discount_reason ?? ''),
                (string) ($names[$o->discount_by ?? $o->created_by] ?? ''),
            ];
        }
        $disc[] = ['=Total', '', round($sum['manual'], 2), round($sum['coupon'], 2), round($sum['coins'], 2), '', ''];

        // Items taken off after the kitchen had them, and whole bills cancelled.
        $withCancels = $this->visible($business, $business->orders()
            ->where(fn ($q) => $q->whereNotNull('cancelled_items')->orWhere('status', OrderStatus::Cancelled->value))
            ->whereNull('merged_into_id')
            ->where(fn ($q) => $q->whereBetween('cancelled_at', [$start, $end])->orWhereBetween('updated_at', [$start, $end]))
            ->get());
        $cancelNames = User::whereIn('id', $withCancels->pluck('cancelled_by')->filter()->unique())->pluck('name', 'id');
        $cancels = [];
        $cancelValue = 0.0;
        foreach ($withCancels as $o) {
            if ($o->status === OrderStatus::Cancelled && $o->cancelled_at !== null && $o->cancelled_at >= $start && $o->cancelled_at < $end) {
                $cancelValue += (float) $o->total;
                $cancels[] = [Carbon::parse($o->cancelled_at)->timezone($zone)->format('d M, H:i'), '#'.$o->token, 'Whole bill', 1, round((float) $o->total, 2), (string) ($o->cancel_reason ?? ''), (string) ($cancelNames[$o->cancelled_by] ?? '')];
            }
            foreach ($o->cancelled_items ?? [] as $c) {
                $at = isset($c['at']) ? Carbon::parse($c['at']) : null;
                if ($at === null || $at < $start || $at >= $end) {
                    continue;
                }
                $value = (float) ($c['unitPrice'] ?? 0) * (int) ($c['quantity'] ?? 0);
                $cancelValue += $value;
                $cancels[] = [$at->timezone($zone)->format('d M, H:i'), '#'.$o->token, (string) ($c['name'] ?? ''), (int) ($c['quantity'] ?? 0), round($value, 2), (string) ($c['reason'] ?? ''), (string) ($c['by'] ?? '')];
            }
        }
        usort($cancels, fn ($a, $b) => strcmp($a[0], $b[0]));
        $cancels[] = ['=Total', '', '', '', round($cancelValue, 2), '', ''];

        return [
            'title' => self::KINDS['discounts'],
            'summary' => ['Discount given' => $this->m($sum['manual']), 'Coupons' => $this->m($sum['coupon']), 'Coins' => $this->m($sum['coins']), 'Cancelled value' => $this->m($cancelValue)],
            'sections' => [
                ['name' => 'Discounts', 'columns' => [['When', 1.8, 'l'], ['Bill', 1.1, 'l'], ['Discount', 1.4, 'r'], ['Coupon', 1.3, 'r'], ['Coins', 1.1, 'r'], ['Reason', 2.6, 'l'], ['By', 1.8, 'l']], 'rows' => $disc],
                ['name' => 'Cancelled', 'columns' => [['When', 1.8, 'l'], ['Bill', 1.1, 'l'], ['Item', 2.6, 'l'], ['Qty', 0.8, 'r'], ['Value', 1.4, 'r'], ['Reason', 2.4, 'l'], ['By', 1.6, 'l']], 'rows' => $cancels],
            ],
        ];
    }

    private function staff(Business $business, string $from, string $to): array
    {
        $orders = $this->paid($business, $from, $to);
        $by = [];
        foreach ($orders as $o) {
            $id = $o->created_by ?? 0;
            $by[$id] ??= ['bills' => 0, 'sales' => 0.0, 'discount' => 0.0];
            $by[$id]['bills']++;
            $by[$id]['sales'] += $this->sales($o);
            $by[$id]['discount'] += (float) $o->manual_discount + (float) $o->bill_discount;
        }
        $names = User::whereIn('id', array_keys($by))->pluck('name', 'id');
        uasort($by, fn ($a, $b) => $b['sales'] <=> $a['sales']);
        $rows = [];
        foreach ($by as $id => $r) {
            $rows[] = [(string) ($names[$id] ?? 'Online / app'), $r['bills'], round($r['sales'], 2), $r['bills'] ? round($r['sales'] / $r['bills'], 2) : 0, round($r['discount'], 2)];
        }
        $rows[] = ['=Total', $orders->count(), round((float) $orders->sum('total'), 2), $orders->count() ? round((float) $orders->sum('total') / $orders->count(), 2) : 0, round(array_sum(array_column($by, 'discount')), 2)];

        return [
            'title' => self::KINDS['staff'],
            'summary' => ['People' => (string) count($by), 'Sales' => $this->m((float) $orders->sum('total'))],
            'sections' => [['name' => 'Staff', 'columns' => [['Made by', 4, 'l'], ['Bills', 1.2, 'r'], ['Sales', 2, 'r'], ['Avg bill', 1.8, 'r'], ['Discount', 1.8, 'r']], 'rows' => $rows]],
            'note' => 'Counted by who made the bill.',
        ];
    }

    private function tables(Business $business, string $from, string $to): array
    {
        $orders = $this->paid($business, $from, $to, ['diningTable:id,label']);
        $by = [];
        foreach ($orders as $o) {
            $label = $o->diningTable?->label ?? $o->serviceLabel();
            $by[$label] ??= ['bills' => 0, 'sales' => 0.0];
            $by[$label]['bills']++;
            $by[$label]['sales'] += $this->sales($o);
        }
        uasort($by, fn ($a, $b) => $b['sales'] <=> $a['sales']);
        $rows = [];
        foreach ($by as $label => $r) {
            $rows[] = [(string) $label, $r['bills'], round($r['sales'], 2), round($r['sales'] / max(1, $r['bills']), 2)];
        }
        $rows[] = ['=Total', $orders->count(), round((float) $orders->sum('total'), 2), round((float) $orders->sum('total') / max(1, $orders->count()), 2)];

        return [
            'title' => self::KINDS['tables'],
            'summary' => ['Tables & counters' => (string) count($by), 'Sales' => $this->m((float) $orders->sum('total'))],
            'sections' => [['name' => 'Tables', 'columns' => [['Table / type', 4, 'l'], ['Bills', 1.5, 'r'], ['Sales', 2, 'r'], ['Avg bill', 2, 'r']], 'rows' => $rows]],
        ];
    }

    private function khata(Business $business): array
    {
        $today = Carbon::parse($business->businessDateOf());
        $entries = KhataEntry::where('business_id', $business->id)->orderBy('id')->get(['phone', 'name', 'type', 'amount', 'created_at']);
        $rows = [];
        $buckets = ['0-30' => 0.0, '31-60' => 0.0, '61-90' => 0.0, '90+' => 0.0];
        foreach ($entries->groupBy('phone') as $phone => $list) {
            $paid = (float) $list->where('type', KhataEntry::PAYMENT)->sum('amount');
            $given = (float) $list->where('type', KhataEntry::CREDIT)->sum('amount');
            $balance = round($given - $paid, 2);
            if ($balance <= 0) {
                continue;
            }
            // Payments clear the oldest udhaar first; what is left is how old.
            $left = $paid;
            $oldest = null;
            foreach ($list->where('type', KhataEntry::CREDIT) as $c) {
                if ($left >= (float) $c->amount) {
                    $left -= (float) $c->amount;

                    continue;
                }
                $oldest = Carbon::parse($c->created_at);
                break;
            }
            $days = $oldest ? (int) $oldest->startOfDay()->diffInDays($today) : 0;
            $bucket = $days <= 30 ? '0-30' : ($days <= 60 ? '31-60' : ($days <= 90 ? '61-90' : '90+'));
            $buckets[$bucket] += $balance;
            $last = $list->last();
            $rows[] = [
                (string) ($list->whereNotNull('name')->last()?->name ?? ''),
                (string) $phone,
                round($given, 2),
                round($paid, 2),
                $balance,
                $oldest?->format('d M Y') ?? '',
                $days,
                Carbon::parse($last->created_at)->format('d M Y'),
            ];
        }
        usort($rows, fn ($a, $b) => $b[6] <=> $a[6] ?: $b[4] <=> $a[4]);
        $total = array_sum($buckets);
        $rows[] = ['=Total', '', '', '', round($total, 2), '', '', ''];

        return [
            'title' => self::KINDS['khata'],
            'summary' => ['Total due' => $this->m($total), '0-30 days' => $this->m($buckets['0-30']), '31-60 days' => $this->m($buckets['31-60']), 'Over 60 days' => $this->m($buckets['61-90'] + $buckets['90+'])],
            'sections' => [['name' => 'Who owes', 'columns' => [['Name', 2.4, 'l'], ['Mobile', 2, 'l'], ['Given', 1.5, 'r'], ['Paid', 1.5, 'r'], ['Due', 1.5, 'r'], ['Oldest due', 1.8, 'l'], ['Days', 0.9, 'r'], ['Last entry', 1.8, 'l']], 'rows' => $rows]],
            'note' => 'As of today, whatever dates you picked. Oldest unpaid udhaar first.',
        ];
    }

    private function stock(Business $business, string $from, string $to): array
    {
        [$start] = $business->businessDayWindow($from);
        [, $end] = $business->businessDayWindow($to);
        $moves = RawMaterialMovement::where('business_id', $business->id)->where('created_at', '>=', $start)->orderBy('id')->get();
        $rows = [];
        $value = 0.0;
        $bought = 0.0;
        foreach (RawMaterial::where('business_id', $business->id)->orderBy('name')->get() as $m) {
            $all = $moves->where('raw_material_id', $m->id);
            $in = $all->filter(fn ($x) => $x->created_at < $end);
            $after = $all->filter(fn ($x) => $x->created_at >= $end);
            // Stock at the end of the period: today's stock minus what moved after.
            $closing = round((float) $m->stock_qty - (float) $after->sum('quantity'), 4);
            $opening = round($closing - (float) $in->sum('quantity'), 4);
            $q = fn (string $t) => round((float) $in->where('type', $t)->sum('quantity'), 4);
            $purchased = $q('purchase');
            $spent = round((float) $in->where('type', 'purchase')->sum('amount'), 2);
            $used = round(-($q('sale') + $q('return')), 4);
            $wasted = round(-$q('wastage'), 4);
            $adjusted = round($q('adjust') + $q('opening'), 4);
            $cost = $m->cost_per_unit !== null ? (float) $m->cost_per_unit : null;
            $worth = $cost !== null ? round(max(0, $closing) * $cost, 2) : null;
            $value += $worth ?? 0;
            $bought += $spent;
            $rows[] = [$m->name, $m->unit, $opening, $purchased, $spent, $used, $wasted, $adjusted, $closing, $worth];
        }
        $rows[] = ['=Total', '', '', '', round($bought, 2), '', '', '', '', round($value, 2)];

        return [
            'title' => self::KINDS['stock'],
            'summary' => ['Items' => (string) (count($rows) - 1), 'Bought' => $this->m($bought), 'Closing value' => $this->m($value)],
            'sections' => [['name' => 'Raw stock', 'columns' => [['Item', 2.4, 'l'], ['Unit', 0.8, 'l'], ['Opening', 1.2, 'r'], ['Bought', 1.1, 'r'], ['Bought ₹', 1.3, 'r'], ['Used', 1.1, 'r'], ['Wasted', 1.1, 'r'], ['Adjusted', 1.1, 'r'], ['Closing', 1.2, 'r'], ['Value ₹', 1.3, 'r']], 'rows' => $rows]],
            'note' => 'Used = taken by bills. Value = closing stock × cost per unit (blank when no cost is set).',
        ];
    }

    private function coupons(Business $business, string $from, string $to): array
    {
        $orders = $this->paid($business, $from, $to)->keyBy('id');
        $zone = config('app.business_timezone', 'Asia/Kolkata');
        $used = CouponRedemption::whereIn('order_id', $orders->keys())->with('coupon:id,code,title,kind')->get();
        $rows = $used->sortBy(fn ($r) => $orders[$r->order_id]->paid_at)->map(fn ($r) => [
            Carbon::parse($orders[$r->order_id]->paid_at)->timezone($zone)->format('d M Y, H:i'),
            (string) ($r->coupon?->code ?? ''),
            (string) ($r->coupon?->title ?? ''),
            '#'.$orders[$r->order_id]->token,
            round((float) $orders[$r->order_id]->total, 2),
            round((float) $r->amount, 2),
        ])->values()->all();
        $byCode = $used->groupBy(fn ($r) => (string) ($r->coupon?->title ?? $r->coupon?->code ?? '—'))
            ->map(fn ($g, $t) => [(string) $t, $g->count(), round((float) $g->sum('amount'), 2), round((float) $g->sum(fn ($r) => (float) $orders[$r->order_id]->total), 2)])
            ->sortByDesc(fn ($r) => $r[1])->values()->all();
        $rows[] = ['=Total', '', '', (string) $used->count(), round((float) $used->sum(fn ($r) => (float) $orders[$r->order_id]->total), 2), round((float) $used->sum('amount'), 2)];

        return [
            'title' => self::KINDS['coupons'],
            'summary' => ['Coupons used' => (string) $used->count(), 'Discount given' => $this->m((float) $used->sum('amount')), 'Sales with coupons' => $this->m((float) $used->sum(fn ($r) => (float) $orders[$r->order_id]->total))],
            'sections' => [
                ['name' => 'By coupon', 'columns' => [['Coupon', 4, 'l'], ['Used', 1.2, 'r'], ['Discount', 1.8, 'r'], ['Bill sales', 1.8, 'r']], 'rows' => $byCode],
                ['name' => 'Every use', 'columns' => [['When', 2.2, 'l'], ['Code', 1.8, 'l'], ['Coupon', 3, 'l'], ['Bill', 1, 'l'], ['Bill total', 1.6, 'r'], ['Discount', 1.5, 'r']], 'rows' => $rows],
            ],
        ];
    }

    private function cakes(Business $business, string $from, string $to): array
    {
        $cakes = CakeOrder::where('business_id', $business->id)
            ->whereDate('due_date', '>=', $from)->whereDate('due_date', '<=', $to)
            ->orderBy('due_date')->get();
        $rows = [];
        $sum = ['total' => 0.0, 'advance' => 0.0, 'balance' => 0.0];
        foreach ($cakes as $c) {
            $booked = in_array($c->status, CakeOrder::BOOKED, true);
            $advance = $c->advance_status === 'paid' ? (float) $c->advance_amount : 0.0;
            $balance = $booked ? $c->balance() : 0.0;
            if ($booked) {
                $sum['total'] += $c->total();
                $sum['advance'] += $advance;
                $sum['balance'] += $balance;
            }
            $rows[] = [
                '#'.$c->number,
                Carbon::parse($c->due_date)->format('d M Y').($c->slot ? ' '.$c->slot : ''),
                (string) $c->name,
                trim(($c->weight ? $c->weight.' ' : '').($c->flavour ?? '')),
                ucfirst((string) $c->status),
                round($c->total(), 2),
                round($advance, 2),
                round($balance, 2),
            ];
        }
        $rows[] = ['=Total (booked)', '', '', '', '', round($sum['total'], 2), round($sum['advance'], 2), round($sum['balance'], 2)];

        return [
            'title' => self::KINDS['cakes'],
            'summary' => ['Cakes' => (string) $cakes->count(), 'Cake value' => $this->m($sum['total']), 'Advance got' => $this->m($sum['advance']), 'Balance to get' => $this->m($sum['balance'])],
            'sections' => [['name' => 'Cakes', 'columns' => [['No.', 1, 'l'], ['Due', 2, 'l'], ['Customer', 2.2, 'l'], ['Cake', 2.2, 'l'], ['Status', 1.4, 'l'], ['Price', 1.3, 'r'], ['Advance', 1.3, 'r'], ['Balance', 1.3, 'r']], 'rows' => $rows]],
            'note' => 'By due date. Declined or cancelled cakes are listed but not added up.',
        ];
    }

    private function customers(Business $business, string $from, string $to): array
    {
        [$start] = $business->businessDayWindow($from);
        [, $end] = $business->businessDayWindow($to);
        $list = ShopCustomer::where('business_id', $business->id)->where('whatsapp_ok', true)
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->orderBy('name')->get();
        $rows = $list->map(fn (ShopCustomer $c) => [
            (string) ($c->name ?? ''),
            (string) $c->phone,
            (string) ($c->city ?? ''),
            (string) ($c->source ?? ''),
            Carbon::parse($c->created_at)->format('d M Y'),
        ])->all();

        return [
            'title' => self::KINDS['customers'],
            'summary' => ['Customers' => (string) $list->count()],
            'sections' => [['name' => 'Customers', 'columns' => [['Name', 3, 'l'], ['Mobile', 2, 'l'], ['City', 2, 'l'], ['From', 1.6, 'l'], ['Added', 1.6, 'l']], 'rows' => $rows]],
            'note' => 'Only customers who said yes to WhatsApp messages, added in these dates. Keep this list private.',
        ];
    }

    private function dayClose(Business $business, string $from, string $to): array
    {
        $days = DayClosing::where('business_id', $business->id)
            ->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
            ->with('closer:id,name')->orderBy('business_date')->get();
        $rows = $days->map(fn (DayClosing $d) => [
            Carbon::parse($d->business_date)->format('d M Y, D'),
            round((float) $d->opening_cash, 2),
            round((float) $d->expected_cash, 2),
            round((float) $d->counted_cash, 2),
            round((float) $d->difference, 2),
            round((float) $d->total_sales, 2),
            (int) $d->orders_count,
            (string) ($d->closer?->name ?? ''),
        ])->all();
        $short = (float) $days->sum(fn ($d) => min(0, (float) $d->difference));
        $rows[] = ['=Total', '', '', '', round((float) $days->sum('difference'), 2), round((float) $days->sum('total_sales'), 2), (int) $days->sum('orders_count'), ''];

        return [
            'title' => self::KINDS['dayclose'],
            'summary' => ['Days closed' => (string) $days->count(), 'Sales' => $this->m((float) $days->sum('total_sales')), 'Cash short' => $this->m(abs($short))],
            'sections' => [['name' => 'Day close', 'columns' => [['Day', 2.4, 'l'], ['Opening', 1.4, 'r'], ['Expected', 1.4, 'r'], ['Counted', 1.4, 'r'], ['Diff.', 1.2, 'r'], ['Sales', 1.5, 'r'], ['Bills', 0.9, 'r'], ['Closed by', 1.8, 'l']], 'rows' => $rows]],
        ];
    }

    // ── Files ───────────────────────────────────────────────────────────

    public function xlsx(Business $business, array $report, string $period): string
    {
        $x = new SimpleXlsx;
        $info = [[$business->name.' · '.$report['title']], [$period]];
        foreach ($report['summary'] as $k => $v) {
            $info[] = [$k, $v];
        }
        if (! empty($report['note'])) {
            $info[] = [$report['note']];
        }
        foreach ($report['sections'] as $s) {
            $head = array_map(fn ($c) => $c[0], $s['columns']);
            $widths = array_map(fn ($c) => max(10, (int) round($c[1] * 9)), $s['columns']);
            $x->sheet($s['name'], array_merge([$head], $s['rows']), $widths);
        }

        return $x->sheet('About', $info, [40, 24])->render();
    }

    public function pdf(Business $business, array $report, string $period): string
    {
        $pdf = new TablePdf($business->name.' · '.$report['title'], $period);
        if ($report['summary'] !== []) {
            $pdf->summary($report['summary']);
        }
        $many = count($report['sections']) > 1;
        foreach ($report['sections'] as $s) {
            if ($many) {
                $pdf->heading($s['name']);
            }
            $pdf->table($s['columns'], array_map(
                fn ($row) => array_map(fn ($v) => is_float($v) ? number_format($v, fmod(abs($v), 1.0) > 0.0001 ? 2 : 0) : (string) $v, $row),
                $s['rows'],
            ));
        }
        if (! empty($report['note'])) {
            $pdf->note($report['note']);
        }

        return $pdf->render();
    }
}
