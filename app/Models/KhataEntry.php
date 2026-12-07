<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One line in a shop's khata (udhaar book), kept by the customer's mobile.
 * `credit` = the customer owes this much more; `payment` = they paid it back.
 */
class KhataEntry extends Model
{
    public const CREDIT = 'credit';

    public const PAYMENT = 'payment';

    protected $fillable = [
        'business_id', 'phone', 'name', 'type', 'amount', 'method', 'order_id', 'cash_movement_id', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::creating(function (KhataEntry $row): void {
            if (empty($row->uuid)) {
                $row->uuid = (string) Str::uuid();
            }
        });
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
