<?php

namespace App\Models;

use App\Enums\ServiceType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A business's service configuration (hasOne). `modes` lists the enabled
 * ServiceType values; absent row ⇒ pickup-only. See Business::serviceModes().
 */
class BusinessServiceSetting extends Model
{
    /** Take the whole total online. */
    public const PAYMENT_FULL = 'full';

    /** Take `partial_percent` of the total online, the rest at the counter. */
    public const PAYMENT_PARTIAL = 'partial';

    /** Lowest up-front share a shop can ask for, so "partial" means something. */
    public const PARTIAL_MIN = 10;

    /** Highest -- at 100 it is just "full" by another name. */
    public const PARTIAL_MAX = 90;

    /** A cafe or restaurant with tables: dine-in, table QRs, table booking. */
    public const LAYOUT_TABLES = 'tables';

    /** A stall, cart or vending-zone counter: no tables, pickup with a token. */
    public const LAYOUT_COUNTER = 'counter';

    /** Shortest and longest making time a shop can set or promise. */
    public const PREP_MIN = 1;

    public const PREP_MAX = 180;

    protected $fillable = [
        'business_id',
        'modes',
        'default_mode',
        'delivery_fee',
        'payment_mode',
        'partial_percent',
        'cod_enabled',
        'upi_enabled',
        'upi_auto_paid',
        'repeat_minutes',
        'layout',
        'prep_minutes',
        'show_countdown',
        'pickup_later',
        'late_ring',
        'shop_timer',
        'upsell',
        'wait_items',
    ];

    /** Kinds of suggestion a shop can switch off (all on by default). */
    public const UPSELL_KINDS = ['addons', 'upgrade', 'pairs', 'together', 'target', 'wait'];

    protected function casts(): array
    {
        return [
            'modes' => 'array',
            'delivery_fee' => 'decimal:2',
            'partial_percent' => 'integer',
            'cod_enabled' => 'boolean',
            'upi_enabled' => 'boolean',
            'upi_auto_paid' => 'boolean',
            'repeat_minutes' => 'integer',
            'prep_minutes' => 'integer',
            'show_countdown' => 'boolean',
            'pickup_later' => 'boolean',
            'late_ring' => 'boolean',
            'shop_timer' => 'boolean',
            'upsell' => 'array',
            'wait_items' => 'array',
        ];
    }

    /** A stall or cart: no tables, so no dine-in and nothing to book. */
    public function isCounter(): bool
    {
        return $this->layout === self::LAYOUT_COUNTER;
    }

    /** The usual making time, kept inside the allowed range. */
    public function prepMinutes(): int
    {
        return max(self::PREP_MIN, min(self::PREP_MAX, (int) ($this->prep_minutes ?: 15)));
    }

    /** For how long a second order joins the first bill; 0 is never. */
    public function repeatMinutes(): int
    {
        return (int) ($this->repeat_minutes ?? config('orders.repeat.minutes'));
    }

    /** @return array<string, bool> each suggestion kind on or off */
    public function upsellSwitches(): array
    {
        $saved = (array) ($this->upsell ?? []);
        $out = [];
        foreach (self::UPSELL_KINDS as $kind) {
            $out[$kind] = (bool) ($saved[$kind] ?? true);
        }

        return $out;
    }

    public function isPartial(): bool
    {
        return $this->payment_mode === self::PAYMENT_PARTIAL;
    }

    /**
     * How much of an order's total is taken online.
     *
     * Rounded to the rupee, up: the up-front share is a deposit, and a deposit of
     * 59.40 is a number nobody wants to see on a UPI screen. Rounding up rather
     * than to nearest keeps it from ever falling under the percentage the shop
     * asked for. Never more than the total itself.
     */
    public function onlinePortion(float $total): float
    {
        if (! $this->isPartial()) {
            return round($total, 2);
        }

        $percent = max(self::PARTIAL_MIN, min(self::PARTIAL_MAX, (int) $this->partial_percent));

        return min(round($total, 2), (float) ceil($total * $percent / 100));
    }

    /**
     * Enabled modes as ServiceType enums, always including Pickup as a floor.
     * A stall or cart has no tables, so never dine-in.
     */
    public function enabledTypes(): array
    {
        $types = [];
        foreach ((array) $this->modes as $value) {
            $type = ServiceType::tryFrom((string) $value);
            if ($type === ServiceType::DineIn && $this->isCounter()) {
                continue;
            }
            if ($type !== null) {
                $types[$type->value] = $type;
            }
        }
        $types[ServiceType::Pickup->value] ??= ServiceType::Pickup;

        return array_values($types);
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
