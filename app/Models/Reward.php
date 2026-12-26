<?php

namespace App\Models;

use App\Enums\RewardStatus;
use App\Services\GameSetupService;
use Database\Factories\RewardFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class Reward extends Model
{
    /** @use HasFactory<RewardFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'customer_id',
        'business_id',
        'offer_id',
        'game_prize_id',
        'code',
        'title',
        'reward_value',
        'type',
        'normal_price',
        'pay_price',
        'status',
        'won_at',
        'expires_at',
        'reminded_at',
        'redeemed_at',
        'redeemed_by',
    ];

    protected function casts(): array
    {
        return [
            'status' => RewardStatus::class,
            'normal_price' => 'float',
            'pay_price' => 'float',
            'won_at' => 'datetime',
            'expires_at' => 'datetime',
            'reminded_at' => 'datetime',
            'redeemed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Reward $reward): void {
            if (empty($reward->uuid)) {
                $reward->uuid = (string) Str::uuid();
            }
            if (empty($reward->code)) {
                $reward->code = self::generateCode();
            }
        });
    }

    /**
     * Counter-friendly 6-digit numeric PIN. Easy to read off a phone and type on
     * a numpad; uniqueness is guaranteed by a collision check. A leading zero is
     * allowed (the column is a string), so the full 100000–999999-ish space
     * minus the first digit is available; we keep it strictly 6 digits.
     */
    public static function generateCode(): string
    {
        do {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        } while (self::where('code', $code)->exists());

        return $code;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** True when the reward can still be redeemed. */
    public function isRedeemable(): bool
    {
        return $this->status === RewardStatus::Active && ! $this->isExpired();
    }

    /** Over, but not for long: the shop may still give it. */
    public function canGiveLate(): bool
    {
        return $this->status !== RewardStatus::Redeemed && $this->isExpired()
            && $this->expires_at->copy()->addHours((int) config('customer_offers.give_after_hours'))->isFuture();
    }

    /** @return BelongsTo<User, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** @return BelongsTo<Offer, $this> */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    /** The game prize it is, when it was won in a tower game. @return BelongsTo<GamePrize, $this> */
    public function gamePrize(): BelongsTo
    {
        return $this->belongsTo(GamePrize::class);
    }

    public function scopeForCustomer(Builder $query, int $customerId): Builder
    {
        return $query->where('customer_id', $customerId);
    }

    /** Won on the wheel or in a game, not bought with coins. */
    public function scopeFromPlay(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNotNull('offer_id')->orWhereNotNull('game_prize_id'));
    }

    /** Won on the wheel (`spin`) or in one of the tower games. */
    public function scopeWonIn(Builder $query, string $game): Builder
    {
        return $game === GameSetupService::SPIN
            ? $query->whereNotNull('offer_id')
            : $query->whereHas('gamePrize.run', fn (Builder $q) => $q->where('game', $game));
    }

    /** Can still be used right now. */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->where('status', RewardStatus::Active->value)
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', Carbon::now()));
    }

    /** Flip still-active-but-past-expiry rewards to Expired (lazy sweep). */
    public function scopeStale(Builder $query): Builder
    {
        return $query->where('status', RewardStatus::Active->value)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', Carbon::now());
    }
}
