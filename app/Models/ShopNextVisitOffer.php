<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A shop's next-visit offer: after every POS bill with a mobile number, the
 * customer gets a one-time code on WhatsApp (when `active`), valid for
 * `valid_days`. The shop pays for the message from its WhatsApp credits.
 */
class ShopNextVisitOffer extends Model
{
    protected $fillable = ['business_id', 'active', 'discount_type', 'value', 'max_off', 'min_bill', 'min_order', 'valid_days'];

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

    /** "10% off up to ₹50". */
    public function label(): string
    {
        return RewardRule::label($this->discount_type, (float) $this->value, $this->max_off !== null ? (float) $this->max_off : null);
    }
}
