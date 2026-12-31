<?php

namespace App\Models;

use App\Enums\PromotionStatus;
use App\Enums\PromotionType;
use Database\Factories\PromotionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A promotion in the one engine (Phase 7.2b, 07A). Pricing rules read from
 * `config`; the object knows whether it is currently active and how much it
 * discounts a given base price.
 */
class Promotion extends Model
{
    /** @use HasFactory<PromotionFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'business_id',
        'product_id',
        'promotion_type',
        'name',
        'config',
        'status',
        'starts_at',
        'ends_at',
        'daily_start_time',
        'daily_end_time',
        'auto_start',
        'auto_stop',
        'priority',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'promotion_type' => PromotionType::class,
            'status' => PromotionStatus::class,
            'config' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'auto_start' => 'boolean',
            'auto_stop' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Promotion $promotion): void {
            if (empty($promotion->uuid)) {
                $promotion->uuid = (string) Str::uuid();
            }
        });
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Is the promotion live right now? Requires Running status, an in-range date
     * window, and (for happy-hour style promotions) the current time inside the
     * daily window.
     */
    public function isActiveNow(?Carbon $now = null): bool
    {
        $now ??= Carbon::now();

        if ($this->status !== PromotionStatus::Running) {
            return false;
        }
        if ($this->starts_at !== null && $now->lt($this->starts_at)) {
            return false;
        }
        if ($this->ends_at !== null && $now->gt($this->ends_at)) {
            return false;
        }

        return $this->withinDailyWindow($now);
    }

    /**
     * When the running offer stops, for the customer's countdown: today's end
     * of a happy-hour window, else the end date if it switches itself off.
     */
    public function countdownEnd(?Carbon $now = null): ?Carbon
    {
        $now ??= Carbon::now();
        if ($this->daily_start_time !== null && $this->daily_end_time !== null) {
            $end = Carbon::parse($now->toDateString().' '.$this->normaliseTime($this->daily_end_time), $now->getTimezone());

            return $this->ends_at !== null && $this->ends_at->lt($end) ? $this->ends_at : $end;
        }

        return $this->auto_stop ? $this->ends_at : null;
    }

    /** "4:00 PM – 6:00 PM" for a daily window, else null. */
    public function dailyWindowLabel(): ?string
    {
        if ($this->daily_start_time === null || $this->daily_end_time === null) {
            return null;
        }
        $fmt = fn ($t) => Carbon::createFromFormat('H:i:s', $this->normaliseTime($t))->format('g:i A');

        return $fmt($this->daily_start_time).' – '.$fmt($this->daily_end_time);
    }

    /** True when no daily window is set, or `now` falls inside it. */
    public function withinDailyWindow(Carbon $now): bool
    {
        // Optional weekdays (["mon","tue",…], e.g. from an AI offer); empty = every day.
        $days = $this->config['days'] ?? null;
        $today = strtolower($now->copy()->setTimezone(config('app.business_timezone', 'Asia/Kolkata'))->format('D'));
        if (is_array($days) && $days !== [] && ! in_array($today, $days, true)) {
            return false;
        }

        if ($this->daily_start_time === null || $this->daily_end_time === null) {
            return true;
        }

        $current = $now->format('H:i:s');
        $start = $this->normaliseTime($this->daily_start_time);
        $end = $this->normaliseTime($this->daily_end_time);

        // Same-day window (e.g. 15:00–18:00). Overnight windows aren't supported yet.
        return $current >= $start && $current <= $end;
    }

    /**
     * The sizes it is on ("Full" only); empty = the whole dish.
     *
     * @return list<string>
     */
    public function variantIds(): array
    {
        return array_values($this->config['variant_ids'] ?? []);
    }

    /** Is it on this size? One for the whole dish is on every size. */
    public function covers(?string $variantId): bool
    {
        $ids = $this->variantIds();

        return $ids === [] || ($variantId !== null && in_array($variantId, $ids, true));
    }

    /**
     * How much this promotion reduces `$base` (a unit price). Cart-level types
     * (BOGO / quantity discount) don't change unit price and return 0.
     */
    public function discountAmount(float $base): float
    {
        if (! $this->promotion_type->affectsUnitPrice()) {
            return 0.0;
        }

        $config = $this->config ?? [];
        $type = $config['discount_type'] ?? 'percentage';
        $value = (float) ($config['value'] ?? 0);

        $discount = $type === 'flat' ? $value : $base * ($value / 100);

        return (float) max(0, min($discount, $base));
    }

    /**
     * A short, customer-facing label describing the offer — e.g. "20% OFF",
     * "₹50 OFF", "Buy 1 Get 1", "Buy 2+ · ₹50 off". Covers every type, including
     * BOGO / quantity discounts that don't change the unit price.
     */
    public function displayLabel(): string
    {
        $config = $this->config ?? [];
        $num = fn (float $n): string => rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');

        $discountType = $config['discount_type'] ?? 'percentage';
        $value = (float) ($config['value'] ?? 0);
        $amount = $discountType === 'flat' ? '₹'.$num($value).' off' : $num($value).'% off';

        return match ($this->promotion_type) {
            PromotionType::Percentage => $num($value).'% OFF',
            PromotionType::Flat => '₹'.$num($value).' OFF',
            PromotionType::Bogo => 'Buy '.(int) ($config['buy_qty'] ?? 1).' Get '.(int) ($config['get_qty'] ?? 1),
            PromotionType::QuantityDiscount => 'Buy '.(int) ($config['min_qty'] ?? 2).'+ · '.$amount,
            PromotionType::HappyHour => 'Happy hour · '.$amount,
            PromotionType::FlashSale => 'Flash sale · '.$amount,
            PromotionType::Weekend => 'Weekend · '.$amount,
            PromotionType::Festival => 'Festival · '.$amount,
        };
    }

    private function normaliseTime(string $time): string
    {
        // Accept "H:i" or "H:i:s"; compare as "H:i:s".
        return strlen($time) === 5 ? $time.':00' : $time;
    }

    /**
     * The status the schedule implies right now. Statuses are advanced by the
     * `promotions:tick` command; where that cron isn't running (or hasn't yet
     * this minute), a finished offer would still read "running". This doesn't
     * wait for it.
     */
    public function effectiveStatus(?Carbon $now = null): PromotionStatus
    {
        $now ??= Carbon::now();
        $live = in_array($this->status, [PromotionStatus::Running, PromotionStatus::Scheduled], true);

        if ($live && $this->auto_stop && $this->ends_at !== null && $now->gt($this->ends_at)) {
            return PromotionStatus::Expired;
        }
        if ($this->status === PromotionStatus::Scheduled && $this->auto_start
            && ($this->starts_at === null || $now->gte($this->starts_at))) {
            return PromotionStatus::Running;
        }

        return $this->status;
    }
}
