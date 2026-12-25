<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One play of a game, by anyone. What it earned is given after sign-in, by its token. */
class GamePlay extends Model
{
    protected $fillable = [
        'token_hash', 'business_id', 'game_run_id', 'game', 'customer_id', 'layers', 'won',
        'prize_ids', 'coins', 'finished_at', 'claimed_at', 'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'layers' => 'integer',
            'won' => 'boolean',
            'prize_ids' => 'array',
            'coins' => 'integer',
            'finished_at' => 'datetime',
            'claimed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public static function hashOf(string $token): string
    {
        return hash('sha256', $token);
    }

    /** @return BelongsTo<GameRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(GameRun::class, 'game_run_id');
    }
}
