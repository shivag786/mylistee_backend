<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * A dining table for a business. A dine-in order may bind to one (or to none —
 * "order to the waiter"). The QR is derived, not stored: {profile}?table={uuid}.
 */
class BusinessTable extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'business_id',
        'area_id',
        'label',
        'capacity',
        'shape',
        'pos_x',
        'pos_y',
        'rotation',
        'tags',
        'bookable',
        'sort_order',
        'scan_count',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'pos_x' => 'float',
            'pos_y' => 'float',
            'rotation' => 'integer',
            'tags' => 'array',
            'bookable' => 'boolean',
            'sort_order' => 'integer',
            'scan_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (BusinessTable $table): void {
            if (empty($table->uuid)) {
                $table->uuid = (string) Str::uuid();
            }
        });
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * The area (café floor, rooftop…) it stands in on the floor plan.
     *
     * @return BelongsTo<BusinessArea, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(BusinessArea::class, 'area_id');
    }
}
