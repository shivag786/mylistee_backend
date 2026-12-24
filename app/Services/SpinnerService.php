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
        return $business->spins()
            ->where('customer_id', $customer->id)
            ->where('created_at', '>=', self::startOfToday())
            ->count() >= self::SPINS_PER_DAY;
    }

    /** Whether the business can currently be spun (active + has live offers). */
    public function isSpinnable(Business $business): bool
    {
        return $business->status === BusinessStatus::Active
            && $business->offers()->live()->count() >= self::MIN_PRIZES;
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

        $result = DB::transaction(function () use ($customer, $business, $meta): array {
            /** @var Collection<int, Offer> $offers */
            $offers = $business->offers()->live()->lockForUpdate()->get();
            $this->mustHavePrizes($offers->count());

            return $this->give($customer, $business, $this->pickWeighted($offers), $meta);
        });

        // Award Listee Coins for the spin (best-effort — never blocks the win).
        $coins = $this->loyalty->award($customer, CoinSource::Spin, $business, [
            'reference' => $result['reward'],
        ]);
        $result['coinsEarned'] = $coins?->amount ?? 0;

        $this->notifyAfterSpin($customer, $business, $result['reward']->reward_value ?: $result['reward']->title, $result['reward']);

        return $result;
    }

    /**
     * Turn the wheel, signed in or not: "1 more spin" (turn again with the same
     * token) or a locked box. Never says what is in the box. Turning again
     * without a token gains nothing: a customer opens one box a day.
     *
     * @return array{result: 'again'|'box', token: string}
     *
     * @throws ValidationException
     */
    public function draw(Business $business, ?User $customer = null, ?string $token = null): array
    {
        $this->mustBeOpen($business);
        if ($customer !== null) {
            $this->mustHaveSpin($customer, $business);
        }
        $offers = $business->offers()->live()->get();
        $this->mustHavePrizes($offers->count());

        $box = $token === null ? null : SpinBox::query()
            ->where('token_hash', SpinBox::hashOf($token))->where('business_id', $business->id)
            ->whereNull('opened_at')->where('expires_at', '>', now())->first();
        if ($box?->kind !== null) {
            return ['result' => 'box', 'token' => $token]; // already won: it waits to be opened
        }
        if ($box === null) {
            $token = Str::random(48);
            $box = new SpinBox(['token_hash' => SpinBox::hashOf($token), 'business_id' => $business->id, 'agains' => 0]);
        }

        $kind = $this->pickKind($business, mayRepeat: $box->agains < (int) config('spin.max_again'));
        if ($kind === 'again') {
            $box->agains++;
        } else {
            $box->kind = $kind;
            $box->offer_id = $kind === SpinBox::PRIZE ? $this->pickWeighted($offers)->id : null;
        }
        $box->expires_at = now()->addMinutes((int) config('spin.box_minutes'));
        $box->save();

        return ['result' => $kind === 'again' ? 'again' : 'box', 'token' => $token];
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
            $box = SpinBox::query()->where('token_hash', SpinBox::hashOf($token))
                ->where('business_id', $business->id)->lockForUpdate()->first();
            if ($box === null || $box->kind === null || $box->opened_at !== null || $box->expires_at->isPast()) {
                throw ValidationException::withMessages(['token' => ['This box has expired. Spin again.']]);
            }
            $this->mustHaveSpin($customer, $business);
            $box->update(['opened_at' => now(), 'customer_id' => $customer->id]);

            if ($box->kind === SpinBox::COINS) {
                $coins = $this->loyalty->award($customer, CoinSource::Spin, $business, ['amount' => (int) config('spin.coins')]);
                if ($coins !== null) {
                    $spin = $this->record($customer, $business, null, null, $meta);

                    return ['reward' => null, 'offer' => null, 'spin' => $spin, 'coinsEarned' => (int) $coins->amount];
                }
                // Coins were turned off, or the month's limit is reached: a shop prize instead.
            }

            /** @var Collection<int, Offer> $offers */
            $offers = $business->offers()->live()->lockForUpdate()->get();
            $this->mustHavePrizes($offers->count(), 1);

            // The prize drawn may have run out while the customer signed in.
            $offer = $offers->firstWhere('id', $box->offer_id) ?? $this->pickWeighted($offers);

            return $this->give($customer, $business, $offer, $meta) + ['coinsEarned' => 0];
        });

        $reward = $result['reward'];
        $this->notifyAfterSpin($customer, $business, $reward ? ($reward->reward_value ?: $reward->title) : "{$result['coinsEarned']} coins", $reward);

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
                ->where('opened_at', '>=', $since)->distinct()->count('customer_id');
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

    private function pickKind(Business $business, bool $mayRepeat): string
    {
        $odds = [
            SpinBox::PRIZE => max(1, (int) config('spin.odds.prize')),
            'again' => $mayRepeat ? max(0, (int) config('spin.odds.again')) : 0,
            SpinBox::COINS => $this->coinsInBox($business) > 0 ? (int) config('spin.odds.coins') : 0,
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

    private function mustHaveSpin(User $customer, Business $business): void
    {
        if ($this->hasSpunToday($customer, $business)) {
            throw ValidationException::withMessages([
                'spin' => ["You've already spun here today. Come back tomorrow!"],
            ]);
        }
    }

    private function mustHavePrizes(int $live, int $needed = self::MIN_PRIZES): void
    {
        if ($live < $needed) {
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
        if ($offer->remaining_quantity !== null) {
            $offer->decrement('remaining_quantity');
        }

        $reward = Reward::create([
            'customer_id' => $customer->id,
            'business_id' => $business->id,
            'offer_id' => $offer->id,
            'title' => $offer->title,
            'reward_value' => $offer->reward_value,
            'type' => $offer->type->value,
            'status' => RewardStatus::Active,
            'won_at' => Carbon::now(),
            'expires_at' => $this->rewardExpiry($offer),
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

    /** Reward stays valid until the offer ends (at least 24h from now). */
    private function rewardExpiry(Offer $offer): Carbon
    {
        $expiry = Carbon::parse($offer->ends_at->toDateString(), self::today()->getTimezone())->endOfDay()->setTimezone((string) config('app.timezone'));

        return $expiry->isPast() ? Carbon::now()->addDay() : $expiry;
    }
}
