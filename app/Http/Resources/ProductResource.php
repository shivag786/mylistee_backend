<?php

namespace App\Http\Resources;

use App\Enums\FoodType;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $mrp = $this->mrp !== null ? (float) $this->mrp : null;
        $selling = (float) $this->selling_price;
        $foodType = $this->food_type instanceof FoodType ? $this->food_type->value : $this->food_type;

        // "Most ordered" social proof — present only when the count was loaded
        // (public menu). null elsewhere so owner/admin payloads stay unaffected.
        $orderCount = $this->resource->getAttribute('order_count');
        $orderCount = $orderCount !== null ? (int) $orderCount : null;

        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'description' => $this->description,
            'ingredients' => $this->ingredients,
            'imageUrl' => $this->image_path ? Storage::disk('public')->url($this->image_path) : null,
            'gallery' => ProductImageResource::collection($this->whenLoaded('images')),
            'categoryId' => $this->whenLoaded('category', fn () => $this->category?->uuid),
            'categoryName' => $this->whenLoaded('category', fn () => $this->category?->name),
            'mrp' => $mrp,
            'sellingPrice' => $selling,
            'taxRate' => $this->tax_rate !== null ? (float) $this->tax_rate : null,
            'discountPercent' => $mrp !== null && $mrp > $selling ? (int) round(($mrp - $selling) / $mrp * 100) : 0,
            // Effective price after the best active promotion (Phase 7.2b) — only
            // when promotions are loaded, so the base resource stays cheap.
            'effectivePrice' => $this->whenLoaded('promotions', fn () => $this->effectivePrice()),
            'activeOffer' => $this->whenLoaded('promotions', function () {
                $promotion = $this->activePromotion();

                return $promotion === null ? null : [
                    'id' => $promotion->uuid,
                    'name' => $promotion->name,
                    'type' => $promotion->promotion_type->value,
                ];
            }),
            // Any active promotion (incl. BOGO / quantity discounts that don't
            // change the unit price) with its type + a short display label, so the
            // customer menu can surface every offer type.
            'promo' => $this->whenLoaded('promotions', function () {
                $promotion = $this->activeDisplayPromotion();

                return $promotion === null ? null : [
                    'name' => $promotion->name,
                    'type' => $promotion->promotion_type->value,
                    'typeLabel' => $promotion->promotion_type->label(),
                    'label' => $this->offerLabel($promotion),
                    // Drives the menu countdown; only when it switches itself off.
                    'endsAt' => $promotion->countdownEnd()?->toIso8601String(),
                    'window' => $promotion->dailyWindowLabel(),
                ];
            }),
            // Sizes carry their price after the product's own discount; any
            // running promotion comes off at checkout, as for the plain price.
            'variants' => array_map(fn (array $v): array => [
                'id' => $v['id'],
                'type' => $v['type'] ?? null,
                'name' => $v['name'] ?? '',
                'qty' => $v['qty'] ?? null,
                'label' => Product::variantLabel($v),
                'price' => (float) $v['price'],
                'sellingPrice' => $this->applyDiscount((float) $v['price']),
                // After today's offer, as the dish's own effectivePrice.
                'effectivePrice' => $this->whenLoaded('promotions', fn () => $this->priceFor($v['id'])),
            ], $this->variants()),
            'addons' => array_map(fn (array $a): array => [
                'id' => $a['id'],
                'name' => $a['name'],
                'price' => (float) $a['price'],
            ], $this->addons()),
            'discount' => $this->discount(),
            'foodType' => $foodType,
            'availableFrom' => $this->available_from,
            'availableTo' => $this->available_to,
            'prepMinutes' => $this->prep_minutes,
            'isTodaysSpecial' => (bool) $this->is_todays_special,
            'isBestseller' => (bool) $this->is_bestseller,
            'posFavourite' => (bool) $this->pos_favourite,
            'isRecommended' => (bool) $this->is_recommended,
            'orderCount' => $orderCount,
            'isPopular' => $orderCount !== null && $orderCount >= (int) config('orders.popular.threshold', 5),
            'inStock' => (bool) $this->in_stock,
            // Units left, or null when the shop doesn't count this product.
            'stockQty' => $this->stock_qty,
            'isVisible' => (bool) $this->is_visible,
            'position' => (int) $this->position,
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
