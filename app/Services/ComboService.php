<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Combo;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Combo builder service (Phase 7.3). Persists the bundle and its member products
 * (2–5), validating that every product belongs to the same business.
 */
class ComboService
{
    public function __construct(
        private readonly ImageStorageService $images,
        private readonly PlanLimitService $limits,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array{product_id: string, variant?: string|null, quantity?: int}>  $items
     */
    public function create(Business $business, array $data, array $items, ?UploadedFile $image, User $actor): Combo
    {
        // A new combo is visible by default; block if the plan's active-combo
        // quota is full (never deletes existing combos — they stay inactive).
        if (($data['is_visible'] ?? true)) {
            $this->limits->assertCanActivateCombo($business);
        }

        return DB::transaction(function () use ($business, $data, $items, $image, $actor): Combo {
            // Mirror the column defaults so the response reflects them before a refresh.
            $combo = new Combo($this->attributes($data) + ['is_visible' => true, 'auto_enable' => true, 'auto_disable' => true]);
            $combo->business_id = $business->id;
            $combo->created_by = $actor->id;
            $combo->position = (int) $business->combos()->max('position') + 1;

            if (isset($data['product_category_id'])) {
                $category = $business->productCategories()->where('uuid', $data['product_category_id'])->first();
                $combo->product_category_id = $category?->id;
            }
            if ($image !== null) {
                $combo->image_path = $this->images->store($image, 'combos');
            }

            $combo->name ??= '';
            $combo->save();
            $this->syncItems($business, $combo, $items);

            if (blank($data['name'] ?? null)) {
                $this->nameAfterItems($combo);
            }

            return $combo->load('items.product');
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array{product_id: string, variant?: string|null, quantity?: int}>|null  $items
     */
    public function update(Combo $combo, array $data, ?array $items, ?UploadedFile $image, User $actor): Combo
    {
        // Turning a hidden combo back on counts against the plan's active quota.
        if (array_key_exists('is_visible', $data) && $data['is_visible'] && ! $combo->is_visible) {
            $this->limits->assertCanActivateCombo($combo->business);
        }

        return DB::transaction(function () use ($combo, $data, $items, $image, $actor): Combo {
            $combo->fill($this->attributes($data));
            $combo->updated_by = $actor->id;

            if (array_key_exists('product_category_id', $data)) {
                $category = $combo->business->productCategories()->where('uuid', $data['product_category_id'])->first();
                $combo->product_category_id = $category?->id;
            }
            if ($image !== null) {
                $this->images->delete($combo->image_path);
                $combo->image_path = $this->images->store($image, 'combos');
            }

            $combo->save();

            if ($items !== null) {
                $this->syncItems($combo->business, $combo, $items);
            }

            // Clearing the name falls back to one built from the items.
            if (array_key_exists('name', $data) && blank($data['name'])) {
                $this->nameAfterItems($combo);
            }

            return $combo->load('items.product');
        });
    }

    public function delete(Combo $combo): void
    {
        $this->images->delete($combo->image_path);
        $combo->delete();
    }

    /**
     * "Burger + Fries + 2× Coke" — the name a combo gets when the owner leaves it blank.
     */
    private function nameAfterItems(Combo $combo): void
    {
        $combo->name = Str::limit(
            $combo->load('items.product')->items
                ->map(fn ($item) => ($item->quantity > 1 ? "{$item->quantity}× " : '').($item->label() ?? 'Item'))
                ->implode(' + '),
            120,
        );
        $combo->save();
    }

    /**
     * Replace the combo's items. Enforces the 2–5 product rule and same-business
     * ownership.
     *
     * @param  array<int, array{product_id: string, variant?: string|null, quantity?: int}>  $items
     *
     * @throws ValidationException
     */
    private function syncItems(Business $business, Combo $combo, array $items): void
    {
        $count = count($items);
        if ($count < 2 || $count > 5) {
            throw ValidationException::withMessages([
                'items' => ['A combo must have 2 to 5 products.'],
            ]);
        }

        $picks = array_map(fn (array $i) => $i['product_id'].'|'.($i['variant'] ?? ''), $items);
        if (count($picks) !== count(array_unique($picks))) {
            throw ValidationException::withMessages([
                'items' => ['The same item is there twice. Raise its quantity instead.'],
            ]);
        }

        $combo->items()->delete();

        foreach ($items as $item) {
            $product = $business->products()->where('uuid', $item['product_id'])->first();
            if ($product === null) {
                throw ValidationException::withMessages([
                    'items' => ['One of the selected products is not in your menu.'],
                ]);
            }
            $variant = $item['variant'] ?? null;
            if ($variant !== null && ! collect($product->variants())->contains('id', $variant)) {
                throw ValidationException::withMessages([
                    'items' => ["{$product->name}: this size is no longer on your menu."],
                ]);
            }
            $combo->items()->create([
                'product_id' => $product->id,
                'variant_id' => $variant,
                'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $attributes = [];
        foreach (['name', 'combo_price', 'tax_rate', 'coins_earned', 'coins_accepted', 'next_visit_coupon', 'bonus_reward', 'starts_at', 'ends_at', 'position'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field] === '' ? null : $data[$field];
                // A blank name is filled in from the items, never stored empty.
                if ($field === 'name' && $value === null) {
                    continue;
                }
                $attributes[$field] = $value;
            }
        }
        foreach (['wallet_coins_accepted', 'auto_enable', 'auto_disable', 'is_visible'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $attributes[$flag] = (bool) $data[$flag];
            }
        }

        return $attributes;
    }
}
