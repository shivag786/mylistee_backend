<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Something the kitchen buys and uses up (rice, paneer, oil), counted in one
 * unit. Dishes' recipes take it off the stock as they sell; purchases add to
 * it. Stock may go below zero: a sale is never refused for raw stock.
 */
class RawMaterial extends Model
{
    /** Stock units; a recipe or purchase may use any unit of the same kind. */
    public const UNITS = ['kg', 'g', 'l', 'ml', 'pcs', 'pack'];

    protected $fillable = ['business_id', 'name', 'unit', 'stock_qty', 'low_stock_at', 'cost_per_unit', 'is_active'];

    protected $attributes = ['stock_qty' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'stock_qty' => 'float',
            'low_stock_at' => 'float',
            'cost_per_unit' => 'float',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (RawMaterial $material): void {
            if (empty($material->uuid)) {
                $material->uuid = (string) Str::uuid();
            }
        });
    }

    /** At or under the owner's alert level. */
    public function isLow(): bool
    {
        return $this->low_stock_at !== null && $this->stock_qty <= $this->low_stock_at;
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** @return HasMany<RecipeItem, $this> */
    public function recipeItems(): HasMany
    {
        return $this->hasMany(RecipeItem::class);
    }

    /** @return HasMany<RawMaterialMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(RawMaterialMovement::class);
    }
}
