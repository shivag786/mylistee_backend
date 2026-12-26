<?php

namespace App\Services;

use App\Enums\BusinessStatus;
use App\Enums\CoinSource;
use App\Enums\NotificationType;
use App\Enums\RewardStatus;
use App\Models\Business;
use App\Models\Offer;
use App\Models\Reward;
use App\Models\Spin;
use App\Models\SpinBox;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The spinner engine (document/phase/02 §Spinner Rules, phase/06 §Spin).
 *
 * Backend is the source of truth: the winning reward is decided here by a
 * weighted random draw over the business's live offers — the client only
 * animates the result. Enforces the one-spin-per-business-per-day limit.
 *
 * On the website anyone may turn the wheel (draw); what it stops on is locked
 * in a box that only a signed-in customer can open (open). The customer app
 * still turns and wins in one step (spin).
 */
class SpinnerService
{
    /** Free-plan spin allowance (phase/02 §Spin Limit). */
    public const SPINS_PER_DAY = 1;

    /** The wheel only runs with at least this many live prizes. */
    public const MIN_PRIZES = 2;

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly LoyaltyService $loyalty,
        private readonly PrizeTerms $terms,
    ) {}

    /** Today where the shops are: prizes and free spins change at their midnight. */
    public static function today(): Carbon
    {
        return Carbon::today((string) config('app.business_timezone', 'Asia/Kolkata'));
    }

    /** When today began, as the database keeps time. */
    public static function startOfToday(): Carbon
    {
        return self::today()->setTimezone((string) config('app.timezone'));
    }

    /** Has this customer already used today's spin at this business? */
    public function hasSpunToday(User $customer, Business $business): bool
    {
        return ! $customer->is_demo && $business->spins()
            ->where('customer_id', $customer->id)
            ->where('created_at', '>=', self::startOfToday())
            ->count() >= self::SPINS_PER_DAY;
    }

    /**
     * The wheel at this moment. It has its prizes from the day the shop puts them
     * on, and turns while the shop is open and one of them can be won.
     *
     * @return array{set: bool, open: bool, endsAt: Carbon|null, opensAt: Carbon|null, left: array{count: int, all: bool}|null}
     */
    public function wheel(Business $business): array
    {
        $offers = $business->offers()->live()->get();
        $off = ['set' => false, 'open' => false, 'endsAt' => null, 'opensAt' => null, 'left' => null];
        if ($business->status !== BusinessStatus::Active || $offers->count() < self::MIN_PRIZES) {
            return $off;
        }
        $now = now();
        $winnable = $offers->filter(fn (Offer $o) => $o->canBeWonNow())->values();
        $stops = $this->terms->wheelEnds($business);
        if ($winnable->isNotEmpty() && $business->openFrom($now)->lte($now)) {
            // What ends first: the wheel, the shop's day, or the hours of the prizes on it now.
            $ends = collect([$stops, $business->closesAt(), Offer::lastHoursEnd($winnable)])->filter()->sort()->first();

            return ['set' => true, 'open' => true, 'endsAt' => $ends, 'opensAt' => null, 'left' => Offer::leftOf($winnable)];
        }

        // The next moment when the shop is open and a prize can be won.
        $at = $business->openFrom($now);
        for ($i = 0; $i < 5; $i++) {
            $prize = $offers->map(fn (Offer $o) => $o->nextFrom($at))->sort()->first();
            $shop = $business->openFrom($prize);
            if ($shop->equalTo($at)) {
                return ['set' => true, 'opensAt' => $at->lt($stops) ? $at : null] + $off;
            }
            $at = $shop;
        }

        return ['set' => true] + $off;
    }

    /**
     * Perform a spin and award a reward.
     *
     * @param  array{ip?: string|null, device?: string|null}  $meta
     * @return array{reward: Reward, offer: Offer, spin: Spin, coinsEarned: int}
     *
     * @throws ValidationException
     */
    public function spin(User $customer, Business $business, array $meta = []): array
    {
        $this->mustBeOpen($business);
        $this->mustHaveSpin($customer, $business);
        $this->mustTurnNow($business);

        $result = DB::transaction(function () use ($customer, $business, $meta): array {
            $this->lockShop($business);
            $offers = $this->winnable($business);
            $this->mustHavePrizes($offers->count());

            return $this->give($customer, $business, $this->pickWeighted($offers), $meta);
        });

        // Award Listee Coins for the spin (best-effort — never blocks the win).
        $coins = $this->loyalty->award($customer, CoinSource::Spin, $business, [
            'reference' => $result['reward'],
        ]);
        $result['coinsEarned'] = $coins?->amount ?? 0;

        $this->notifyAfterSpin($customer, $business, $result['reward']->title, $result['reward']);

        return $result;
    }

    /**
     * Turn the wheel, signed in or not: "1 more spin" (turn again with the same
     * token) or a locked box. Never says what is in the box. Turning again
     * without a token gains nothing: a customer opens one box a day. Where the
     * shop switched it on, it may also stop on "better luck next time", which
     * uses the day's spin.
     *
     * @return array{result: 'again'|'box'|'luck', token: string}
     *
     * @throws ValidationException
     */
    public function draw(Business $business, ?User $customer = null, ?string $token = null): array
    {
        $this->mustBeOpen($business);
        if ($customer !== null) {
            $this->mustHaveSpin($customer, $business);
        }
        $box = $token === null ? null : SpinBox::query()
            ->where('token_hash', SpinBox::hashOf($token))->where('business_id', $business->id)
            ->whereNull('opened_at')->where('expires_at', '>', now())->first();
        if ($box?->kind !== null) {
            // Turned already: a box waits to be opened, and no luck stays no luck.
            return ['result' => $box->kind === SpinBox::LUCK ? 'luck' : 'box', 'token' => $token];
        }
        $this->mustTurnNow($business);
        $offers = $this->winnable($business);
        $this->mustHavePrizes($offers->count());
        if ($box === null) {
            $token = Str::random(48);
            $box = new SpinBox(['token_hash' => SpinBox::hashOf($token), 'business_id' => $business->id, 'agains' => 0]);
        }

        $kind = $this->pickKind($business, mayRepeat: $box->agains < (int) config('spin.max_again'), mayMiss: $box->agains === 0);
        if ($kind === 'again') {
            $box->agains++;
        } else {
            $box->kind = $kind;
            $box->offer_id = $kind === SpinBox::PRIZE ? $this->pickWeighted($offers)->id : null;
        }
        $box->expires_at = now()->addMinutes((int) config('spin.box_minutes'));
        if ($kind === SpinBox::LUCK && $customer !== null) {
            DB::transaction(function () use ($customer, $business, $box): void {
                User::query()->whereKey($customer->id)->lockForUpdate()->first();
                $this->mustHaveSpin($customer, $business);
                $box->customer_id = $customer->id;
                $box->save();
                $this->record($customer, $business, null, null, []);
            });
        } else {
            $box->save();
        }

        return ['result' => in_array($kind, ['again', SpinBox::LUCK], true) ? $kind : 'box', 'token' => $token];
    }

    /**
     * Open a locked box: the prize (or the coins) goes to this customer.
     *
     * @param  array{ip?: string|null, device?: string|null}  $meta
     * @return array{reward: Reward|null, offer: Offer|null, spin: Spin, coinsEarned: int}
     *
     * @throws ValidationException
     */
    public function open(User $customer, Business $business, string $token, array $meta = []): array
    {
        $this->mustBeOpen($business);

        $result = DB::transaction(function () use ($customer, $business, $token, $meta): array {
            // One at a time for a customer: two boxes opened together would give two prizes.
            User::query()->whereKey($customer->id)->lockForUpdate()->first();
            $this->lockShop($business);
            $box = SpinBox::query()->where('token_hash', SpinBox::hashOf($token))
                ->where('business_id', $business->id)->lockForUpdate()->first();
            if ($box === null || in_array($box->kind, [null, SpinBox::LUCK], true) || $box->opened_at !== null || $box->expires_at->isPast()) {
                throw ValidationException::withMessages(['token' => ['This box has expired. Spin again.']]);
            }
            $this->mustHaveSpin($customer, $business);
            $box->update(['opened_at' => now(), 'customer_id' => $customer->id]);

            if ($box->kind === SpinBox::COINS && ($coins = $this->boxOfCoins($customer, $business, $meta)) !== null) {
                return $coins;
            }

            // Coins were turned off, or the month's limit is reached: a shop prize instead. The
            // prize drawn stays good when its hours ended meanwhile, but not when it ran out.
            $left = $this->onTheWheel($business)->filter(fn (Offer $o) => $o->leftToday() !== 0);
            $now = $left->filter(fn (Offer $o) => $o->isInHours());
            $offer = $left->firstWhere('id', $box->offer_id) ?? ($now->isEmpty() ? null : $this->pickWeighted($now));
            if ($offer === null) {
                return $this->boxOfCoins($customer, $business, $meta)
                    ?? throw ValidationException::withMessages(['business' => ['Today’s prizes have just run out. Come back tomorrow!']]);
            }

            return $this->give($customer, $business, $offer, $meta) + ['coinsEarned' => 0];
        });

        $reward = $result['reward'];
        $this->notifyAfterSpin($customer, $business, $reward ? $reward->title : "{$result['coinsEarned']} coins", $reward);

        return $result;
    }

    /**
     * How many customers really opened a box here: today, else in the last 7
     * days. Null while too few did to be worth telling.
     *
     * @return array{people: int, period: 'today'|'week'}|null
     */
    public function openedLately(Business $business): ?array
    {
        $from = max(1, (int) config('spin.show_opened_from'));
        foreach (['today' => self::startOfToday(), 'week' => self::startOfToday()->subDays(6)] as $period => $since) {
            $people = SpinBox::query()->where('business_id', $business->id)
                ->where('opened_at', '>=', $since)
                ->whereNotIn('customer_id', User::query()->select('id')->where('is_demo', true))->distinct()->count('customer_id');
            if ($people >= $from) {
                return ['people' => $people, 'period' => $period];
            }
        }

        return null;
    }

    /** Coins a box may hold at this shop, 0 while coins are off. */
    public function coinsInBox(Business $business): int
    {
        return $this->loyalty->isEnabled($business) && (int) config('spin.odds.coins') > 0 ? max(0, (int) config('spin.coins')) : 0;
    }

    /**
     * @param  array{ip?: string|null, device?: string|null}  $meta
     * @return array{reward: null, offer: null, spin: Spin, coinsEarned: int}|null null when no coins can be given
     */
    private function boxOfCoins(User $customer, Business $business, array $meta): ?array
    {
        $coins = $this->loyalty->award($customer, CoinSource::Spin, $business, ['amount' => (int) config('spin.coins')]);

        return $coins === null ? null
            : ['reward' => null, 'offer' => null, 'spin' => $this->record($customer, $business, null, null, $meta), 'coinsEarned' => (int) $coins->amount];
    }

    /** Taken before anything is read: two winners at once must not take the last prize of the day twice. */
    private function lockShop(Business $business): void
    {
        Business::query()->whereKey($business->id)->lockForUpdate()->first();
    }

    /** @return Collection<int, Offer> */
    private function onTheWheel(Business $business): Collection
    {
        return $business->offers()->live()->lockForUpdate()->get();
    }

    /**
     * The prizes that can be won right now, or none while the wheel has too few.
     *
     * @return Collection<int, Offer>
     */
    private function winnable(Business $business): Collection
    {
        $offers = $this->onTheWheel($business);

        return $offers->count() < self::MIN_PRIZES ? $offers->take(0) : $offers->filter(fn (Offer $o) => $o->canBeWonNow())->values();
    }

    private function pickKind(Business $business, bool $mayRepeat, bool $mayMiss): string
    {
        $odds = [
            SpinBox::PRIZE => max(1, (int) config('spin.odds.prize')),
            'again' => $mayRepeat ? max(0, (int) config('spin.odds.again')) : 0,
            SpinBox::COINS => $this->coinsInBox($business) > 0 ? (int) config('spin.odds.coins') : 0,
            // Never after "1 more spin": who was promised another go gets a gift.
            SpinBox::LUCK => $mayMiss ? (int) config('spin.better_luck.'.($business->spin_better_luck ?: 'off'), 0) : 0,
        ];
        $roll = random_int(1, array_sum($odds));
        foreach ($odds as $kind => $part) {
            if (($roll -= $part) <= 0) {
                return $kind;
            }
        }

        return SpinBox::PRIZE;
    }

    private function mustBeOpen(Business $business): void
    {
        if ($business->status !== BusinessStatus::Active) {
            throw ValidationException::withMessages([
                'business' => ['This business is not accepting spins right now.'],
            ]);
        }
    }

    /** The wheel keeps the shop's hours. */
    private function mustTurnNow(Business $business): void
    {
        $opens = $business->openFrom(now());
        if ($opens->isFuture()) {
            throw ValidationException::withMessages(['business' => ['The spin opens with the shop, '.($opens->isSameDay(self::today()) ? 'at' : $opens->format('j M').', at').' '.$opens->format('g:i A').'.']]);
        }
    }

    private function mustHaveSpin(User $customer, Business $business): void
    {
        if ($this->hasSpunToday($customer, $business)) {
            throw ValidationException::withMessages([
                'spin' => ["You've already spun here today. Come back tomorrow!"],
            ]);
        }
    }

    private function mustHavePrizes(int $winnable): void
    {
        if ($winnable === 0) {
            throw ValidationException::withMessages([
                'business' => ['This business has no rewards available right now.'],
            ]);
        }
    }

    /**
     * Put the prize in the customer's wallet. Inside a transaction, offers locked.
     *
     * @param  array{ip?: string|null, device?: string|null}  $meta
     * @return array{reward: Reward, offer: Offer, spin: Spin}
     */
    private function give(User $customer, Business $business, Offer $offer, array $meta): array
    {
        if ($offer->remaining_quantity !== null && ! $customer->is_demo) {
            $offer->decrement('remaining_quantity');
        }

        $reward = Reward::create([
            'customer_id' => $customer->id,
            'business_id' => $business->id,
            'offer_id' => $offer->id,
            'title' => $offer->title,
            'reward_value' => $offer->reward_value,
            'type' => $offer->type->value,
            // Kept as they are today: the menu may change before it is used.
            ...($this->terms->value($business, $offer) ?? []),
            'status' => RewardStatus::Active,
            'won_at' => Carbon::now(),
            'expires_at' => $this->terms->spinUntil($business),
        ]);
        $business->increment('total_rewards');

        return ['reward' => $reward, 'offer' => $offer, 'spin' => $this->record($customer, $business, $offer, $reward, $meta)];
    }

    /** @param  array{ip?: string|null, device?: string|null}  $meta */
    private function record(User $customer, Business $business, ?Offer $offer, ?Reward $reward, array $meta): Spin
    {
        $business->increment('total_spins');

        return Spin::create([
            'customer_id' => $customer->id,
            'business_id' => $business->id,
            'offer_id' => $offer?->id,
            'reward_id' => $reward?->id,
            'ip_address' => $meta['ip'] ?? null,
            'device' => $meta['device'] ?? null,
        ]);
    }

    /** Notify the customer (won) and the business owner (engagement) after a spin. */
    private function notifyAfterSpin(User $customer, Business $business, string $prize, ?Reward $reward): void
    {
        $this->notifications->notify(
            $customer,
            NotificationType::RewardWon,
            'You won a reward! 🎉',
            "You won {$prize} at {$business->name}. Find it in your wallet.",
            array_filter(['link' => '/wallet', 'rewardId' => $reward?->uuid]),
        );

        if ($business->owner) {
            $this->notifications->notify(
                $business->owner,
                NotificationType::SpinActivity,
                'A customer just spun the wheel',
                "{$customer->name} won {$prize} at your shop.",
                ['link' => '/business/dashboard'],
            );
        }
    }

    /**
     * Weighted random pick over the offers by their `weight`.
     *
     * @param  Collection<int, Offer>  $offers
     */
    private function pickWeighted($offers): Offer
    {
        $total = (int) $offers->sum(fn (Offer $o) => max(1, $o->weight));
        $roll = random_int(1, $total);

        $cursor = 0;
        foreach ($offers as $offer) {
            $cursor += max(1, $offer->weight);
            if ($roll <= $cursor) {
                return $offer;
            }
        }

        return $offers->last();
    }
}
