<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Product;
use App\Models\RawMaterial;
use App\Models\RawMaterialMovement;
use App\Models\RecipeItem;
use App\Services\RawStockService;
use App\Support\ApiResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Raw stock: the shop's raw materials, each dish's recipe, purchases,
 * wastage and stock counts, the ledger, and a usage report with food cost.
 *
 *   GET    /business/raw-materials                    list + summary
 *   POST   /business/raw-materials                    add one (with opening stock)
 *   PUT    /business/raw-materials/{uuid}             change name, alert level, cost, unit
 *   DELETE /business/raw-materials/{uuid}             remove (and its recipe lines)
 *   GET    /business/raw-materials/{uuid}/movements   its ledger, newest first
 *   POST   /business/raw-materials/{uuid}/movements   purchase, wastage, count or opening
 *   DELETE /business/raw-materials/movements/{uuid}   undo the newest entry
 *   POST   /business/raw-materials/purchases          one supplier bill, many items
 *   GET    /business/raw-materials/report?period=     used, bought, wasted, food cost
 *   GET    /business/raw-materials/recipes            dishes with their recipe cost
 *   GET    /business/raw-materials/recipes/{product}  one dish's recipes (per size)
 *   PUT    /business/raw-materials/recipes/{product}  set one recipe (dish or size)
 */
class RawMaterialController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly RawStockService $raw) {}

    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $daily = $this->raw->dailyUse($business);
        $usedIn = RecipeItem::query()
            ->join('raw_materials', 'raw_materials.id', '=', 'recipe_items.raw_material_id')
            ->where('raw_materials.business_id', $business->id)
            ->selectRaw('recipe_items.raw_material_id, COUNT(DISTINCT recipe_items.product_id) as n')
            ->groupBy('recipe_items.raw_material_id')
            ->pluck('n', 'raw_material_id');

        $materials = $business->rawMaterials()->orderBy('name')->get()
            ->map(fn (RawMaterial $m) => $this->payload($m, $daily[$m->id] ?? 0.0, (int) ($usedIn[$m->id] ?? 0)));

        return ApiResponse::success([
            'materials' => $materials->values(),
            'summary' => [
                'count' => $materials->count(),
                'low' => $materials->where('isLow', true)->count(),
                'stockValue' => round((float) $materials->sum(fn ($m) => $m['stockValue'] ?? 0), 2),
            ],
            'units' => RawMaterial::UNITS,
        ], 'Raw materials.');
    }

    public function store(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'unit' => ['required', Rule::in(RawMaterial::UNITS)],
            'lowStockAt' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'costPerUnit' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'openingStock' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'openingUnit' => ['nullable', Rule::in(RawMaterial::UNITS)],
        ]);
        $this->uniqueName($business, $data['name']);

        $material = DB::transaction(function () use ($business, $data, $request): RawMaterial {
            $material = $business->rawMaterials()->create([
                'name' => trim($data['name']),
                'unit' => $data['unit'],
                'low_stock_at' => $data['lowStockAt'] ?? null,
                'cost_per_unit' => isset($data['costPerUnit']) && $data['costPerUnit'] > 0 ? $data['costPerUnit'] : null,
            ]);
            $opening = (float) ($data['openingStock'] ?? 0);
            if ($opening > 0) {
                $qty = RawStockService::convert($opening, $data['openingUnit'] ?? $data['unit'], $data['unit'], 'openingUnit');
                $this->raw->record($material, 'opening', $qty, null, null, null, $request->user());
            }

            return $material->refresh();
        });

        return ApiResponse::success($this->payload($material), 'Item added.', 201);
    }

    public function update(Request $request, string $uuid): JsonResponse
    {
        $business = $this->business($request);
        $material = $this->material($business, $uuid);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'unit' => ['sometimes', Rule::in(RawMaterial::UNITS)],
            'lowStockAt' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'costPerUnit' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'isActive' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['name'])) {
            $this->uniqueName($business, $data['name'], $material->id);
        }

        if (isset($data['unit']) && $data['unit'] !== $material->unit
            && ($material->movements()->exists() || $material->recipeItems()->exists())) {
            throw ValidationException::withMessages(['unit' => ['This item already has stock or recipes in '.$material->unit.'. Add a new item for another unit.']]);
        }

        $fields = [];
        foreach (['name' => 'name', 'unit' => 'unit', 'lowStockAt' => 'low_stock_at', 'costPerUnit' => 'cost_per_unit', 'isActive' => 'is_active'] as $key => $column) {
            if (array_key_exists($key, $data)) {
                $fields[$column] = is_string($data[$key]) ? trim($data[$key]) : $data[$key];
            }
        }
        $material->update($fields);

        return ApiResponse::success($this->payload($material->refresh()), 'Item saved.');
    }

    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $material = $this->material($this->business($request), $uuid);
        $material->delete();

        return ApiResponse::success(null, 'Item removed.');
    }

    public function movements(Request $request, string $uuid): JsonResponse
    {
        $material = $this->material($this->business($request), $uuid);
        $rows = $material->movements()->with(['order:id,token', 'user:id,name'])->orderByDesc('id')->limit(100)->get();
        $newest = (int) ($rows->first()?->id ?? 0);

        return ApiResponse::success([
            'material' => $this->payload($material),
            'movements' => $rows->map(fn (RawMaterialMovement $m) => $this->movementPayload($m, $material, $newest))->values(),
        ], 'Stock entries.');
    }

    public function addMovement(Request $request, string $uuid): JsonResponse
    {
        $material = $this->material($this->business($request), $uuid);
        $data = $request->validate([
            'type' => ['required', Rule::in(['purchase', 'wastage', 'count', 'opening'])],
            // For a count: what is there now.
            'quantity' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'unit' => ['nullable', Rule::in(RawMaterial::UNITS)],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'supplier' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $qty = RawStockService::convert((float) $data['quantity'], $data['unit'] ?? $material->unit, $material->unit);
        if ($data['type'] !== 'count' && $qty <= 0) {
            throw ValidationException::withMessages(['quantity' => ['Enter how much.']]);
        }

        $movement = $data['type'] === 'count'
            ? $this->raw->count($material, $qty, $data['note'] ?? null, $request->user())
            : $this->raw->record($material, $data['type'], $qty, isset($data['amount']) ? (float) $data['amount'] : null, $data['supplier'] ?? null, $data['note'] ?? null, $request->user());

        $material->refresh();

        return ApiResponse::success([
            'material' => $this->payload($material),
            'movement' => $movement ? $this->movementPayload($movement->load('user:id,name'), $material, $movement->id) : null,
        ], $movement === null ? 'Stock already matched the count.' : 'Stock updated.', 201);
    }

    public function undo(Request $request, string $uuid): JsonResponse
    {
        $business = $this->business($request);
        $movement = RawMaterialMovement::where('business_id', $business->id)->where('uuid', $uuid)->first();
        if ($movement === null) {
            return ApiResponse::error('That entry was not found.', status: 404);
        }
        $material = $this->raw->undo($movement);

        return ApiResponse::success(['material' => $this->payload($material)], 'Entry undone.');
    }

    public function purchase(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $data = $request->validate([
            'supplier' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:200'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.materialId' => ['required', 'string'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'items.*.unit' => ['nullable', Rule::in(RawMaterial::UNITS)],
            'items.*.amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
        ]);
        $materials = $business->rawMaterials()->whereIn('uuid', collect($data['items'])->pluck('materialId'))->get()->keyBy('uuid');

        // Check every line before saving any.
        $lines = [];
        foreach ($data['items'] as $i => $item) {
            $material = $materials->get($item['materialId']);
            if ($material === null) {
                throw ValidationException::withMessages(["items.$i.materialId" => ['An item in this bill is not in your raw stock.']]);
            }
            $lines[] = [$material, RawStockService::convert((float) $item['quantity'], $item['unit'] ?? $material->unit, $material->unit, "items.$i.unit"), isset($item['amount']) ? (float) $item['amount'] : null];
        }

        DB::transaction(function () use ($lines, $data, $request): void {
            foreach ($lines as [$material, $qty, $amount]) {
                $this->raw->record($material, 'purchase', $qty, $amount, $data['supplier'] ?? null, $data['note'] ?? null, $request->user());
            }
        });

        return ApiResponse::success([
            'materials' => $business->rawMaterials()->whereIn('id', collect($lines)->map(fn ($l) => $l[0]->id))->orderBy('name')->get()
                ->map(fn (RawMaterial $m) => $this->payload($m))->values(),
            'total' => round((float) collect($lines)->sum(fn ($l) => $l[2] ?? 0), 2),
        ], 'Purchase saved.', 201);
    }

    public function report(Request $request): JsonResponse
    {
        $period = (string) $request->query('period', 'today');
        if (! in_array($period, ['today', 'yesterday', '7d', '30d', 'month'], true)) {
            $period = 'today';
        }

        return ApiResponse::success($this->raw->report($this->business($request), $period), 'Raw stock report.');
    }

    public function recipes(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $products = $business->products()
            ->with(['category:id,name', 'recipeItems.material'])
            ->orderBy('position')->orderBy('name')
            ->get();

        return ApiResponse::success($products->map(function (Product $p): array {
            $base = $p->recipeItems->whereNull('variant_id');
            $cost = $this->cost($base);
            $price = (float) $p->selling_price;

            return [
                'id' => $p->uuid,
                'name' => $p->name,
                'category' => $p->category?->name,
                'price' => $price,
                'items' => $base->count(),
                'sizes' => count($p->variants()),
                'sizesWithRecipe' => $p->recipeItems->whereNotNull('variant_id')->pluck('variant_id')->unique()->count(),
                'cost' => $cost,
                'costPercent' => $cost !== null && $price > 0 ? round($cost / $price * 100, 1) : null,
            ];
        })->values(), 'Dish recipes.');
    }

    public function recipe(Request $request, string $product): JsonResponse
    {
        return ApiResponse::success($this->recipePayload($this->product($this->business($request), $product)), 'Recipe.');
    }

    public function saveRecipe(Request $request, string $product): JsonResponse
    {
        $business = $this->business($request);
        $dish = $this->product($business, $product);
        $data = $request->validate([
            'variantId' => ['nullable', 'string', Rule::in(array_column($dish->variants(), 'id'))],
            'lines' => ['present', 'array', 'max:40'],
            'lines.*.materialId' => ['required', 'string'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'lines.*.unit' => ['nullable', Rule::in(RawMaterial::UNITS)],
        ], ['variantId.in' => 'That size is no longer on this dish.']);

        $materials = $business->rawMaterials()->whereIn('uuid', collect($data['lines'])->pluck('materialId'))->get()->keyBy('uuid');
        $rows = [];
        foreach ($data['lines'] as $i => $line) {
            $material = $materials->get($line['materialId']);
            if ($material === null) {
                throw ValidationException::withMessages(["lines.$i.materialId" => ['An item in this recipe is not in your raw stock.']]);
            }
            $qty = RawStockService::convert((float) $line['quantity'], $line['unit'] ?? $material->unit, $material->unit, "lines.$i.unit");
            $rows[$material->id] = round(($rows[$material->id] ?? 0) + $qty, 4);
        }

        $variantId = $data['variantId'] ?? null;
        DB::transaction(function () use ($dish, $variantId, $rows): void {
            $dish->recipeItems()->where(fn ($q) => $variantId === null ? $q->whereNull('variant_id') : $q->where('variant_id', $variantId))->delete();
            foreach ($rows as $materialId => $qty) {
                if ($qty > 0) {
                    $dish->recipeItems()->create(['raw_material_id' => $materialId, 'variant_id' => $variantId, 'quantity' => $qty]);
                }
            }
        });

        return ApiResponse::success($this->recipePayload($dish->fresh()), 'Recipe saved.');
    }

    // ---- helpers --------------------------------------------------------------

    /** "Paneer" and "paneer" are the same item. */
    private function uniqueName(Business $business, string $name, ?int $except = null): void
    {
        $taken = $business->rawMaterials()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])
            ->when($except !== null, fn ($q) => $q->whereKeyNot($except))
            ->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => ['You already have an item with this name.']]);
        }
    }

    private function material(Business $business, string $uuid): RawMaterial
    {
        $material = $business->rawMaterials()->where('uuid', $uuid)->first();
        if ($material === null) {
            throw new HttpResponseException(ApiResponse::error('That item was not found.', status: 404));
        }

        return $material;
    }

    private function product(Business $business, string $uuid): Product
    {
        $product = $business->products()->where('uuid', $uuid)->first();
        if ($product === null) {
            throw new HttpResponseException(ApiResponse::error('That dish was not found.', status: 404));
        }

        return $product;
    }

    /** @return array<string, mixed> */
    private function payload(RawMaterial $m, ?float $dailyUse = null, ?int $usedIn = null): array
    {
        $dailyUse ??= $this->raw->dailyUse($m->business)[$m->id] ?? 0.0;

        return [
            'id' => $m->uuid,
            'name' => $m->name,
            'unit' => $m->unit,
            // Units a quantity of it may be entered in (kg ↔ g, l ↔ ml).
            'units' => RawStockService::unitsFor($m->unit),
            'stock' => $m->stock_qty,
            'lowStockAt' => $m->low_stock_at,
            'isLow' => $m->isLow(),
            'costPerUnit' => $m->cost_per_unit,
            'stockValue' => $m->cost_per_unit !== null ? round(max(0, $m->stock_qty) * $m->cost_per_unit, 2) : null,
            // Average a day over the last week, and how long the stock lasts at that.
            'dailyUse' => $dailyUse,
            'daysLeft' => $dailyUse > 0 ? round(max(0, $m->stock_qty) / $dailyUse, 1) : null,
            'usedIn' => $usedIn ?? $m->recipeItems()->distinct('product_id')->count('product_id'),
            'isActive' => $m->is_active,
        ];
    }

    /** @return array<string, mixed> */
    private function movementPayload(RawMaterialMovement $m, RawMaterial $material, int $newestId): array
    {
        return [
            'id' => $m->uuid,
            'type' => $m->type,
            'quantity' => $m->quantity,
            'balanceAfter' => $m->balance_after,
            'amount' => $m->amount,
            'supplier' => $m->supplier,
            'note' => $m->note,
            'orderToken' => $m->order?->token,
            'by' => $m->user?->name,
            'at' => $m->created_at?->toIso8601String(),
            'canUndo' => $this->raw->canUndo($m, $newestId),
            'unit' => $material->unit,
        ];
    }

    /** @return array<string, mixed> */
    private function recipePayload(Product $dish): array
    {
        $dish->load('recipeItems.material');
        $line = fn (RecipeItem $r): array => [
            'materialId' => $r->material->uuid,
            'name' => $r->material->name,
            'unit' => $r->material->unit,
            'units' => RawStockService::unitsFor($r->material->unit),
            'quantity' => $r->quantity,
            'cost' => $r->material->cost_per_unit !== null ? round($r->quantity * $r->material->cost_per_unit, 2) : null,
        ];
        $recipe = function (?string $variantId, string $label, float $price) use ($dish, $line): array {
            $items = $dish->recipeItems->filter(fn (RecipeItem $r) => $r->variant_id === $variantId)->sortBy(fn (RecipeItem $r) => mb_strtolower($r->material->name));
            $cost = $this->cost($items);

            return [
                'variantId' => $variantId,
                'label' => $label,
                'price' => $price,
                'lines' => $items->map($line)->values(),
                'cost' => $cost,
                'costPercent' => $cost !== null && $price > 0 ? round($cost / $price * 100, 1) : null,
            ];
        };

        $sizes = [];
        foreach ($dish->variants() as $v) {
            $sizes[] = $recipe((string) $v['id'], Product::variantLabel($v), (float) ($v['price'] ?? $dish->selling_price));
        }

        return [
            'product' => ['id' => $dish->uuid, 'name' => $dish->name, 'price' => (float) $dish->selling_price],
            // The dish's own recipe: used for every size without one of its own.
            'recipe' => $recipe(null, $dish->variants() === [] ? $dish->name : 'All sizes', (float) $dish->selling_price),
            'sizes' => $sizes,
        ];
    }

    /** Cost of one plate, when every item in it has a cost. */
    private function cost(Collection $items): ?float
    {
        if ($items->isEmpty() || $items->contains(fn (RecipeItem $r) => $r->material?->cost_per_unit === null)) {
            return null;
        }

        return round((float) $items->sum(fn (RecipeItem $r) => $r->quantity * $r->material->cost_per_unit), 2);
    }
}
