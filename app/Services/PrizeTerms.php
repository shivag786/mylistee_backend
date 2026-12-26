<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Offer;
use App\Models\Product;
use App\Support\Always;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What a prize is worth and till when it works: the same for the wheel and the
 * games, for the customer and for the shop.
 */
class PrizeTerms
{
    /**
     * The menu price of what an offer is on and what the winner pays for it,
     * read from the offer's words ("₹20 off momo", "10% off momo", "Free tea
     * with momo", "momo + tea for ₹99", "Free tea"). Null when it is not on something in
     * the menu ("10% off next bill"): a price is never made up.
     *
     * @return array{normal_price: float, pay_price: float}|null
     */
    public function value(Business $business, Offer $offer): ?array
    {
        $title = trim($offer->title);
        /** @var Collection<int, Product> $products */
        $products = $business->products()->with('promotions')->get();
        $dish = function (string $name) use ($products): ?float {
            $product = $products->first(fn (Product $p) => $this->same($p->name, $name));

            return $product?->menuPrice()[1];
        };

        if (preg_match('/^(?:₹\s?([\d,]+)|(\d{1,2})%) off (.+)$/iu', $title, $m)) {
            $combo = $business->combos()->get()->first(fn ($c) => $this->same($c->name, $m[3]));
            $normal = $combo !== null ? (float) $combo->combo_price : $dish($m[3]);
            if ($normal === null) {
                return null;
            }
            // After a % the winner pays whole rupees, and at least a little less.
            $pay = $m[2] !== ''
                ? max(1.0, min(round($normal * (100 - (int) $m[2]) / 100), ceil($normal) - 1))
                : $normal - $this->number($m[1]);

            return $this->pair($normal, $pay);
        }

        if (preg_match('/^(.+) for ₹\s?([\d,]+)$/iu', $title, $m)) {
            $normal = 0.0;
            foreach (explode(' + ', $m[1]) as $part) {
                preg_match('/^(?:(\d+)× )?(.+)$/u', $part, $bits);
                $price = $dish($bits[2] ?? '');
                if ($price === null) {
                    return null;
                }
                $normal += $price * max(1, (int) ($bits[1] ?: 1));
            }

            return $this->pair($normal, $this->number($m[2]));
        }

        if (preg_match('/^free (.+)$/iu', $title, $m)) {
            $gift = $dish($m[1]);
            if ($gift === null) {
                $product = $products->sortByDesc(fn (Product $p) => mb_strlen($p->name))->first(fn (Product $p) => str_starts_with(mb_strtolower($m[1]), mb_strtolower(trim($p->name)).' with '));
                $gift = $product?->menuPrice()[1];
            }

            return $this->pair($gift, 0.0);
        }

        return null;
    }

    /**
     * The last moment of a prize won on the wheel now: some hours on, counted
     * from the reopening where the shop is shut for a while.
     */
    public function spinUntil(Business $business): Carbon
    {
        $from = $business->isTemporarilyClosed() ? $business->closed_until->copy() : now();

        return $from->addHours(max(1, (int) config('spin.prize_hours')));
    }

    /**
     * The last moment of a game's prize good through `$day`: when the shop closes
     * that day, or its midnight where the shop gave no hours. Won too late to
     * use (closed, or about to), it works till the next closing.
     */
    public function until(Business $business, Carbon $day): Carbon
    {
        $zone = (string) config('app.business_timezone', 'Asia/Kolkata');
        $day = Carbon::parse($day->toDateString(), $zone);
        $soonest = now($zone)->addMinutes((int) config('spin.min_use_minutes'));
        if ($business->isTemporarilyClosed()) {
            $soonest = $soonest->max($business->closed_until->copy()->setTimezone($zone)->addMinutes((int) config('spin.min_use_minutes')));
        }
        $day = $day->max($soonest->copy()->startOfDay());
        $end = $business->closingOn($day);
        if ($end->lt($soonest)) {
            $end = $business->closingOn($day->copy()->addDay());
        }

        return $end->setTimezone((string) config('app.timezone'));
    }

    /**
     * When the wheel stops: the last moment with enough prizes on it.
     * Null while it is off, and when they stay till the shop stops them.
     */
    public function wheelEnds(Business $business): ?Carbon
    {
        return Always::end($business->offers()->live()->get()->map(fn (Offer $o) => $o->endMoment())->sortDesc()->values()->get(SpinnerService::MIN_PRIZES - 1));
    }

    /** @return array{normal_price: float, pay_price: float}|null */
    private function pair(?float $normal, ?float $pay): ?array
    {
        return $normal === null || $pay === null || $pay < 0 || $pay >= $normal
            ? null
            : ['normal_price' => round($normal, 2), 'pay_price' => round($pay, 2)];
    }

    private function same(string $a, string $b): bool
    {
        return mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    }

    private function number(string $digits): float
    {
        return (float) str_replace(',', '', $digits);
    }
}
