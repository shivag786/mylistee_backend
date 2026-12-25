<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** One run of a Food Tower game at a shop: 24 or 48 hours, with the shop's prizes. */
class GameRun extends Model
{
    protected $fillable = ['business_id', 'game', 'hours', 'show_prizes', 'message_winners', 'starts_at', 'ends_at', 'created_by'];

    protected function casts(): array
    {
        return [
            'hours' => 'integer',
            'show_prizes' => 'integer',
            'message_winners' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (GameRun $run): void {
            $run->uuid ??= (string) Str::uuid();
        });
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** @return HasMany<GamePrize, $this> */
    public function prizes(): HasMany
    {
        return $this->hasMany(GamePrize::class)->orderBy('id');
    }

    /** Running now. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->where('starts_at', '<=', now())->where('ends_at', '>', now());
    }
}
