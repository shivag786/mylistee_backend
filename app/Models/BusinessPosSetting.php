<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A shop's POS settings: GST billing, the UPI QR on bills, the business day,
 * owner alert rules and attendance rules. One row per shop, made on first read with the defaults.
 */
class BusinessPosSetting extends Model
{
    protected $fillable = [
        'business_id',
        'gst_enabled',
        'gst_answered',
        'legal_name',
        'fssai',
        'prices_include_tax',
        'default_tax_rate',
        'service_charge_percent',
        'round_off',
        'invoice_prefix',
        'bill_footer',
        'bill_design',
        'upi_id',
        'upi_name',
        'upi_qr_on_bill',
        'upi_qr_with_amount',
        'pay_message',
        'wa_order_alerts',
        'wa_customer_updates',
        'bill_print',
        'kot_dine_in',
        'kot_pickup',
        'kot_on_accept',
        'day_start_hour',
        'alert_settings',
        'attendance_settings',
    ];

    protected $attributes = [
        'gst_enabled' => false,
        'gst_answered' => false,
        'prices_include_tax' => false,
        'default_tax_rate' => 5,
        'service_charge_percent' => 0,
        'round_off' => true,
        'upi_qr_on_bill' => false,
        'upi_qr_with_amount' => true,
        'pay_message' => 'off',
        'wa_order_alerts' => true,
        'wa_customer_updates' => true,
        'bill_print' => true,
        'day_start_hour' => 4,
    ];

    protected function casts(): array
    {
        return [
            'gst_enabled' => 'boolean',
            'gst_answered' => 'boolean',
            'prices_include_tax' => 'boolean',
            'default_tax_rate' => 'decimal:2',
            'service_charge_percent' => 'decimal:2',
            'round_off' => 'boolean',
            'upi_qr_on_bill' => 'boolean',
            'upi_qr_with_amount' => 'boolean',
            'wa_order_alerts' => 'boolean',
            'wa_customer_updates' => 'boolean',
            'kot_dine_in' => 'boolean',
            'kot_pickup' => 'boolean',
            'kot_on_accept' => 'boolean',
            'day_start_hour' => 'integer',
            'bill_design' => 'array',
            'alert_settings' => 'array',
            'attendance_settings' => 'array',
        ];
    }

    /**
     * Payment message on WhatsApp after a bill: off, a send button on unpaid
     * orders, or sent by itself when a counter bill with a mobile is saved unpaid.
     */
    public const PAY_MESSAGE_MODES = ['off', 'button', 'auto'];

    /** What the owner is alerted about, and the limits that trigger it. */
    public const ALERT_DEFAULTS = [
        'cancel' => true,             // staff cancelled an order
        'itemRemoved' => true,        // staff took an item off an order already in the kitchen
        'discount' => true,           // staff gave a discount at or above discountPercent
        'discountPercent' => 10,
        'cashDifference' => true,     // day closed with cash short/over by more than cashDifferenceAmount
        'cashDifferenceAmount' => 100,
        'orderWaiting' => true,       // a customer's order not accepted within orderWaitingMinutes
        'orderWaitingMinutes' => 5,
        'lowStock' => true,           // a counted product ran out
        'dailySummary' => true,       // the day's sales at dailySummaryTime
        'dailySummaryTime' => '23:30',
        'attendance' => true,         // staff not checked in after shift start + grace
        'staffLogin' => false,        // every staff sign-in
    ];

    /** How attendance is taken. */
    public const ATTENDANCE_DEFAULTS = [
        'selfPunch' => true,     // staff punch on their own phone (selfie + GPS)
        'kiosk' => true,         // staff punch on the shop's device with their PIN
        'requirePhoto' => true,
        'radiusMeters' => 150,   // own-phone punches must be this close to the shop (0 = anywhere)
        'graceMinutes' => 10,    // late after shift start + this
        'halfDayHours' => 4,     // fewer worked hours than this = half day
    ];

    /** @return array<string, mixed> */
    public function alerts(): array
    {
        return array_merge(self::ALERT_DEFAULTS, array_intersect_key((array) $this->alert_settings, self::ALERT_DEFAULTS));
    }

    /** @return array<string, mixed> */
    public function attendance(): array
    {
        return array_merge(self::ATTENDANCE_DEFAULTS, array_intersect_key((array) $this->attendance_settings, self::ATTENDANCE_DEFAULTS));
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
