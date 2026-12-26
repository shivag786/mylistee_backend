<?php

namespace App\Models;

use App\Models\Concerns\WonByTheDay;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A prize in a game: a dish, or a combo of dishes, at a lower price. Names and
 * prices are kept as they were, so a won prize never changes with the menu.
 */
class GamePrize extends Model
{
    use WonByTheDay;

    public const PRODUCT = 'product';

    public const COMBO = 'combo';

    protected $fillable = ['game_run_id', 'kind', 'items', 'name', 'normal_price', 'price', 'at_layer', 'daily_from', 'daily_to', 'daily_limit'];

    protected function casts(): array
    {
        return ['items' => 'array', 'normal_price' => 'float', 'price' => 'float', 'at_layer' => 'integer', 'daily_limit' => 'integer'];
    }

    protected static function booted(): void
    {
        static::creating(function (GamePrize $prize): void {
            $prize->uuid ??= (string) Str::uuid();
        });
    }

    /** @return BelongsTo<GameRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(GameRun::class, 'game_run_id');
    }

    /** @return HasMany<Reward, $this> */
    public function rewards(): HasMany
    {
        return $this->hasMany(Reward::class);
    }
}
