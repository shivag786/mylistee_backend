<?php

namespace App\Models;

use App\Enums\OfferStatus;
use App\Enums\OfferType;
use App\Models\Concerns\WonByTheDay;
use App\Services\SpinnerService;
use Database\Factories\OfferFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class Offer extends Model
{
    /** @use HasFactory<OfferFactory> */
    use HasFactory, SoftDeletes, WonByTheDay;

    protected $fillable = [
        'business_id',
        'title',
        'description',
        'type',
        'reward_value',
        'image_path',
        'starts_at',
        'ends_at',
        'live_from',
        'live_until',
        'daily_from',
        'daily_to',
        'daily_limit',
        'total_quantity',
        'remaining_quantity',
        'weight',
        'priority',
        'status',
        'premium_only',
        'visibility',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'type' => OfferType::class,
            'status' => OfferStatus::class,
            'starts_at' => 'date',
            'ends_at' => 'date',
            'live_from' => 'datetime',
            'live_until' => 'datetime',
            'daily_limit' => 'integer',
            'premium_only' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Offer $offer): void {
            if (empty($offer->uuid)) {
                $offer->uuid = (string) Str::uuid();
            }
        });
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** Rewards won from this offer (for analytics — Milestone 12). @return HasMany<Reward, $this> */
    public function rewards(): HasMany
    {
        return $this->hasMany(Reward::class);
    }

    protected function stockLeft(): ?int
    {
        return $this->remaining_quantity === null ? null : max(0, (int) $this->remaining_quantity);
    }

    /** Its last moment: the exact one the shop set, or the end of its last day. */
    public function endMoment(): Carbon
    {
        return $this->live_until?->copy()
            ?? Carbon::parse($this->ends_at->toDateString(), (string) config('app.business_timezone', 'Asia/Kolkata'))->endOfDay();
    }

    /** Not begun yet: its day or its exact time is still to come. */
    private function isAhead(): bool
    {
        return $this->starts_at->toDateString() > SpinnerService::today()->toDateString() || ($this->live_from !== null && $this->live_from->isFuture());
    }

    private function isOver(): bool
    {
        return $this->ends_at->toDateString() < SpinnerService::today()->toDateString() || ($this->live_until !== null && ! $this->live_until->isFuture());
    }

    /** Is the offer currently live (active, in date window, in stock)? */
    public function isLive(): bool
    {
        if ($this->status !== OfferStatus::Active) {
            return false;
        }
        if ($this->isAhead() || $this->isOver()) {
            return false;
        }

        return $this->remaining_quantity === null || $this->remaining_quantity > 0;
    }

    /**
     * Effective status for display (document/phase/07 §Offer Performance):
     * archived → scheduled → expired → sold_out → active.
     */
    public function effectiveStatus(): string
    {
        if ($this->status === OfferStatus::Archived) {
            return 'archived';
        }
        if ($this->isAhead()) {
            return 'scheduled';
        }
        if ($this->isOver()) {
            return 'expired';
        }
        if ($this->remaining_quantity !== null && $this->remaining_quantity <= 0) {
            return 'sold_out';
        }

        return 'active';
    }

    /** Offers that count against the free-plan "active offers" limit. */
    public function scopeCountsAsActive(Builder $query): Builder
    {
        return $query->where('status', OfferStatus::Active->value)
            ->whereDate('ends_at', '>=', SpinnerService::today()->toDateString())
            ->where(fn (Builder $q) => $q->whereNull('live_until')->orWhere('live_until', '>', now()));
    }

    /** Offers on the wheel's list now, whatever their hours of the day (WonByTheDay). */
    public function scopeLive(Builder $query): Builder
    {
        $today = SpinnerService::today()->toDateString();

        return $query->where('status', OfferStatus::Active->value)
            ->where('visibility', 'public')
            ->whereDate('starts_at', '<=', $today)
            ->whereDate('ends_at', '>=', $today)
            ->where(fn (Builder $q) => $q->whereNull('live_from')->orWhere('live_from', '<=', now()))
            ->where(fn (Builder $q) => $q->whereNull('live_until')->orWhere('live_until', '>', now()))
            ->where(function (Builder $q): void {
                $q->whereNull('remaining_quantity')->orWhere('remaining_quantity', '>', 0);
            });
    }
}
