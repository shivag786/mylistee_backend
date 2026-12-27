<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BusinessStatus;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Coupon;
use App\Models\RewardRule;
use App\Services\RewardService;
use App\Services\SpinnerService;
use App\Support\ApiResponse;
use App\Support\FeedRanker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The coupon tickets on the home page: what anyone can use at a shop today.
 *  - `code`: a shop's coupon code (never one earned by a single customer);
 *  - `bill`: the automatic discount above a bill amount;
 *  - `loyalty`: the first reward on the shop's loyalty card;
 *  - `spin`: a wheel that is open now, or opens later today.
 *
 * Two per shop at most, shops near the viewer first.
 *
 * GET /home/coupons?city=&lat=&lng=&limit=
 */
class HomeCouponController extends Controller
{
    private const POOL = 120;

    private const PER_SHOP = 2;

    /** Codes lead, then the shop's own rules, then a try at the wheel. */
    private const ORDER = ['code' => 0, 'bill' => 1, 'loyalty' => 2, 'spin' => 3];

    public function __construct(
        private readonly RewardService $rewards,
        private readonly SpinnerService $spinner,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $limit = max(1, min((int) $request->query('limit', 8), 30));
        $ranker = FeedRanker::fromRequest($request);

        $shops = Business::query()
            ->where('status', BusinessStatus::Active->value)
            ->inCity((string) $request->query('city', ''))
            ->where(fn ($q) => $q
                ->whereHas('offers', fn ($o) => $o->live(), '>=', SpinnerService::MIN_PRIZES)
                ->orWhereHas('rewardSetting')
                ->orWhereIn('id', Coupon::query()->select('business_id')
                    ->where('active', true)->whereNull('customer_id')->whereNull('phone')))
            ->with('rewardSetting')
            ->latest('id')
            ->limit(self::POOL)
            ->get();

        $tickets = $shops
            ->flatMap(fn (Business $b) => collect($this->tickets($b))->take(self::PER_SHOP)->map(fn (array $t) => $t + [
                'business' => ['slug' => $b->slug, 'name' => $b->name, 'distanceMeters' => $ranker->distance($b)],
                'score' => $ranker->shopScore($b),
            ]))
            ->sortBy([
                fn (array $a, array $b) => $b['score'] <=> $a['score'],
                fn (array $a, array $b) => self::ORDER[$a['kind']] <=> self::ORDER[$b['kind']],
            ])
            ->take($limit)
            ->map(fn (array $t) => collect($t)->except('score')->all())
            ->values();

        return ApiResponse::success($tickets, 'Coupons.');
    }

    /** @return list<array<string, mixed>> */
    private function tickets(Business $business): array
    {
        $blank = ['code' => null, 'minBill' => null, 'atOrder' => null, 'startsAt' => null, 'endsAt' => null];
        $out = [];

        if ($this->rewards->enabled()) {
            foreach ($this->rewards->couponsFor($business, null) as $coupon) {
                $out[] = [
                    'kind' => 'code',
                    'label' => $coupon->label(),
                    'code' => $coupon->code,
                    'minBill' => $coupon->min_bill !== null ? (float) $coupon->min_bill : null,
                    'endsAt' => $coupon->expires_at?->toIso8601String(),
                ] + $blank;
            }
            if ($bill = $business->rewardSetting?->bill_discount) {
                $out[] = [
                    'kind' => 'bill',
                    'label' => RewardRule::label($bill['type'], (float) $bill['value'], $bill['max_off'] ?? null),
                    'minBill' => (float) $bill['min_bill'],
                ] + $blank;
            }
            if ($step = $this->rewards->loyaltySteps($business->rewardSetting?->loyalty)['steps'][0] ?? null) {
                $out[] = [
                    'kind' => 'loyalty',
                    'label' => RewardRule::label($step['type'], (float) $step['value'], $step['max_off'] ?? null),
                    'minBill' => ! empty($step['min_bill']) ? (float) $step['min_bill'] : null,
                    'atOrder' => (int) $step['at'],
                ] + $blank;
            }
        }

        $wheel = $this->spinner->wheel($business);
        if ($wheel['open'] || $wheel['opensAt']?->isSameDay(now($wheel['opensAt']->timezone))) {
            $out[] = [
                'kind' => 'spin',
                'label' => 'Free spin',
                'startsAt' => $wheel['open'] ? null : $wheel['opensAt']->toIso8601String(),
                'endsAt' => $wheel['endsAt']?->toIso8601String(),
            ] + $blank;
        }

        return $out;
    }
}
