<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Business;
use App\Models\Combo;
use App\Models\Order;
use App\Models\Product;
use App\Models\RawMaterial;
use App\Models\RawMaterialMovement;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Raw material stock. Each order line remembers what one unit of it uses
 * (from the dish's recipe, for the size ordered), so the order takes exactly
 * that off the stock, an edit takes or gives back the difference, and a
 * cancellation puts back what it took. Sales are never refused for raw
 * stock — kitchens run on rough counts — but the owner hears when an item
 * falls to its alert level.
 *
 * The order methods must run inside the caller's transaction (they lock rows).
 */
class RawStockService
{
    /** How many of the family's smallest unit one unit is. */
    private const FACTOR = ['kg' => 1000, 'g' => 1, 'l' => 1000, 'ml' => 1, 'pcs' => 1, 'pack' => 1];

    /** Units that convert into one another. */
    private const FAMILY = ['kg' => 'mass', 'g' => 'mass', 'l' => 'volume', 'ml' => 'volume', 'pcs' => 'pcs', 'pack' => 'pack'];

    /** Shops that have raw materials at all, looked up once a request. @var array<int, bool> */
    private array $enabled = [];

    public function __construct(private readonly OwnerAlertService $alerts) {}

    /** The units a quantity of a material kept in [unit] may be entered in. @return list<string> */
    public static function unitsFor(string $unit): array
    {
        $family = self::FAMILY[$unit] ?? null;

        return array_values(array_keys(array_filter(self::FAMILY, fn ($f) => $f === $family)));
    }

    /**
     * [qty] in [from] as the material's unit [to].
     *
     * @throws ValidationException when the units don't convert (kg ↔ pcs)
     */
    public static function convert(float $qty, string $from, string $to, string $field = 'unit'): float
    {
        if (! isset(self::FAMILY[$from], self::FAMILY[$to]) || self::FAMILY[$from] !== self::FAMILY[$to]) {
            throw ValidationException::withMessages([$field => ["This item is counted in {$to}; enter it in ".implode(' or ', self::unitsFor($to)).'.']]);
        }

        return round($qty * self::FACTOR[$from] / self::FACTOR[$to], 4);
    }

    public function enabledFor(Business $business): bool
    {
        return $this->enabled[$business->id] ??= RawMaterial::where('business_id', $business->id)->exists();
    }

    /**
     * What one plate of [product] in size [variantId] uses: the size's own
     * recipe when it has one, else the dish's. Check enabledFor() first to
     * skip the lookup at shops without raw stock.
     *
     * @return array<int, float> raw material id => quantity
     */
    public function perUnit(Product $product, ?string $variantId = null): array
    {
        $items = $product->recipeItems;
        $own = $variantId !== null ? $items->where('variant_id', $variantId) : collect();
        $use = $own->isNotEmpty() ? $own : $items->whereNull('variant_id');

        $per = [];
        foreach ($use as $item) {
            $per[$item->raw_material_id] = round(($per[$item->raw_material_id] ?? 0) + $item->quantity, 4);
        }

        return $per;
    }

    /** What one combo uses: each dish's own recipe times how many it holds. @return array<int, float> */
    public function perUnitOfCombo(Combo $combo): array
    {
        $per = [];
        foreach ($combo->items()->with('product.recipeItems')->get() as $comboItem) {
            if ($comboItem->product === null) {
                continue;
            }
            foreach ($this->perUnit($comboItem->product, $comboItem->variant_id) as $id => $qty) {
                $per[$id] = round(($per[$id] ?? 0) + $qty * max(1, (int) $comboItem->quantity), 4);
            }
        }

        return $per;
    }

    /** Take what a new order's lines use. */
    public function takeForOrder(Order $order): void
    {
        $needs = [];
        foreach ($order->items as $line) {
            foreach ($line->raw_per_unit ?? [] as $id => $qty) {
                $needs[(int) $id] = ($needs[(int) $id] ?? 0) + (float) $qty * (int) $line->quantity;
            }
        }
        $this->adjustForOrder($order, $needs, []);
    }

    /**
     * An edited order: take [needs] more, give back up to [back] of what it
     * holds.
     *
     * @param  array<int, float>  $needs
     * @param  array<int, float>  $back
     */
    public function adjustForOrder(Order $order, array $needs, array $back): void
    {
        $needs = array_filter($needs, fn ($q) => $q > 0);
        $back = array_filter($back, fn ($q) => $q > 0);
        if ($needs === [] && $back === []) {
            return;
        }

        $held = [];
        foreach ($order->raw_deducted ?? [] as $id => $qty) {
            $held[(int) $id] = (float) $qty;
        }
        $deltas = [];
        foreach ($needs as $id => $qty) {
            $deltas[$id] = ($deltas[$id] ?? 0) - $qty;
        }
        foreach ($back as $id => $qty) {
            $qty = min($qty, $held[$id] ?? 0);
            if ($qty > 0) {
                $deltas[$id] = ($deltas[$id] ?? 0) + $qty;
            }
        }

        foreach ($this->apply($order->business, $deltas, null, $order) as $id => $delta) {
            $held[$id] = round(($held[$id] ?? 0) - $delta, 4);
        }
        $held = array_filter($held, fn ($q) => $q > 0);
        $order->forceFill(['raw_deducted' => $held === [] ? null : $held])->save();
    }

    /** Put back what a cancelled order took. Safe to call twice. */
    public function restore(Order $order): void
    {
        $held = $order->raw_deducted ?? [];
        if ($held === []) {
            return;
        }
        $deltas = [];
        foreach ($held as $id => $qty) {
            $deltas[(int) $id] = (float) $qty;
        }
        $this->apply($order->business, $deltas, null, $order);
        $order->forceFill(['raw_deducted' => null])->save();
    }

    /**
     * Change stock by [deltas] (+ in, - out) and write the ledger. Materials
     * deleted since are skipped.
     *
     * @param  array<int, float>  $deltas
     * @return array<int, float> what was applied
     */
    private function apply(Business $business, array $deltas, ?User $user, ?Order $order): array
    {
        $deltas = array_filter($deltas, fn ($q) => abs($q) >= 0.0001);
        if ($deltas === []) {
            return [];
        }
        $materials = RawMaterial::where('business_id', $business->id)
            ->whereIn('id', array_keys($deltas))
            ->lockForUpdate()
            ->get();

        $applied = [];
        foreach ($materials as $material) {
            $delta = round($deltas[$material->id], 4);
            $before = $material->stock_qty;
            $material->stock_qty = round($before + $delta, 4);
            $material->save();
            RawMaterialMovement::create([
                'business_id' => $business->id,
                'raw_material_id' => $material->id,
                'type' => $delta < 0 ? 'sale' : 'return',
                'quantity' => $delta,
                'balance_after' => $material->stock_qty,
                'order_id' => $order?->id,
                'user_id' => $user?->id,
            ]);
            if ($delta < 0) {
                $this->alertIfLow($business, $material, $before);
            }
            $applied[$material->id] = $delta;
        }

        return $applied;
    }

    /** The owner hears once a day per item when it falls to its alert level. */
    private function alertIfLow(Business $business, RawMaterial $material, float $before): void
    {
        $level = $material->low_stock_at;
        if ($level === null || $before <= $level || $material->stock_qty > $level) {
            return;
        }
        $left = self::format($material->stock_qty, $material->unit);
        $this->alerts->raise(
            $business,
            'low_stock',
            $material->stock_qty <= 0 ? "{$material->name} has run out" : "{$material->name} is running low",
            $material->stock_qty <= 0
                ? 'Raw stock shows none left. Add your purchase in Raw stock when you buy more.'
                : "Only {$left} left. Buy more before it runs out.",
            'warning',
            ['rawMaterialId' => $material->uuid],
            dedupeKey: 'raw:'.$material->id.':'.now()->toDateString(),
        );
    }

    /** "1.5 kg", "250 g", "12 pcs". */
    public static function format(float $qty, string $unit): string
    {
        if (in_array($unit, ['kg', 'l'], true) && abs($qty) > 0 && abs($qty) < 1) {
            return self::number($qty * 1000).' '.($unit === 'kg' ? 'g' : 'ml');
        }

        return self::number($qty).' '.$unit;
    }

    private static function number(float $v): string
    {
        return rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');
    }

    // ---- Entered by hand ---------------------------------------------------

    /**
     * A purchase, wastage or opening stock, [qty] in the material's unit.
     * A purchase with an amount moves the average cost.
     */
    public function record(RawMaterial $material, string $type, float $qty, ?float $amount, ?string $supplier, ?string $note, ?User $user): RawMaterialMovement
    {
        return DB::transaction(function () use ($material, $type, $qty, $amount, $supplier, $note, $user): RawMaterialMovement {
            /** @var RawMaterial $material */
            $material = RawMaterial::whereKey($material->id)->lockForUpdate()->firstOrFail();
            $before = $material->stock_qty;
            $prevCost = $material->cost_per_unit;
            $delta = $type === 'wastage' ? -$qty : $qty;

            if (in_array($type, ['purchase', 'opening'], true) && $amount !== null && $amount > 0 && $qty > 0) {
                $held = max(0.0, $before);
                $material->cost_per_unit = round($held > 0 && $prevCost !== null
                    ? ($held * $prevCost + $amount) / ($held + $qty)
                    : $amount / $qty, 4);
            }
            $material->stock_qty = round($before + $delta, 4);
            $material->save();

            $movement = RawMaterialMovement::create([
                'business_id' => $material->business_id,
                'raw_material_id' => $material->id,
                'type' => $type,
                'quantity' => $delta,
                'balance_after' => $material->stock_qty,
                'amount' => $amount !== null && $amount > 0 ? round($amount, 2) : null,
                'supplier' => $supplier,
                'note' => $note,
                'prev_cost_per_unit' => $prevCost,
                'user_id' => $user?->id,
            ]);
            if ($delta < 0) {
                $this->alertIfLow($material->business, $material, $before);
            }

            return $movement;
        });
    }

    /** A stock count: what is really there now. Null when it already matched. */
    public function count(RawMaterial $material, float $counted, ?string $note, ?User $user): ?RawMaterialMovement
    {
        return DB::transaction(function () use ($material, $counted, $note, $user): ?RawMaterialMovement {
            /** @var RawMaterial $material */
            $material = RawMaterial::whereKey($material->id)->lockForUpdate()->firstOrFail();
            $delta = round($counted - $material->stock_qty, 4);
            if (abs($delta) < 0.0001) {
                return null;
            }
            $material->stock_qty = round($counted, 4);
            $material->save();

            return RawMaterialMovement::create([
                'business_id' => $material->business_id,
                'raw_material_id' => $material->id,
                'type' => 'adjust',
                'quantity' => $delta,
                'balance_after' => $material->stock_qty,
                'note' => $note,
                'user_id' => $user?->id,
            ]);
        });
    }

    /** Is [movement] the newest one of its material, and entered by hand? */
    public function canUndo(RawMaterialMovement $movement, ?int $newestId = null): bool
    {
        if (! in_array($movement->type, RawMaterialMovement::MANUAL, true)) {
            return false;
        }
        $newestId ??= (int) RawMaterialMovement::where('raw_material_id', $movement->raw_material_id)->max('id');

        return $movement->id === $newestId;
    }

    /**
     * Take back a mistaken entry: only the newest entry of a material, so the
     * ledger's running balance stays true.
     *
     * @throws ValidationException
     */
    public function undo(RawMaterialMovement $movement): RawMaterial
    {
        return DB::transaction(function () use ($movement): RawMaterial {
            $material = RawMaterial::whereKey($movement->raw_material_id)->lockForUpdate()->firstOrFail();
            if (! $this->canUndo($movement)) {
                throw ValidationException::withMessages(['movement' => ['Only the latest purchase, wastage or count of an item can be undone.']]);
            }
            $material->stock_qty = round($material->stock_qty - $movement->quantity, 4);
            if (in_array($movement->type, ['purchase', 'opening'], true) && $movement->amount !== null) {
                $material->cost_per_unit = $movement->prev_cost_per_unit;
            }
            $material->save();
            $movement->delete();

            return $material;
        });
    }

    // ---- Reports -------------------------------------------------------------

    /**
     * Per material for [period] (today, yesterday, 7d, 30d, month): bought,
     * used by sales, wasted, counted off; their cost; and food cost against
     * the period's sales.
     *
     * @return array<string, mixed>
     */
    public function report(Business $business, string $period): array
    {
        $today = Carbon::parse($business->businessDateOf());
        [$fromDate, $toDate] = match ($period) {
            'yesterday' => [$today->copy()->subDay(), $today->copy()->subDay()],
            '7d' => [$today->copy()->subDays(6), $today],
            '30d' => [$today->copy()->subDays(29), $today],
            'month' => [$today->copy()->startOfMonth(), $today],
            default => [$today, $today],
        };
        $from = $business->businessDayWindow($fromDate->toDateString())[0];
        $to = $business->businessDayWindow($toDate->toDateString())[1];

        $sums = RawMaterialMovement::where('business_id', $business->id)
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->selectRaw('raw_material_id, type, SUM(quantity) as qty, SUM(COALESCE(amount, 0)) as amount')
            ->groupBy('raw_material_id', 'type')
            ->get()
            ->groupBy('raw_material_id');

        $rows = [];
        $totals = ['purchased' => 0.0, 'usedCost' => 0.0, 'wastedCost' => 0.0];
        foreach (RawMaterial::where('business_id', $business->id)->orderBy('name')->get() as $m) {
            /** @var Collection<int, object> $g */
            $g = $sums->get($m->id, collect());
            $q = fn (string $type): float => round((float) ($g->firstWhere('type', $type)->qty ?? 0), 4);
            $used = round(-($q('sale') + $q('return')), 4);
            $wasted = round(-$q('wastage'), 4);
            $bought = $q('purchase');
            $spent = round((float) ($g->firstWhere('type', 'purchase')->amount ?? 0), 2);
            $cost = $m->cost_per_unit;
            if ($used == 0 && $wasted == 0 && $bought == 0 && $q('adjust') == 0) {
                continue;
            }
            $row = [
                'id' => $m->uuid,
                'name' => $m->name,
                'unit' => $m->unit,
                'purchased' => $bought,
                'purchaseAmount' => $spent,
                'used' => $used,
                'wasted' => $wasted,
                'adjusted' => $q('adjust'),
                'usedCost' => $cost !== null ? round($used * $cost, 2) : null,
                'wastedCost' => $cost !== null ? round($wasted * $cost, 2) : null,
                'stock' => $m->stock_qty,
            ];
            $totals['purchased'] += $spent;
            $totals['usedCost'] += $row['usedCost'] ?? 0;
            $totals['wastedCost'] += $row['wastedCost'] ?? 0;
            $rows[] = $row;
        }

        $sales = $business->orders()
            ->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Completed->value])
            ->where('paid_at', '>=', $from)->where('paid_at', '<', $to)
            ->selectRaw('COALESCE(SUM(total), 0) - COALESCE(SUM(cgst), 0) - COALESCE(SUM(sgst), 0) as net')
            ->value('net');
        $sales = round((float) $sales, 2);
        $usedCost = round($totals['usedCost'], 2);

        return [
            'period' => $period,
            'from' => $fromDate->toDateString(),
            'to' => $toDate->toDateString(),
            'rows' => $rows,
            'totals' => [
                'purchased' => round($totals['purchased'], 2),
                'usedCost' => $usedCost,
                'wastedCost' => round($totals['wastedCost'], 2),
                // Sales before GST.
                'sales' => $sales,
                'foodCostPercent' => $sales > 0 && $usedCost > 0 ? round($usedCost / $sales * 100, 1) : null,
            ],
        ];
    }

    /**
     * Average daily use over the last 7 days, per material.
     *
     * @return array<int, float>
     */
    public function dailyUse(Business $business): array
    {
        return RawMaterialMovement::where('business_id', $business->id)
            ->whereIn('type', ['sale', 'return'])
            ->where('created_at', '>=', now()->subDays(7))
            ->selectRaw('raw_material_id, SUM(quantity) as qty')
            ->groupBy('raw_material_id')
            ->pluck('qty', 'raw_material_id')
            ->map(fn ($q) => max(0.0, round(-(float) $q / 7, 4)))
            ->all();
    }
}
