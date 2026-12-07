<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One change to a raw material's stock, in its unit: + came in, - went out.
 * Types: opening, purchase, sale (an order used it), return (a cancelled or
 * reduced order gave it back), wastage, adjust (a stock count).
 */
class RawMaterialMovement extends Model
{
    public const UPDATED_AT = null;

    /** Entered by hand, so they can be undone (the newest one only). */
    public const MANUAL = ['opening', 'purchase', 'wastage', 'adjust'];

    protected $fillable = [
        'business_id', 'raw_material_id', 'type', 'quantity', 'balance_after', 'amount', 'supplier', 'note',
        'prev_cost_per_unit', 'order_id', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'balance_after' => 'float',
            'amount' => 'float',
            'prev_cost_per_unit' => 'float',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (RawMaterialMovement $row): void {
            if (empty($row->uuid)) {
                $row->uuid = (string) Str::uuid();
            }
        });
    }

    /** @return BelongsTo<RawMaterial, $this> */
    public function material(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class, 'raw_material_id');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
