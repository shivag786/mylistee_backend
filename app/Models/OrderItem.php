<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line item within an order (Phase 7.5). Name + unit price are snapshots.
 */
class OrderItem extends Model
{
    protected $fillable = [
        'order_id',
        'product_id',
        'combo_id',
        'promotion_id',
        'item_type',
        'name',
        'options',
        'note',
        'raw_per_unit',
        'unit_price',
        'tax_rate',
        'taxable_value',
        'tax_amount',
        'quantity',
        'coins_earned',
        'kot_no',
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'options' => 'array',
            'raw_per_unit' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // Food on a new bill goes in its first KOT.
        static::creating(function (OrderItem $item): void {
            $item->kot_no ??= 1;
        });
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function lineTotal(): float
    {
        return (float) $this->unit_price * $this->quantity;
    }
}
