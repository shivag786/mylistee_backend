<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Business;
use App\Models\Combo;
use App\Models\Order;
use App\Models\ShopNextVisitOffer;
use App\Models\User;
use App\Services\AiAdvisor\AdvisorStatsService;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * The owner dashboard's "today's way to sell more": one simple step a day the
 * shop has not taken yet, with the shop's own numbers on what it is missing.
 * The popup opens once a day per person, on their first visit to the
 * dashboard; the server remembers it, so a second device does not repeat it.
 *
 * Only real counts leave this class. Costs no AI tokens.
 */
class DailyIdeaService
{
    public function __construct(
        private readonly PlanAccessService $access,
        private readonly AdvisorStatsService $stats,
    ) {}

    /**
     * @return array{ideas: list<string>, showPopup: bool, windowDays: int, visits: int, customerOrders: int, lapsedCustomers: int, orderingOpen: bool}
     */
    public function forDashboard(Business $business, User $user): array
    {
        $days = max(7, (int) config('ai_advisor.window_days', 30));
        $since = now()->subDays($days);
        $ideas = $this->ideas($business, $since);

        return [
            'ideas' => $ideas,
            'showPopup' => $ideas !== [] && ! $this->store()->has($this->key($business, $user)),
            'windowDays' => $days,
            'visits' => $business->visits()->where('created_at', '>=', $since)->count(),
            // Orders customers placed themselves; counter bills are not from a shop visit on Listee.
            'customerOrders' => Order::query()->where('business_id', $business->id)
                ->where('created_at', '>=', $since)
                ->where(fn ($q) => $q->whereNull('source')->orWhere('source', '!=', 'counter'))
                ->where('status', '!=', OrderStatus::AwaitingPayment->value)
                ->count(),
            'lapsedCustomers' => $this->stats->lapsedCount($business),
            'orderingOpen' => $business->ordering_approved !== false && $this->access->orderingOpen($business),
        ];
    }

    public function markSeen(Business $business, User $user): void
    {
        $this->store()->put($this->key($business, $user), true, $this->today()->endOfDay());
    }

    /**
     * Steps not taken yet, starting from a different one each day.
     *
     * @return list<string>
     */
    private function ideas(Business $business, Carbon $since): array
    {
        $done = [
            'qr' => (bool) $business->qrCode?->download_count,
            'bill' => Order::query()->where('business_id', $business->id)->where('source', 'counter')
                // A walk-in's number is kept on the bill; customer_id is set only for Listee accounts.
                ->where(fn ($q) => $q->whereNotNull('delivery_phone')->orWhereNotNull('customer_id'))
                ->where('created_at', '>=', $since)->exists(),
            'combo' => Combo::query()->where('business_id', $business->id)->where('is_visible', true)->get()
                ->contains(fn (Combo $c) => $c->isActiveNow(now())),
            'spin' => $business->offers()->live()->count() >= SpinnerService::MIN_PRIZES,
            'whatsapp' => ShopNextVisitOffer::query()->where('business_id', $business->id)->where('active', true)->exists(),
        ];
        $open = array_keys(array_filter($done, fn (bool $d) => ! $d));
        if ($open === []) {
            return [];
        }
        $start = $this->today()->dayOfYear % count($open);

        return [...array_slice($open, $start), ...array_slice($open, 0, $start)];
    }

    private function today(): Carbon
    {
        return now((string) config('app.business_timezone', 'Asia/Kolkata'));
    }

    private function key(Business $business, User $user): string
    {
        return 'daily-idea:'.$business->id.':'.$user->id.':'.$this->today()->toDateString();
    }

    /** The limiter store (file in production; the default cache there is `null`). */
    private function store(): Repository
    {
        return Cache::store(config('cache.limiter') ?: 'file');
    }
}
