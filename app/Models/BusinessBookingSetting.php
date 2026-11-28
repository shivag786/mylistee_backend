<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A shop's own table-booking rules. Every choice here is the shop's. */
class BusinessBookingSetting extends Model
{
    public const ADVANCE_MODES = ['none', 'per_guest', 'fixed', 'addons'];

    protected $fillable = [
        'business_id', 'enabled', 'auto_confirm', 'slot_minutes', 'duration_minutes', 'min_notice_minutes',
        'max_days_ahead', 'max_guests', 'advance_mode', 'advance_amount', 'cancel_hours', 'hold_minutes',
        'open_time', 'close_time', 'addons', 'note',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'enabled' => false,
        'auto_confirm' => true,
        'slot_minutes' => 30,
        'duration_minutes' => 90,
        'min_notice_minutes' => 60,
        'max_days_ahead' => 30,
        'max_guests' => 20,
        'advance_mode' => 'none',
        'advance_amount' => 0,
        'cancel_hours' => 3,
        'hold_minutes' => 15,
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'auto_confirm' => 'boolean',
            'slot_minutes' => 'integer',
            'duration_minutes' => 'integer',
            'min_notice_minutes' => 'integer',
            'max_days_ahead' => 'integer',
            'max_guests' => 'integer',
            'advance_amount' => 'float',
            'cancel_hours' => 'integer',
            'hold_minutes' => 'integer',
            'addons' => 'array',
        ];
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
