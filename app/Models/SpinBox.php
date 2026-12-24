<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The treasure box a spin ends in. What is inside is decided here, and shown only when it opens. */
class SpinBox extends Model
{
    public const PRIZE = 'prize';

    public const COINS = 'coins';

    protected $fillable = ['token_hash', 'business_id', 'kind', 'offer_id', 'agains', 'customer_id', 'opened_at', 'expires_at'];

    protected function casts(): array
    {
        return ['agains' => 'integer', 'opened_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    public static function hashOf(string $token): string
    {
        return hash('sha256', $token);
    }

    /** @return BelongsTo<Offer, $this> */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }
}
