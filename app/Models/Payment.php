<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use App\Services\SubscriptionPaymentService;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A Razorpay payment attempt for a business plan. Written by
 * {@see SubscriptionPaymentService} — nothing else should mutate it,
 * because the money state here decides whether a plan goes live.
 */
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    protected $fillable = [
        'business_id',
        'plan_id',
        'invoice_id',
        'subscription_id',
        'order_id',
        'table_booking_id',
        'cake_order_id',
        'purpose',
        'created_by',
        'gateway',
        'gateway_order_id',
        'gateway_payment_id',
        'gateway_signature',
        'transfer_id',
        'transfer_status',
        'transfer_amount',
        'transfer_on_hold',
        'transfer_error',
        'transferred_at',
        'transfer_settlement_id',
        'transfer_checked_at',
        'settlement_status',
        'settled_at',
        'settlement_ref',
        'settled_by',
        'receipt',
        'status',
        'amount',
        'fee_amount',
        'gateway_charge',
        'transfer_charge',
        'amount_paise',
        'currency',
        'method',
        'refunded_amount',
        'error_code',
        'error_description',
        'meta',
        'paid_at',
        'failed_at',
        'refunded_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'amount' => 'decimal:2',
            'fee_amount' => 'decimal:2',
            'settled_at' => 'datetime',
            'amount_paise' => 'integer',
            'refunded_amount' => 'decimal:2',
            'meta' => 'array',
            'paid_at' => 'datetime',
            'failed_at' => 'datetime',
            'refunded_at' => 'datetime',
            'transfer_amount' => 'decimal:2',
            'transfer_on_hold' => 'boolean',
            'transferred_at' => 'datetime',
            'transfer_checked_at' => 'datetime',
            'gateway_charge' => 'decimal:2',
            'transfer_charge' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Payment $payment): void {
            if (empty($payment->uuid)) {
                $payment->uuid = (string) Str::uuid();
            }
        });
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** The customer order this paid for; null for a plan purchase. @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** True when this paid for a customer order rather than a business plan. */
    public function isForOrder(): bool
    {
        return $this->order_id !== null;
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /**
     * The owner who started the checkout — credited on the subscription.
     *
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isPaid(): bool
    {
        return $this->status->isPaid();
    }

    /** The shop's money in plain words, by {@see self::payoutStage()}. */
    public const PAYOUT_LABELS = [
        'coming' => 'Coming to bank',
        'bank_needed' => 'Waiting for your bank details',
        'held' => 'On hold until the order is done',
        'sending' => 'Being sent',
        'on_way' => 'On the way to your bank',
        'retrying' => 'Delayed, trying again',
        'in_bank' => 'In your bank',
        'refunded' => 'Refunded',
    ];

    /** Where the shop's share of this payment is. */
    public function payoutStage(): string
    {
        $refunded = (float) $this->refunded_amount;

        return match (true) {
            $this->status === PaymentStatus::Refunded, $refunded > 0 && $refunded >= (float) $this->amount - 0.01 => 'refunded',
            $this->settlement_status === 'settled' => 'in_bank',
            $this->transfer_status === 'waiting' => 'bank_needed',
            $this->transfer_status === 'failed' => 'retrying',
            $this->transfer_on_hold && in_array($this->transfer_status, ['pending', 'processed'], true) => 'held',
            $this->transfer_status === 'pending' => 'sending',
            $this->transfer_status === 'processed' => 'on_way',
            default => 'coming',
        };
    }

    /**
     * What the shop sees about its share of this payment.
     *
     * @return array{stage: string, label: string, amount: float|null, expectedOn: string|null, settledAt: string|null, utr: string|null}
     */
    public function payout(): array
    {
        $stage = $this->payoutStage();

        return [
            'stage' => $stage,
            'label' => self::PAYOUT_LABELS[$stage],
            'amount' => $this->transfer_amount !== null ? (float) $this->transfer_amount : null,
            // Razorpay settles a shop's account in two working days.
            'expectedOn' => in_array($stage, ['sending', 'on_way'], true) && $this->transferred_at
                ? $this->transferred_at->copy()->timezone((string) config('app.business_timezone', 'Asia/Kolkata'))->addWeekdays(2)->toDateString()
                : null,
            'settledAt' => $this->settled_at?->toIso8601String(),
            'utr' => $this->settlement_ref,
        ];
    }

    /** How much of a captured payment is still refundable. */
    public function refundableAmount(): float
    {
        return max(0.0, (float) $this->amount - (float) $this->refunded_amount);
    }

    /** @param  Builder<Payment>  $query */
    public function scopeCaptured(Builder $query): Builder
    {
        return $query->where('status', PaymentStatus::Captured->value);
    }
}
