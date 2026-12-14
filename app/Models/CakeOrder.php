<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A custom cake a customer asked a shop to make. Flow:
 * requested → accepted (shop set the price) → confirmed (advance paid or not
 * needed) → making → ready → completed. Or declined / cancelled.
 */
class CakeOrder extends Model
{
    public const STATUSES = ['requested', 'accepted', 'confirmed', 'making', 'ready', 'completed', 'declined', 'cancelled'];

    /** Orders that take one of the day's cake places. */
    public const BOOKED = ['accepted', 'confirmed', 'making', 'ready', 'completed'];

    /** Orders still in play (not finished, not dropped). */
    public const OPEN = ['requested', 'accepted', 'confirmed', 'making', 'ready'];

    public const OCCASIONS = ['birthday', 'kids', 'anniversary', 'wedding', 'festival', 'office', 'other'];

    public const FOR_WHOM = ['girl', 'boy', 'woman', 'man', 'couple', 'family', 'anyone'];

    protected $fillable = [
        'number', 'kind', 'people', 'balance_paid_at', 'business_id', 'customer_id', 'design_id', 'design_name', 'name', 'phone', 'occasion', 'for_whom',
        'age', 'flavour', 'weight', 'eggless', 'style', 'shape', 'extras', 'message', 'print_photo_path', 'photos',
        'note', 'fulfilment', 'address', 'due_date', 'slot', 'due_at', 'breakdown', 'estimate', 'price',
        'delivery_fee', 'price_changed', 'advance_amount', 'advance_status', 'advance_method', 'balance_method',
        'status', 'reason', 'finished_photo_path', 'finished_thumb_path', 'reaction', 'change_note', 'source',
        'accepted_at', 'confirmed_at', 'ready_at', 'completed_at', 'edited_at',
    ];

    protected function casts(): array
    {
        return [
            'age' => 'integer',
            'weight' => 'float',
            'people' => 'integer',
            'balance_paid_at' => 'datetime',
            'eggless' => 'boolean',
            'extras' => 'array',
            'photos' => 'array',
            'due_date' => 'date:Y-m-d',
            'due_at' => 'datetime',
            'breakdown' => 'array',
            'estimate' => 'float',
            'price' => 'float',
            'delivery_fee' => 'float',
            'price_changed' => 'boolean',
            'advance_amount' => 'float',
            'accepted_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'ready_at' => 'datetime',
            'completed_at' => 'datetime',
            'edited_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CakeOrder $o): void {
            if (empty($o->uuid)) {
                $o->uuid = (string) Str::uuid();
            }
        });
    }

    public function code(): string
    {
        return 'C-'.$this->number;
    }

    /** What the customer still owes (final price, or the estimate before the shop sets one). */
    public function total(): float
    {
        return (float) ($this->price ?? $this->estimate);
    }

    public function balance(): float
    {
        if ($this->balance_paid_at !== null) {
            return 0.0;
        }
        $paid = $this->advance_status === 'paid' ? $this->advance_amount : 0;

        return round(max(0, $this->total() - $paid), 2);
    }

    public function scopeBooked(Builder $q): Builder
    {
        return $q->whereIn('status', self::BOOKED);
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** @return BelongsTo<User, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    /** @return BelongsTo<CakeDesign, $this> */
    public function design(): BelongsTo
    {
        return $this->belongsTo(CakeDesign::class, 'design_id');
    }
}
