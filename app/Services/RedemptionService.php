<?php

namespace App\Services;

use App\Enums\CoinSource;
use App\Enums\NotificationType;
use App\Enums\RewardStatus;
use App\Models\Business;
use App\Models\Reward;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reward redemption at the counter (document/phase/07 §Redemption, phase/02
 * §Redemption). The business scans/enters the customer's reward code; the
 * backend validates ownership + state and marks it redeemed. Duplicate
 * redemption is prevented by a row lock + status check inside a transaction.
 * The `rewards` table is the single source of truth — no separate ledger table.
 */
class RedemptionService
{
    /** Offers on one page of the shop's list. */
    private const PER_PAGE = 24;

    public function __construct(
        private readonly NotificationService $notifications,
        private readonly LoyaltyService $loyalty,
    ) {}

    /**
     * Look up a reward by code for this business and assert it is redeemable.
     *
     * @throws ValidationException
     */
    public function verify(Business $business, string $code): Reward
    {
        $reward = $business->rewards()
            ->with('customer')
            ->where('code', strtoupper(trim($code)))
            ->first();

        if ($reward === null) {
            throw ValidationException::withMessages([
                'code' => ['No reward found with this code for your business.'],
            ]);
        }

        if ($reward->status === RewardStatus::Redeemed) {
            throw ValidationException::withMessages([
                'code' => ['This reward was already redeemed on '.$reward->redeemed_at?->format('d M Y').'.'],
            ]);
        }

        if ($reward->status === RewardStatus::Expired || $reward->isExpired()) {
            throw ValidationException::withMessages([
                'code' => ['This reward has expired and can no longer be redeemed.'],
            ]);
        }

        return $reward;
    }

    /**
     * Redeem a reward code. Returns the redeemed reward.
     *
     * @throws ValidationException
     */
    public function redeem(Business $business, string $code, User $redeemer): Reward
    {
        return $this->use($business, ['code' => strtoupper(trim($code))], $redeemer, 'code');
    }

    /**
     * The shop ticks an offer off in its list: the customer has taken it, no PIN needed.
     *
     * @throws ValidationException
     */
    public function take(Business $business, string $uuid, User $redeemer): Reward
    {
        return $this->use($business, ['uuid' => $uuid], $redeemer, 'offer');
    }

    /**
     * Customers' offers at this shop, newest first: those not taken yet (by the day they
     * were won; the ones that ran out stay in the list) or those taken (by the day they were).
     *
     * @param  array{period: string, tab: string, page?: int, from?: string, to?: string}  $filters  validated
     * @return array{from: string|null, to: string|null, today: string, counts: array{waiting: int, taken: int}, stillOpen: int, offers: LengthAwarePaginator<int, Reward>}
     */
    public function offers(Business $business, array $filters): array
    {
        $today = $business->businessDateOf();
        $before = fn (int $days): string => Carbon::parse($today)->subDays($days)->toDateString();
        [$from, $to] = match ($filters['period']) {
            'yesterday' => [$before(1), $before(1)],
            'week' => [$before(6), $today],
            'custom' => [$filters['from'], $filters['to']],
            default => [$today, $today],
        };
        $start = $business->businessDayWindow($from)[0];
        $end = $business->businessDayWindow($to)[1];
        // Every offer that still works, whichever day it was won.
        $open = $filters['period'] === 'open';

        $waiting = $open
            ? $business->rewards()->usable()
            : $business->rewards()->where('status', '!=', RewardStatus::Redeemed->value)->where('won_at', '>=', $start)->where('won_at', '<', $end);
        $taken = $business->rewards()->where('status', RewardStatus::Redeemed->value)
            ->where('redeemed_at', '>=', $start)->where('redeemed_at', '<', $end);

        $isTaken = $filters['tab'] === 'taken';
        $offers = ($isTaken ? clone $taken : clone $waiting)
            ->with(['customer:id,name,phone', 'gamePrize:id,game_run_id', 'gamePrize.run:id,game'])
            ->latest($isTaken ? 'redeemed_at' : 'won_at')->latest('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));

        return [
            'from' => $open ? null : $from,
            'to' => $open ? null : $to,
            'today' => $today,
            'counts' => ['waiting' => $waiting->count(), 'taken' => $taken->count()],
            // Won on other days than these, and still good: easily missed.
            'stillOpen' => $open ? 0 : $business->rewards()->usable()
                ->where(fn ($q) => $q->where('won_at', '<', $start)->orWhere('won_at', '>=', $end))->count(),
            'offers' => $offers,
        ];
    }

    /**
     * @param  array<string, string>  $which
     *
     * @throws ValidationException
     */
    private function use(Business $business, array $which, User $redeemer, string $field): Reward
    {
        $reward = DB::transaction(function () use ($business, $which, $redeemer, $field): Reward {
            $reward = $business->rewards()->where($which)->lockForUpdate()->first();

            // Checked under the lock, so two taps cannot use it twice.
            $problem = match (true) {
                $reward === null => $field === 'code' ? 'No reward found with this code for your business.' : 'This offer is not from your shop.',
                $reward->status === RewardStatus::Redeemed => 'The customer has already taken this offer.',
                ! $reward->isRedeemable() => 'This offer has expired.',
                default => null,
            };
            if ($problem !== null) {
                throw ValidationException::withMessages([$field => [$problem]]);
            }

            $reward->update([
                'status' => RewardStatus::Redeemed,
                'redeemed_at' => Carbon::now(),
                'redeemed_by' => $redeemer->id,
            ]);

            return $reward->fresh('customer');
        });

        if ($reward->customer) {
            $prize = $reward->title;
            $this->notifications->notify(
                $reward->customer,
                NotificationType::RewardRedeemed,
                'Reward redeemed ✅',
                "Your reward \"{$prize}\" was redeemed at {$business->name}.",
                ['link' => '/wallet'],
            );

            // Bonus coins for completing a redemption at the counter.
            $this->loyalty->award($reward->customer, CoinSource::Redeem, $business, [
                'reference' => $reward,
            ]);
        }

        return $reward;
    }
}
