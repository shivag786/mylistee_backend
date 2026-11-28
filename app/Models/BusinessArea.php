<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** One part of a shop's floor plan: café floor, rooftop, garden, hall… */
class BusinessArea extends Model
{
    public const KINDS = ['indoor', 'rooftop', 'garden', 'hall', 'private', 'terrace'];

    protected $fillable = ['business_id', 'name', 'kind', 'width', 'height', 'sort_order', 'active'];

    protected function casts(): array
    {
        return ['width' => 'integer', 'height' => 'integer', 'sort_order' => 'integer', 'active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::creating(function (BusinessArea $a): void {
            if (empty($a->uuid)) {
                $a->uuid = (string) Str::uuid();
            }
        });
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** @return HasMany<BusinessTable, $this> */
    public function tables(): HasMany
    {
        return $this->hasMany(BusinessTable::class, 'area_id')->orderBy('sort_order')->orderBy('id');
    }
}
