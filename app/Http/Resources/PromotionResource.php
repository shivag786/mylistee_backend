<?php

namespace App\Http\Resources;

use App\Enums\PromotionType;
use App\Models\Product;
use App\Models\Promotion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * @mixin Promotion
 */
class PromotionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $type = $this->promotion_type instanceof PromotionType ? $this->promotion_type : null;
        $status = $this->effectiveStatus()->value;
        $config = $this->config ?? [];

        return [
            'id' => $this->uuid,
            'name' => $this->name,
            'type' => $type?->value ?? $this->promotion_type,
            'typeLabel' => $type?->label(),
            'status' => $status,
            'productId' => $this->whenLoaded('product', fn () => $this->product?->uuid),
            'productName' => $this->whenLoaded('product', fn () => $this->product?->name),
            'productImage' => $this->whenLoaded(
                'product',
                fn () => $this->product?->image_path
                    ? Storage::disk('public')->url($this->product->image_path)
                    : null,
            ),
            // The sizes it is on; empty = the whole dish.
            'variants' => $this->variantIds(),
            'sizeNames' => $this->whenLoaded('product', fn () => $this->product?->offerSizes($this->resource) ?? []),
            // Every size of the dish, to choose from when it is edited.
            'productSizes' => $this->whenLoaded('product', fn () => array_map(fn (array $v): array => [
                'id' => $v['id'],
                'label' => Product::variantLabel($v),
                'price' => $this->product->applyDiscount((float) $v['price']),
            ], $this->product?->variants() ?? [])),
            'discountType' => $config['discount_type'] ?? null,
            'value' => isset($config['value']) ? (float) $config['value'] : null,
            'buyQty' => $config['buy_qty'] ?? null,
            'getQty' => $config['get_qty'] ?? null,
            'minQty' => $config['min_qty'] ?? null,
            'startsAt' => $this->starts_at?->toIso8601String(),
            'endsAt' => $this->ends_at?->toIso8601String(),
            'dailyStartTime' => $this->daily_start_time,
            'dailyEndTime' => $this->daily_end_time,
            'autoStart' => (bool) $this->auto_start,
            'autoStop' => (bool) $this->auto_stop,
            'priority' => (int) $this->priority,
            'isActiveNow' => $this->isActiveNow(),
            'createdAt' => $this->created_at?->toIso8601String(),
        ];
    }
}
