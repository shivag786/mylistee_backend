<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** One cake in a shop's design gallery (photo, who it suits, decoration charge). */
class CakeDesign extends Model
{
    public const OCCASIONS = ['birthday', 'kids', 'anniversary', 'wedding', 'festival', 'office', 'other'];

    public const FOR_WHOM = ['girl', 'boy', 'woman', 'man', 'couple', 'anyone'];

    protected $fillable = [
        'business_id', 'name', 'image_path', 'thumb_path', 'occasions', 'for_whom', 'extra', 'min_weight',
        'style', 'shape', 'active', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'occasions' => 'array',
            'for_whom' => 'array',
            'extra' => 'float',
            'min_weight' => 'float',
            'active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CakeDesign $d): void {
            if (empty($d->uuid)) {
                $d->uuid = (string) Str::uuid();
            }
        });
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
