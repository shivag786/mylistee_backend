<?php

namespace App\Http\Resources;

use App\Models\ComboItem;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * @mixin ComboItem
 */
class ComboItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $product = $this->product;

        return [
            'productId' => $product?->uuid,
            'variant' => $this->variant_id,
            // The size on its own, for a small tag beside the name.
            'size' => ($size = $this->variant()) !== null ? Product::variantLabel($size) : null,
            // With the size, so every screen says what is really inside: "Momos (Full)".
            'name' => $product === null ? null : $this->resource->label(),
            'imageUrl' => $product?->image_path ? Storage::disk('public')->url($product->image_path) : null,
            'sellingPrice' => $product !== null ? $this->unitPrice() : null,
            'quantity' => (int) $this->quantity,
        ];
    }
}
