<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Business;
use App\Models\BusinessServiceSetting;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Suggestions that sell a little more. The shop sets them up once (which
 * kinds are on, what goes well with each dish, what to offer while people
 * wait); every customer then sees them:
 *  1. addons   -- an extra on a dish in the cart ("Add Mayo · +₹10");
 *  2. upgrade  -- the next size up ("₹20 more: Full plate");
 *  3. wait     -- something while the food is made, added to the same order;
 *  4. pairs    -- what the shop says goes well with a dish in the cart;
 *  5. target   -- one dish that reaches the shop's bill discount;
 *  6. together -- what people here often order with these dishes.
 */
class UpsellService
{
    /** How far back "people also take" looks. */
    private const TOGETHER_DAYS = 90;

    /** Most item cards shown at once. */
    private const MAX_ITEMS = 4;

    public function __construct(
        private readonly OrderService $orders,
        private readonly RewardService $rewards,
    ) {}

    /** @return array<string, bool> */
    public function switches(Business $business): array
    {
        return $business->serviceSetting?->upsellSwitches()
            ?? array_fill_keys(BusinessServiceSetting::UPSELL_KINDS, true);
    }

    /**
     * Suggestions for a cart. Options (add-ons, bigger size) come first, then
     * up to four dishes. Never throws for a stale cart: no suggestions instead.
     *
     * @param  array<int, array<string, mixed>>  $items  lines as the order API takes them
     * @return list<array<string, mixed>>
     */
    public function forCart(Business $business, array $items): array
    {
        $on = $this->switches($business);
        $menu = $this->menu($business);
        $inCart = collect($items)->where('type', 'product')->pluck('id')->filter()->all();
        $out = [];

        // 1 + 2: options on the dishes already in the cart.
        $addonCount = 0;
        $upgraded = false;
        foreach ($items as $line) {
            if (($line['type'] ?? null) !== 'product' || ! $menu->has($line['id'] ?? '')) {
                continue;
            }
            /** @var Product $product */
            $product = $menu[$line['id']];
            $picked = array_values((array) ($line['addons'] ?? []));
            $variant = $line['variant'] ?? null;
            $for = ['type' => 'product', 'id' => $product->uuid, 'variant' => $variant, 'addons' => $picked];

            if ($on['addons'] && $addonCount < 2) {
                $addon = collect($product->addons())
                    ->reject(fn ($a) => in_array($a['id'], $picked, true))
                    ->sortBy('price')
                    ->first();
                if ($addon !== null) {
                    $addonCount++;
                    $out[] = [
                        'kind' => 'addon',
                        'for' => $for,
                        'addon' => ['id' => $addon['id'], 'name' => $addon['name'], 'price' => (float) $addon['price']],
                        'label' => "Add {$addon['name']} to {$product->name}",
                        'price' => (float) $addon['price'],
                    ];
                }
            }

            if ($on['upgrade'] && ! $upgraded && $variant !== null) {
                $next = $this->nextSize($product, (string) $variant, $picked);
                if ($next !== null) {
                    $upgraded = true;
                    $out[] = [
                        'kind' => 'upgrade',
                        'for' => $for,
                        'variant' => ['id' => $next['id'], 'name' => Product::variantLabel($next['variant'])],
                        'label' => "₹{$this->rupees($next['extra'])} more: ".Product::variantLabel($next['variant'])." {$product->name}",
                        'price' => $next['extra'],
                    ];
                }
            }
        }

        // 4, 5, 6: dishes to add.
        $dishes = [];
        $add = function (Product $p, string $reason, string $label) use (&$dishes, $inCart): void {
            if (count($dishes) >= self::MAX_ITEMS || in_array($p->uuid, $inCart, true) || isset($dishes[$p->uuid])) {
                return;
            }
            $dishes[$p->uuid] = ['kind' => 'item', 'reason' => $reason, 'label' => $label, 'product' => $this->card($p)];
        };

        if ($on['target'] && $items !== []) {
            try {
                $quote = $this->orders->quote($business, null, $items, null, null);
                $nudge = $quote['billNudge'] ?? null;
            } catch (ValidationException) {
                $nudge = null;
            }
            if ($nudge !== null) {
                $pick = $menu
                    ->reject(fn (Product $p) => in_array($p->uuid, $inCart, true))
                    ->filter(fn (Product $p) => $this->fromPrice($p) >= (float) $nudge['needed'])
                    ->sortBy(fn (Product $p) => $this->fromPrice($p))
                    ->first();
                if ($pick !== null) {
                    $add($pick, 'target', "Add this and get {$nudge['label']}");
                }
            }
        }

        if ($on['pairs']) {
            foreach ($items as $line) {
                $product = $menu[$line['id'] ?? ''] ?? null;
                if ($product === null) {
                    continue;
                }
                foreach ((array) ($product->pairs_with ?? []) as $id) {
                    $other = $menu->firstWhere('id', (int) $id);
                    if ($other !== null) {
                        $add($other, 'pairs', "Goes well with {$product->name}");
                    }
                }
            }
        }

        if ($on['together'] && $inCart !== []) {
            $ids = $menu->filter(fn (Product $p) => in_array($p->uuid, $inCart, true))->pluck('id')->all();
            foreach ($this->boughtWith($business, $ids) as $productId) {
                $other = $menu->firstWhere('id', $productId);
                if ($other !== null) {
                    $add($other, 'together', 'People here often take this too');
                }
            }
        }

        return [...$out, ...array_values($dishes)];
    }

    /**
     * While the food is made: the shop's picks, for an order the customer can
     * still add to. Empty when the shop turned it off or chose nothing.
     *
     * @return list<array<string, mixed>>
     */
    public function forWaiting(Order $order): array
    {
        $business = $order->business;
        if (! in_array($order->status, [OrderStatus::Placed, OrderStatus::Confirmed], true) || ! $this->switches($business)['wait']) {
            return [];
        }
        $menu = $this->menu($business);
        $have = $order->items()->pluck('product_id')->filter()->all();
        $out = [];
        foreach ((array) ($business->serviceSetting?->wait_items ?? []) as $id) {
            $product = $menu->firstWhere('id', (int) $id);
            if ($product !== null && ! in_array($product->id, $have, true)) {
                $out[] = ['kind' => 'item', 'reason' => 'wait', 'label' => 'While you wait', 'product' => $this->card($product)];
            }
        }

        return array_slice($out, 0, self::MAX_ITEMS);
    }

    /**
     * The shop's set-up, for its settings page.
     *
     * @return array{switches: array<string, bool>, waitItems: list<string>, pairs: list<array{productId: string, pairsWith: list<string>}>}
     */
    public function setup(Business $business): array
    {
        $byId = $business->products()->pluck('uuid', 'id');
        $toUuids = fn ($ids) => collect((array) $ids)->map(fn ($id) => $byId[(int) $id] ?? null)->filter()->values()->all();

        return [
            'switches' => $this->switches($business),
            'waitItems' => $toUuids($business->serviceSetting?->wait_items ?? []),
            'pairs' => $business->products()->whereNotNull('pairs_with')->get(['id', 'uuid', 'pairs_with'])
                ->map(fn (Product $p) => ['productId' => $p->uuid, 'pairsWith' => $toUuids($p->pairs_with)])
                ->filter(fn ($row) => $row['pairsWith'] !== [])
                ->values()->all(),
        ];
    }

    /**
     * Save the shop's set-up. Only its own dishes; a dish never pairs with itself.
     *
     * @param  array{switches?: array<string, bool>, waitItems?: list<string>, pairs?: list<array{productId: string, pairsWith: list<string>}>}  $data
     */
    public function save(Business $business, array $data): array
    {
        $byUuid = $business->products()->pluck('id', 'uuid');
        $toIds = fn ($uuids) => collect((array) $uuids)->map(fn ($u) => $byUuid[$u] ?? null)->filter()->unique()->values()->all();
        $setting = app(ServiceSettingService::class)->for($business);

        $fill = [];
        if (isset($data['switches'])) {
            $fill['upsell'] = array_intersect_key(
                array_map('boolval', $data['switches']) + $setting->upsellSwitches(),
                array_flip(BusinessServiceSetting::UPSELL_KINDS),
            );
        }
        if (array_key_exists('waitItems', $data)) {
            $fill['wait_items'] = array_slice($toIds($data['waitItems']), 0, 8);
        }
        if ($fill !== []) {
            $setting->update($fill);
        }

        if (array_key_exists('pairs', $data)) {
            $wanted = [];
            foreach ((array) $data['pairs'] as $row) {
                $id = $byUuid[$row['productId'] ?? ''] ?? null;
                if ($id !== null) {
                    $wanted[$id] = array_slice(array_values(array_diff($toIds($row['pairsWith'] ?? []), [$id])), 0, 4);
                }
            }
            // The whole list is sent: dishes left out lose their pairs.
            $business->products()->whereNotNull('pairs_with')->whereNotIn('id', array_keys($wanted))->update(['pairs_with' => null]);
            foreach ($wanted as $id => $pairs) {
                $business->products()->whereKey($id)->update(['pairs_with' => $pairs === [] ? null : json_encode($pairs)]);
            }
        }
        $business->unsetRelation('serviceSetting');

        return $this->setup($business->fresh());
    }

    /** @return Collection<string, Product> the shop's sellable dishes, by uuid */
    private function menu(Business $business): Collection
    {
        return $business->products()
            ->where('is_visible', true)
            ->where('in_stock', true)
            ->with('promotions')
            ->get()
            ->keyBy('uuid');
    }

    /**
     * The next size up within the same type ("Half" → "Full"), and what it
     * adds to one plate.
     *
     * @param  list<string>  $addons
     * @return array{id: string, variant: array<string, mixed>, extra: float}|null
     */
    private function nextSize(Product $product, string $variantId, array $addons): ?array
    {
        $variants = collect($product->variants());
        $current = $variants->firstWhere('id', $variantId);
        if ($current === null) {
            return null;
        }
        $next = $variants
            ->filter(fn ($v) => ($v['type'] ?? '') === ($current['type'] ?? '') && (float) $v['price'] > (float) $current['price'])
            ->sortBy('price')
            ->first();
        if ($next === null) {
            return null;
        }
        try {
            $extra = round($product->priceFor($next['id'], $addons) - $product->priceFor($variantId, $addons), 2);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $extra > 0 ? ['id' => $next['id'], 'variant' => $next, 'extra' => $extra] : null;
    }

    /**
     * Dishes most often on the same paid order as these, here, lately.
     *
     * @param  list<int>  $productIds
     * @return list<int>
     */
    private function boughtWith(Business $business, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $orderIds = OrderItem::query()
            ->whereIn('product_id', $productIds)
            ->whereHas('order', fn ($q) => $q->where('business_id', $business->id)
                ->whereIn('status', [OrderStatus::Completed->value, OrderStatus::Paid->value])
                ->where('created_at', '>=', Carbon::now()->subDays(self::TOGETHER_DAYS)))
            ->latest('id')
            ->limit(500)
            ->pluck('order_id')
            ->unique();
        if ($orderIds->isEmpty()) {
            return [];
        }

        return OrderItem::query()
            ->whereIn('order_id', $orderIds)
            ->whereNotNull('product_id')
            ->whereNotIn('product_id', $productIds)
            ->selectRaw('product_id, COUNT(DISTINCT order_id) as n')
            ->groupBy('product_id')
            ->havingRaw('COUNT(DISTINCT order_id) >= 2')
            ->orderByDesc('n')
            ->limit(6)
            ->pluck('product_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** What one plate costs from: the cheapest size, or the plain price. */
    private function fromPrice(Product $p): float
    {
        $variants = $p->variants();
        if ($variants === []) {
            return $p->effectivePrice();
        }
        $cheapest = collect($variants)->sortBy('price')->first();
        try {
            return $p->priceFor($cheapest['id']);
        } catch (\InvalidArgumentException) {
            return (float) $p->selling_price;
        }
    }

    /** @return array<string, mixed> */
    private function card(Product $p): array
    {
        return [
            'id' => $p->uuid,
            'name' => $p->name,
            'price' => $this->fromPrice($p),
            'imageUrl' => $p->image_path ? Storage::disk('public')->url($p->image_path) : null,
            'foodType' => $p->food_type?->value,
            'hasOptions' => $p->variants() !== [] || $p->addons() !== [],
            // One tap adds the smallest size (the price shown is for it).
            'variant' => ($v = collect($p->variants())->sortBy('price')->first())
                ? ['id' => $v['id'], 'name' => Product::variantLabel($v)]
                : null,
        ];
    }

    private function rupees(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
