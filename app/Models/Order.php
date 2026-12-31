<?php

namespace App\Models;

use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\ServiceType;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A customer order for one shop (Phase 7.5).
 */
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'token',
        'source',
        'customer_label',
        'kitchen_status',
        'kitchen_started_at',
        'ready_at',
        'prep_minutes',
        'ready_by',
        'pickup_at',
        'kitchen_changes',
        'kitchen_updated_at',
        'bill_printed_at',
        'kot_count',
        'table_tag',
        'joined_tables',
        'cancelled_items',
        'business_id',
        'customer_id',
        'table_id',
        'table_bill',
        'status',
        'service_type',
        'payment_method',
        'payment_split',
        'payment_choice',
        'upi_state',
        'upi_amount',
        'upi_paid',
        'upi_asked_at',
        'upi_checked_at',
        'upi_checked_by',
        'online_amount',
        'convenience_fee',
        'platform_fee',
        'gateway_fee',
        'vendor_earning',
        'bill_discount',
        'coupon_id',
        'coupon_discount',
        'online_paid_at',
        'subtotal',
        'coins_used',
        'coin_discount',
        'total',
        'delivery_fee',
        'coins_earned',
        'stock_deducted',
        'raw_deducted',
        'note',
        'service_address',
        'delivery_phone',
        'delivery_lat',
        'delivery_lng',
        'placed_at',
        'serial',
        'confirmed_at',
        'paid_at',
        'completed_at',
        'cancelled_at',
        'paid_by',
        // GST billing & staff (POS layer)
        'tax_mode',
        'taxable_amount',
        'cgst',
        'sgst',
        'service_charge',
        'service_charge_percent',
        'round_off',
        'manual_discount',
        'manual_discount_percent',
        'discount_reason',
        'invoice_no',
        'created_by',
        'discount_by',
        'cancelled_by',
        'cancel_reason',
        'merged_into_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'service_type' => ServiceType::class,
            'payment_method' => PaymentMethod::class,
            'payment_split' => 'array',
            'online_amount' => 'decimal:2',
            'upi_amount' => 'decimal:2',
            'upi_paid' => 'decimal:2',
            'upi_asked_at' => 'datetime',
            'upi_checked_at' => 'datetime',
            'convenience_fee' => 'decimal:2',
            'platform_fee' => 'decimal:2',
            'gateway_fee' => 'decimal:2',
            'vendor_earning' => 'decimal:2',
            'bill_discount' => 'decimal:2',
            'coupon_discount' => 'decimal:2',
            'manual_discount' => 'decimal:2',
            'manual_discount_percent' => 'decimal:2',
            'taxable_amount' => 'decimal:2',
            'cgst' => 'decimal:2',
            'sgst' => 'decimal:2',
            'service_charge' => 'decimal:2',
            'service_charge_percent' => 'decimal:2',
            'round_off' => 'decimal:2',
            'online_paid_at' => 'datetime',
            'subtotal' => 'decimal:2',
            'coin_discount' => 'decimal:2',
            'total' => 'decimal:2',
            'delivery_fee' => 'decimal:2',
            'delivery_lat' => 'float',
            'delivery_lng' => 'float',
            'stock_deducted' => 'array',
            'raw_deducted' => 'array',
            'placed_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'paid_at' => 'datetime',
            'kitchen_status' => KitchenStatus::class,
            'kitchen_started_at' => 'datetime',
            'ready_at' => 'datetime',
            'prep_minutes' => 'integer',
            'ready_by' => 'datetime',
            'pickup_at' => 'datetime',
            'kitchen_changes' => 'array',
            'kitchen_updated_at' => 'datetime',
            'bill_printed_at' => 'datetime',
            'cancelled_items' => 'array',
            'joined_tables' => 'array',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** Paid to the shop's own UPI: the shop has to look at its bank… */
    public const UPI_WAITING = 'waiting';

    /** …the money is there… */
    public const UPI_RECEIVED = 'received';

    /** …or it is not. */
    public const UPI_MISSING = 'missing';

    /** Whether the online share has landed. */
    public function isPaidOnline(): bool
    {
        return $this->online_paid_at !== null;
    }

    /**
     * What the shop still has to collect at the counter.
     *
     * The online share comes off only once it has actually been captured -- an
     * order sitting in AwaitingPayment has taken nothing yet. The same goes for the
     * shop's own UPI: only what the shop says it received. The convenience
     * fee is never part of this: it paid for the gateway, not for the food.
     */
    public function amountDue(): float
    {
        $paid = $this->isPaidOnline() ? (float) $this->online_amount : 0.0;

        return max(0.0, round((float) $this->total - $paid - (float) $this->upi_paid, 2));
    }

    /**
     * The next number of the day at this shop (1, 2, 3...), counted from the
     * shop's midnight. Call inside the transaction that places the order.
     */
    public static function nextSerialFor(int $businessId): int
    {
        $start = Carbon::now(config('app.business_timezone', 'Asia/Kolkata'))->startOfDay()->utc();

        return (int) static::where('business_id', $businessId)
            ->where('placed_at', '>=', $start)
            ->whereNotNull('serial')
            ->lockForUpdate()
            ->max('serial') + 1;
    }

    /** Give the order its number of the day, once (it reached the shop). */
    public function assignSerial(): void
    {
        if ($this->serial === null) {
            $this->forceFill(['serial' => static::nextSerialFor($this->business_id)])->save();
        }
    }

    protected static function booted(): void
    {
        static::creating(function (Order $order): void {
            if (empty($order->uuid)) {
                $order->uuid = (string) Str::uuid();
            }
        });

        // Every bill on a table carries its letter (T5-A, T5-B…), set when the
        // bill lands on the table — at creation or when moved to another one.
        static::saving(function (Order $order): void {
            if ($order->table_id === null) {
                $order->table_bill = null;
            } elseif ($order->isDirty('table_id') || $order->table_bill === null) {
                $order->table_bill = $order->nextTableBill();
            }
            // A printed bill no longer matches once the amount changes.
            if ($order->exists && $order->isDirty('total') && ! $order->isDirty('bill_printed_at')) {
                $order->bill_printed_at = null;
            }
        });
    }

    /** Statuses of a bill still sitting on its table. */
    public const TABLE_OPEN = ['placed', 'confirmed'];

    /**
     * The first letter not used by another open bill on this order's table
     * (same 12-hour window the live floor uses): A, B, C… then 27, 28…
     */
    public function nextTableBill(): string
    {
        $used = static::query()
            ->where('table_id', $this->table_id)
            ->whereIn('status', self::TABLE_OPEN)
            ->where('placed_at', '>=', now()->subHours(12))
            ->when($this->exists, fn ($q) => $q->whereKeyNot($this->getKey()))
            ->whereNotNull('table_bill')
            ->pluck('table_bill')
            ->all();

        foreach (range('A', 'Z') as $letter) {
            if (! in_array($letter, $used, true)) {
                return $letter;
            }
        }
        $n = 27;
        while (in_array((string) $n, $used, true)) {
            $n++;
        }

        return (string) $n;
    }

    /** "T5" → "T5-A": the table's name with this bill's letter. */
    public function tableName(): ?string
    {
        $label = $this->diningTable?->label;
        if ($label === null) {
            return null;
        }

        $name = $this->table_bill ? "{$label}-{$this->table_bill}" : $label;
        $joined = $this->joinedTableLabels();

        return $joined === [] ? $name : $name.' + '.implode(' + ', $joined);
    }

    /** @var array<int, string>|null */
    private ?array $joinedLabelsCache = null;

    /** The other tables this party sits at ("T4", "T5"), joined to this bill. */
    public function joinedTableLabels(): array
    {
        $ids = array_values(array_filter(array_map('intval', $this->joined_tables ?? [])));
        if ($ids === []) {
            return [];
        }
        if ($this->joinedLabelsCache === null || array_keys($this->joinedLabelsCache) !== $ids) {
            $labels = BusinessTable::whereIn('id', $ids)->pluck('label', 'id');
            $this->joinedLabelsCache = [];
            foreach ($ids as $id) {
                if ($labels->has($id)) {
                    $this->joinedLabelsCache[$id] = (string) $labels->get($id);
                }
            }
        }

        return array_values($this->joinedLabelsCache);
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** @return BelongsTo<User, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** Every Razorpay attempt for this order's online share. @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * The attempt that tells an admin where the money stands. A retried payment
     * leaves failed attempts behind it; the latest one is the one that counts.
     *
     * @return HasOne<Payment, $this>
     */
    public function latestPayment(): HasOne
    {
        return $this->hasOne(Payment::class)->latestOfMany();
    }

    /**
     * The latest bill sent to the customer on WhatsApp, so the order can show
     * whether it was sent, delivered or read.
     *
     * @return HasOne<WhatsAppMessage, $this>
     */
    public function latestWhatsApp(): HasOne
    {
        return $this->hasOne(WhatsAppMessage::class)
            ->whereIn('purpose', ['order_payment', 'order_receipt'])
            ->latestOfMany();
    }

    /**
     * How the bill was settled, as one word: 'cod', 'online' (all of it) or
     * 'partial' (an advance online, the rest at the counter).
     *
     * Orders from before online payment have no choice recorded; they were all
     * cash, so they read as 'cod'.
     */
    public function paymentType(): string
    {
        if ($this->payment_choice !== 'online' || (float) $this->online_amount <= 0) {
            return 'cod';
        }

        return (float) $this->online_amount < (float) $this->total ? 'partial' : 'online';
    }

    /**
     * The dining table this order is bound to (dine-in only), or null. Named
     * `diningTable` rather than `table` to avoid colliding with Eloquent's
     * reserved `$table` (DB table name) property.
     *
     * @return BelongsTo<BusinessTable, $this>
     */
    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(BusinessTable::class, 'table_id');
    }

    /** Short human label for how the order is served, e.g. "Table 5" or "Takeaway". */
    public function serviceLabel(): string
    {
        $type = $this->service_type instanceof ServiceType ? $this->service_type : ServiceType::tryFrom((string) $this->service_type);
        if ($type === ServiceType::DineIn && $this->diningTable) {
            return $this->diningTable->label;
        }

        return ($type ?? ServiceType::default())->label();
    }

    /** @return BelongsTo<Coupon, $this> */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /** Who took it at the counter (owner or staff). @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Where the order came from, as the tag on the shop's card: 'table_qr'
     * (the customer scanned a table's QR), 'app' (the customer ordered from
     * the app or the shop's link), 'waiter' (a staff member with the waiter
     * role took it) or 'counter' (the owner or any other staff at the POS).
     */
    public function channel(): string
    {
        if (($this->source ?? 'app') !== 'counter') {
            return $this->table_id !== null ? 'table_qr' : 'app';
        }
        $creator = $this->creator;

        return $creator?->isStaff() && $creator->staffProfile?->role === 'waiter' ? 'waiter' : 'counter';
    }

    /** Who marked it paid. @return BelongsTo<User, $this> */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    /** Who cancelled it. @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
