<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A shop's next-visit offer: after every POS bill with a mobile number, the
 * customer gets a one-time code on WhatsApp (when `active`), valid for
 * `valid_days`. The shop pays for the message from its WhatsApp credits.
 */
class ShopNextVisitOffer extends Model
{
    protected $fillable = ['business_id', 'active', 'discount_type', 'value', 'max_off', 'min_bill', 'min_order', 'valid_days', 'coupon_id'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'value' => 'decimal:2',
            'max_off' => 'decimal:2',
            'min_bill' => 'decimal:2',
            'min_order' => 'decimal:2',
            'valid_days' => 'integer',
        ];
    }

    /** One of the shop's own coupons whose terms each next-visit code copies. */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /** The chosen coupon, when it can still be given (on, not expired, not used up). */
    public function liveCoupon(): ?Coupon
    {
        $coupon = $this->coupon_id ? $this->coupon : null;

        return $coupon !== null && $coupon->business_id === $this->business_id && $coupon->isLive() ? $coupon : null;
    }

    /** "10% off up to ₹50" — from the chosen coupon when there is one. */
    public function label(): string
    {
        $coupon = $this->liveCoupon();
        if ($coupon !== null) {
            return $coupon->label();
        }

        return RewardRule::label($this->discount_type, (float) $this->value, $this->max_off !== null ? (float) $this->max_off : null);
    }
}
