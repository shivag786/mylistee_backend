<?php

namespace App\Models;

use App\Enums\BusinessStatus;
use App\Enums\BusinessType;
use App\Enums\ServiceType;
use Database\Factories\BusinessFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class Business extends Model
{
    /** @use HasFactory<BusinessFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'owner_id',
        'category_id',
        'name',
        'slug',
        'owner_name',
        'description',
        'logo_path',
        'cover_path',
        'address',
        'city',
        'latitude',
        'longitude',
        'opening_time',
        'closing_time',
        'phone',
        'email',
        'website',
        'facebook',
        'instagram',
        'whatsapp',
        'gst',
        'status',
        'setup_completed_at',
        'kitchen_enabled',
        'verified',
        'featured',
        'online_pay_hidden',
        'created_by',
        'updated_by',
        // SPEC-011 — Google Business Import fields (URLs/references only).
        'google_business_url',
        'google_place_id',
        'google_rating',
        'google_review_count',
        'google_primary_image_url',
        'google_secondary_image_url',
        'google_category',
        'google_imported_at',
        'google_last_sync',
        'google_sync_status',
    ];

    protected function casts(): array
    {
        return [
            'status' => BusinessStatus::class,
            'verified' => 'boolean',
            'featured' => 'boolean',
            'online_pay_hidden' => 'boolean',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'average_rating' => 'decimal:2',
            'google_rating' => 'decimal:2',
            'google_review_count' => 'integer',
            'google_imported_at' => 'datetime',
            'google_last_sync' => 'datetime',
            'personal_link_enabled' => 'boolean',
            'personal_link_expires_at' => 'datetime',
            'personal_link_trial_used_at' => 'datetime',
            'personal_link_reminded_on' => 'date',
            'closed_until' => 'datetime',
            'play_off_day' => 'integer',
            'loot_enabled' => 'boolean',
            'orders_paused' => 'boolean',
            'table_orders_paused' => 'boolean',
            'setup_completed_at' => 'datetime',
            'kitchen_enabled' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // A new shop starts as a menu to look at: online orders, table QR
        // orders and Listee Pay are off until the owner turns each one on
        // (Settings → Order & KOT) — unless the creator chose.
        static::creating(function (Business $b): void {
            $attrs = $b->getAttributes();
            if (! array_key_exists('online_pay_hidden', $attrs)) {
                $b->online_pay_hidden = true;
            }
            if (! array_key_exists('orders_paused', $attrs)) {
                $b->orders_paused = true;
            }
            if (! array_key_exists('table_orders_paused', $attrs)) {
                $b->table_orders_paused = (bool) $b->orders_paused;
            }
        });
        static::creating(function (Business $business): void {
            if (empty($business->uuid)) {
                $business->uuid = (string) Str::uuid();
            }
            if (empty($business->slug)) {
                $business->slug = self::uniqueSlug($business->name);
            }
        });
    }

    /** Generate a slug unique across businesses (appends -2, -3, … on collision). */
    public static function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'business';
        $slug = $base;
        $i = 2;
        while (self::withTrashed()->where('slug', $slug)->exists()) {
            $slug = "{$base}-{$i}";
            $i++;
        }

        return $slug;
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return BelongsTo<BusinessCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(BusinessCategory::class, 'category_id');
    }

    /** @return HasMany<BusinessGallery, $this> */
    public function gallery(): HasMany
    {
        return $this->hasMany(BusinessGallery::class)->orderBy('sort_order');
    }

    /**
     * The customers following this shop. Same rows as a customer's favourites
     * -- one saved-shop relationship, read from the shop's side instead of the
     * customer's, which is what the owner's Followers list shows.
     *
     * @return HasMany<Favorite, $this>
     */
    public function followers(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }

    /** The shop's own customer book (mobile-number based). @return HasMany<ShopCustomer, $this> */
    public function shopCustomers(): HasMany
    {
        return $this->hasMany(ShopCustomer::class);
    }

    /** @return HasMany<Offer, $this> */
    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    /** Live offers only, highest priority first — the spinner segments. @return HasMany<Offer, $this> */
    public function liveOffers(): HasMany
    {
        return $this->hasMany(Offer::class)->live()->orderByDesc('priority');
    }

    /** Menu products (Phase 7.2). @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** Per-business menu sections (Phase 7.2). @return HasMany<ProductCategory, $this> */
    public function productCategories(): HasMany
    {
        return $this->hasMany(ProductCategory::class);
    }

    /** Promotions in the one engine (Phase 7.2b). @return HasMany<Promotion, $this> */
    public function promotions(): HasMany
    {
        return $this->hasMany(Promotion::class);
    }

    /** Combo bundles (Phase 7.3). @return HasMany<Combo, $this> */
    public function combos(): HasMany
    {
        return $this->hasMany(Combo::class);
    }

    /** POS settings (GST, business day, alerts, attendance), made with the defaults on first use. */
    public function posSettings(): BusinessPosSetting
    {
        return $this->relationLoaded('posSetting') && $this->posSetting !== null
            ? $this->posSetting
            : tap($this->posSetting()->firstOrCreate([]), fn ($s) => $this->setRelation('posSetting', $s));
    }

    /** @return HasOne<BusinessPosSetting, $this> */
    public function posSetting(): HasOne
    {
        return $this->hasOne(BusinessPosSetting::class);
    }

    /** @return HasMany<BusinessStaff, $this> */
    public function staff(): HasMany
    {
        return $this->hasMany(BusinessStaff::class);
    }

    /** The short code staff type to sign in to this shop, made on first use. */
    public function staffCode(): string
    {
        if ($this->staff_code === null) {
            do {
                // No 0/O or 1/I: read aloud and typed on a phone.
                $code = substr(str_shuffle(str_repeat('ABCDEFGHJKLMNPQRSTUVWXYZ23456789', 3)), 0, 6);
            } while (static::withTrashed()->where('staff_code', $code)->exists());
            $this->forceFill(['staff_code' => $code])->saveQuietly();
        }

        return $this->staff_code;
    }

    /**
     * The business day [$date] (Y-m-d, shop time) as a UTC window: from the
     * shop's day-start hour that day to the same hour the next day, so a
     * restaurant open past midnight keeps those sales on the evening's day.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function businessDayWindow(string $date): array
    {
        $zone = config('app.business_timezone', 'Asia/Kolkata');
        $hour = $this->posSettings()->day_start_hour;
        $start = Carbon::parse($date, $zone)->startOfDay()->addHours($hour);

        return [$start->copy()->utc(), $start->copy()->addDay()->utc()];
    }

    /** Which business day (Y-m-d) a moment falls on, by the shop's day-start hour. */
    public function businessDateOf(?\DateTimeInterface $moment = null): string
    {
        $zone = config('app.business_timezone', 'Asia/Kolkata');
        $local = Carbon::instance($moment ?? now())->timezone($zone);

        return $local->copy()->subHours($this->posSettings()->day_start_hour)->toDateString();
    }

    /** Customer orders (Phase 7.5). @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** What the kitchen buys and uses up, counted by recipe. @return HasMany<RawMaterial, $this> */
    public function rawMaterials(): HasMany
    {
        return $this->hasMany(RawMaterial::class);
    }

    /** @return HasMany<Reward, $this> */
    public function rewards(): HasMany
    {
        return $this->hasMany(Reward::class);
    }

    /** @return HasMany<Spin, $this> */
    public function spins(): HasMany
    {
        return $this->hasMany(Spin::class);
    }

    /** @return HasMany<GameRun, $this> */
    public function gameRuns(): HasMany
    {
        return $this->hasMany(GameRun::class);
    }

    /** @return HasMany<GamePlay, $this> */
    public function gamePlays(): HasMany
    {
        return $this->hasMany(GamePlay::class);
    }

    /** @return HasMany<BusinessVisit, $this> */
    public function visits(): HasMany
    {
        return $this->hasMany(BusinessVisit::class);
    }

    /** SPEC-011 §ADMIN LOG — import history for this business. @return HasMany<BusinessImportLog, $this> */
    public function importLogs(): HasMany
    {
        return $this->hasMany(BusinessImportLog::class)->latest();
    }

    /**
     * SPEC-011 §IMAGE POLICY — resolve the cover image to display with the
     * priority owner upload → Google image URL → placeholder. Callers pass the
     * public owner-image URL (or null); returns the URL to render, or null to
     * fall back to a UI placeholder.
     */
    public function displayCoverUrl(?string $ownerUrl): ?string
    {
        return $ownerUrl ?: $this->google_primary_image_url ?: null;
    }

    /** SPEC-011 §IMAGE POLICY — secondary image with the same priority order. */
    public function displaySecondaryUrl(?string $ownerUrl): ?string
    {
        return $ownerUrl ?: $this->google_secondary_image_url ?: null;
    }

    /** Per-business loyalty configuration (null earn rates fall back to config). @return HasOne<LoyaltyProgram, $this> */
    public function loyaltyProgram(): HasOne
    {
        return $this->hasOne(LoyaltyProgram::class);
    }

    /** Dining tables (dine-in). @return HasMany<BusinessTable, $this> */
    public function tables(): HasMany
    {
        return $this->hasMany(BusinessTable::class)->orderBy('sort_order')->orderBy('id');
    }

    /** Areas of the floor plan (café floor, rooftop, garden…). */
    public function areas(): HasMany
    {
        return $this->hasMany(BusinessArea::class)->orderBy('sort_order')->orderBy('id');
    }

    public function tableBookings(): HasMany
    {
        return $this->hasMany(TableBooking::class);
    }

    /** The shop's booking rules (defaults until it saves its own). */
    public function bookingSettings(): BusinessBookingSetting
    {
        return BusinessBookingSetting::firstOrNew(['business_id' => $this->id]);
    }

    /** Custom cake orders customers sent this shop. */
    public function cakeOrders(): HasMany
    {
        return $this->hasMany(CakeOrder::class);
    }

    /** The shop's cake design gallery. */
    public function cakeDesigns(): HasMany
    {
        return $this->hasMany(CakeDesign::class)->orderBy('sort_order')->orderByDesc('id');
    }

    /** The shop's custom-cake rules and rates (defaults until it saves its own). */
    public function cakeSettings(): BusinessCakeSetting
    {
        return BusinessCakeSetting::firstOrNew(['business_id' => $this->id]);
    }

    /**
     * Whether this shop gets the custom-cakes module at all: the admin's switch
     * for its category (on for every category to start) and the global owner
     * menu switch. The owner still turns cake orders on for customers.
     */
    public function customCakesAvailable(): bool
    {
        return $this->category?->custom_cakes !== false
            && FeatureFlag::isEnabled('owner_custom_cakes', true);
    }

    /** Customers can order a custom cake here: allowed, and switched on by the owner. */
    public function takesCakeOrders(): bool
    {
        return $this->customCakesAvailable() && $this->cakeSettings()->enabled;
    }

    /** Customers can book a table from home. A stall or cart has no tables, so nothing to book. */
    public function takesTableBookings(): bool
    {
        return ! $this->serviceSetting?->isCounter()
            && $this->bookingSettings()->enabled
            && $this->areas()->where('active', true)->exists();
    }

    /** The admin lets this shop's category get order messages on WhatsApp (paid from the shop's balance). */
    public function whatsappOrdersAvailable(): bool
    {
        return (bool) ($this->category?->whatsapp_orders ?? false);
    }

    /**
     * Shops a visitor in this city sees; a blank city means every shop. Shops whose
     * owner has not set a city yet stay in, so they are never lost from the app.
     *
     * @param  Builder<Business>  $query
     */
    public function scopeInCity(Builder $query, string $city): void
    {
        $city = trim($city);
        if ($city !== '') {
            $query->where(fn (Builder $q) => $q->where('city', $city)->orWhereNull('city'));
        }
    }

    /** "Rewards & coupons" setup. @return HasOne<ShopRewardSetting, $this> */
    public function rewardSetting(): HasOne
    {
        return $this->hasOne(ShopRewardSetting::class);
    }

    /** Service configuration — which fulfilment modes + delivery fee. @return HasOne<BusinessServiceSetting, $this> */
    public function serviceSetting(): HasOne
    {
        return $this->hasOne(BusinessServiceSetting::class);
    }

    /**
     * The service modes this business offers, as ServiceType enums. Falls back to
     * pickup-only when unconfigured, so bakeries keep their current behaviour.
     *
     * @return array<int, ServiceType>
     */
    public function serviceModes(): array
    {
        return $this->serviceSetting?->enabledTypes() ?? [ServiceType::default()];
    }

    /** True when this business offers the given service mode. */
    public function offersService(ServiceType $type): bool
    {
        foreach ($this->serviceModes() as $mode) {
            if ($mode === $type) {
                return true;
            }
        }

        return false;
    }

    /** The flat delivery fee for this business (0 when unset). */
    public function deliveryFee(): float
    {
        return (float) ($this->serviceSetting?->delivery_fee ?? 0);
    }

    /** Reward tiers customers can spend coins on. @return HasMany<LoyaltyReward, $this> */
    public function loyaltyRewards(): HasMany
    {
        return $this->hasMany(LoyaltyReward::class)->orderBy('sort_order')->orderBy('coins_cost');
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class)->latest();
    }

    /** The current active, unexpired subscription, or null (Milestone 13). */
    public function activeSubscription(): ?Subscription
    {
        return $this->subscriptions()
            ->active()
            ->where(function ($q): void {
                $q->whereNull('ends_at')->orWhere('ends_at', '>', now());
            })
            ->latest('id')
            ->with('plan')
            ->first();
    }

    private ?Plan $resolvedPlan = null;

    /**
     * The plan currently governing this business — the active subscription's
     * plan, or the default (free) plan when there is none. Cached per instance.
     */
    public function currentPlan(): ?Plan
    {
        return $this->resolvedPlan ??= ($this->activeSubscription()?->plan ?? Plan::default());
    }

    /** Drop the cached currentPlan() after a subscription change. */
    public function forgetPlanCache(): void
    {
        $this->resolvedPlan = null;
    }

    /** @return HasMany<PersonalLinkGrant, $this> */
    public function personalLinkGrants(): HasMany
    {
        return $this->hasMany(PersonalLinkGrant::class);
    }

    /** @return HasMany<Review, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    /** @return HasMany<Favorite, $this> */
    public function favorites(): HasMany
    {
        return $this->hasMany(Favorite::class);
    }

    /** Recompute cached rating aggregates from published reviews. */
    public function recalculateRating(): void
    {
        $stats = $this->reviews()->where('status', 'published')
            ->selectRaw('COUNT(*) as c, COALESCE(AVG(rating),0) as a')->first();

        $this->forceFill([
            'total_reviews' => (int) ($stats->c ?? 0),
            'average_rating' => round((float) ($stats->a ?? 0), 2),
        ])->save();
    }

    /** @return HasOne<QrCode, $this> */
    public function qrCode(): HasOne
    {
        return $this->hasOne(QrCode::class)->where('type', 'primary');
    }

    /**
     * Premium "store mode": a customer arriving by this shop's link or QR sees
     * only this shop — no other shops anywhere. A plan feature the admin ticks.
     */
    public function hasStoreMode(): bool
    {
        return $this->hasActivePersonalLink()
            || (bool) $this->currentPlan()?->hasFeature('store_mode');
    }

    /**
     * The personal link (store mode — see PersonalLinkService): free and never
     * expires, so it is live whenever the owner has it switched on.
     */
    public function hasActivePersonalLink(): bool
    {
        return (bool) $this->personal_link_enabled;
    }

    /** The owner closed the shop for a while (Settings → Shop closed) and it has not reopened yet. */
    public function isTemporarilyClosed(): bool
    {
        return $this->closed_until !== null && $this->closed_until->isFuture();
    }

    /**
     * Can a customer place an order right now? Not while temporarily closed or
     * with that kind of order switched off. (Shop hours are shown, not
     * enforced — as before.)
     */
    public function acceptsOrders(bool $forTable = false, bool $scanned = false): bool
    {
        return ! $this->isTemporarilyClosed() && $this->takesFrom($forTable, $scanned);
    }

    /**
     * The owner's two switches: orders from a scanned table QR
     * (table_orders_paused) and online ones (orders_paused). An order that
     * names a table without saying it was scanned (an older app, or a table
     * picked in the cart) goes through while either is on.
     */
    public function takesFrom(bool $forTable, bool $scanned): bool
    {
        return match (true) {
            $forTable && $scanned => ! $this->table_orders_paused,
            $forTable => ! $this->table_orders_paused || ! $this->orders_paused,
            default => ! $this->orders_paused,
        };
    }

    /**
     * What a shop started from the vendor app still needs before it can go
     * live. Hours are optional, as in the web registration.
     *
     * @return list<string>
     */
    public function setupMissing(): array
    {
        return array_keys(array_filter([
            'category' => $this->category_id === null,
            'address' => blank($this->address),
            'city' => blank($this->city),
        ]));
    }

    /** The kind of shop, from its category (food when it has none). */
    public function businessType(): BusinessType
    {
        return $this->category?->business_type ?? BusinessType::Food;
    }

    /**
     * Whether accepted orders go to the kitchen screen: the owner's switch,
     * else what the shop type suggests.
     */
    public function usesKitchen(): bool
    {
        return $this->kitchen_enabled ?? $this->businessType()->usesKitchen();
    }

    public function isOpenNow(): bool
    {
        if ($this->isTemporarilyClosed()) {
            return false;
        }

        if (! $this->opening_time || ! $this->closing_time) {
            return false;
        }

        // Shop hours are local wall-clock times; the app clock runs in UTC.
        $now = now(config('app.business_timezone'))->format('H:i:s');
        $open = $this->normaliseTime((string) $this->opening_time);
        $close = $this->normaliseTime((string) $this->closing_time);

        if ($open === $close) {
            return true; // open 24 hours
        }

        // Overnight windows (e.g. 18:00–02:00) wrap past midnight. The closing
        // minute itself counts as closed.
        return $close > $open
            ? ($now >= $open && $now < $close)
            : ($now >= $open || $now < $close);
    }

    /** The shop told when it opens and closes, and it is not round the clock. */
    public function hasHours(): bool
    {
        return $this->opening_time && $this->closing_time
            && $this->normaliseTime((string) $this->opening_time) !== $this->normaliseTime((string) $this->closing_time);
    }

    /** The first moment from `$at` on when the shop is open. A shop without hours is taken as open all day. */
    public function openFrom(Carbon $at): Carbon
    {
        $at = ($this->closed_until !== null && $this->closed_until->gt($at) ? $this->closed_until : $at)->copy()
            ->setTimezone((string) config('app.business_timezone', 'Asia/Kolkata'));
        if (! $this->hasHours()) {
            return $at;
        }
        $now = $at->format('H:i:s');
        $open = $this->normaliseTime((string) $this->opening_time);
        $close = $this->normaliseTime((string) $this->closing_time);
        if ($close > $open ? $now >= $open && $now < $close : $now >= $open || $now < $close) {
            return $at;
        }
        $start = $at->copy()->setTimeFromTimeString($open);

        return $start->lt($at) ? $start->addDay() : $start;
    }

    /**
     * The first moment from `$at` on when the wheel and the games can be played: the
     * shop is open, and it is not their day off. The hours after midnight belong to
     * the day the shop opened on.
     */
    public function playsFrom(Carbon $at): Carbon
    {
        $at = $this->openFrom($at);
        if (! $this->play_off_day) {
            return $at;
        }
        $open = $this->normaliseTime((string) $this->opening_time);
        $day = $at->copy()->startOfDay();
        if ($this->hasHours() && $this->normaliseTime((string) $this->closing_time) < $open && $at->format('H:i:s') < $open) {
            $day->subDay();
        }
        if ($day->dayOfWeekIso !== $this->play_off_day) {
            return $at;
        }
        $next = $day->addDay();

        return $this->openFrom($this->hasHours() ? $next->setTimeFromTimeString($open) : $next);
    }

    /** When playing stops next: closing time, or the midnight before the day off for a shop without hours; null = neither. Asked only while it can be played. */
    public function playsUntil(): ?Carbon
    {
        $tomorrow = Carbon::tomorrow((string) config('app.business_timezone', 'Asia/Kolkata'));

        return $this->closesAt() ?? ($tomorrow->dayOfWeekIso === $this->play_off_day ? $tomorrow : null);
    }

    /** When the shop closes next; null = no hours. Asked only while it is open. */
    public function closesAt(): ?Carbon
    {
        if (! $this->hasHours()) {
            return null;
        }
        $now = now((string) config('app.business_timezone', 'Asia/Kolkata'));
        $end = Carbon::instance($now)->setTimeFromTimeString($this->normaliseTime((string) $this->closing_time));

        return $end->lte($now) ? $end->addDay() : $end;
    }

    /**
     * When the shopping day that starts on `$day` is over: closing time (after
     * midnight where the shop works through it), or the end of the day for a
     * shop without hours or open round the clock.
     */
    public function closingOn(Carbon $day): Carbon
    {
        $day = Carbon::parse($day->toDateString(), (string) config('app.business_timezone', 'Asia/Kolkata'));
        $open = $this->opening_time ? $this->normaliseTime((string) $this->opening_time) : null;
        $close = $this->closing_time ? $this->normaliseTime((string) $this->closing_time) : null;
        if ($open === null || $close === null || $open === $close) {
            return $day->endOfDay();
        }

        return ($close > $open ? $day : $day->addDay())->setTimeFromTimeString($close);
    }

    /** Coerce a time value to "H:i:s" for safe string comparison. */
    private function normaliseTime(string $time): string
    {
        return strlen($time) === 5 ? $time.':00' : $time;
    }
}
