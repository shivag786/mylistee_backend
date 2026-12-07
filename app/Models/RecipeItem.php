<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How much of one raw material one plate of a dish uses, in the material's
 * unit. `variant_id` is the dish's size it is for; null = the dish's own
 * recipe, used for every size without one of its own.
 */
class RecipeItem extends Model
{
    protected $fillable = ['product_id', 'raw_material_id', 'variant_id', 'quantity'];

    protected function casts(): array
    {
        return ['quantity' => 'float'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<RawMaterial, $this> */
    public function material(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class, 'raw_material_id');
    }
}
