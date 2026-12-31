<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single product within a combo (Phase 7.3).
 */
class ComboItem extends Model
{
    protected $fillable = [
        'combo_id',
        'product_id',
        'variant_id',
        'quantity',
    ];

    /** @return BelongsTo<Combo, $this> */
    public function combo(): BelongsTo
    {
        return $this->belongsTo(Combo::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** The size picked for the combo, or null: the dish has none, or it has left the menu. @return array<string, mixed>|null */
    public function variant(): ?array
    {
        return $this->variant_id === null
            ? null
            : collect($this->product?->variants() ?? [])->firstWhere('id', $this->variant_id);
    }

    /** "Momos (Half)", or the plain dish name. */
    public function label(): ?string
    {
        $variant = $this->variant();

        return $variant === null ? $this->product?->name : $this->product->name.' ('.Product::variantLabel($variant).')';
    }

    /** Menu price of one, in the picked size, before any running offer. */
    public function unitPrice(): float
    {
        $variant = $this->variant();

        return $variant === null
            ? (float) ($this->product?->selling_price ?? 0)
            : $this->product->applyDiscount((float) $variant['price']);
    }
}
