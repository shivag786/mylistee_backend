<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A shop's Razorpay Route linked account: where the shop's share of every
 * online payment is sent. Holds the ids and the status Razorpay reports, and
 * only the last four digits of the bank account and PAN.
 */
class BusinessPayoutAccount extends Model
{
    public const BUSINESS_TYPES = ['individual', 'proprietorship', 'partnership', 'private_limited', 'llp', 'public_limited', 'not_yet_registered', 'other'];

    /** Razorpay's food subcategories a shop can be. */
    public const SUBCATEGORIES = ['restaurant', 'bakeries', 'catering', 'food_court', 'dairy_products', 'online_food_ordering'];

    protected $fillable = [
        'business_id', 'account_id', 'stakeholder_id', 'product_id', 'status', 'legal_name', 'business_type',
        'subcategory', 'contact_name', 'email', 'phone', 'street', 'city', 'state', 'postal_code', 'pan_last4',
        'bank_last4', 'ifsc', 'beneficiary_name', 'requirements', 'error', 'activated_at',
    ];

    protected function casts(): array
    {
        return [
            'requirements' => 'array',
            'activated_at' => 'datetime',
        ];
    }

    public function active(): bool
    {
        return $this->status === 'activated' && filled($this->account_id);
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
