<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

/** A table booked from home (or added by the shop for a phone / walk-in guest). */
class TableBooking extends Model
{
    /** Statuses that hold the table. */
    public const HOLDING = ['pending', 'confirmed', 'seated'];

    public const STATUSES = ['pending', 'confirmed', 'declined', 'cancelled', 'seated', 'completed', 'no_show'];

    public const OCCASIONS = ['birthday', 'anniversary', 'date', 'family', 'office', 'other'];

    protected $fillable = [
        'business_id', 'customer_id', 'area_id', 'name', 'phone', 'guests', 'starts_at', 'ends_at', 'occasion',
        'occasion_note', 'addons', 'addons_total', 'request', 'status', 'advance_amount', 'advance_status',
        'source', 'created_by', 'reason', 'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'guests' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'addons' => 'array',
            'addons_total' => 'float',
            'advance_amount' => 'float',
            'decided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (TableBooking $b): void {
            if (empty($b->uuid)) {
                $b->uuid = (string) Str::uuid();
            }
            if (empty($b->code)) {
                $b->code = strtoupper(Str::random(6));
            }
        });
    }

    /** Bookings that still hold their tables. */
    public function scopeHolding(Builder $q): Builder
    {
        return $q->whereIn('status', self::HOLDING);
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

    /** @return BelongsTo<BusinessArea, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(BusinessArea::class, 'area_id');
    }

    /** @return BelongsToMany<BusinessTable, $this> */
    public function tables(): BelongsToMany
    {
        return $this->belongsToMany(BusinessTable::class, 'table_booking_tables', 'table_booking_id', 'business_table_id');
    }
}
