<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BusinessStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\BusinessListItemResource;
use App\Http\Resources\PublicBusinessResource;
use App\Models\Business;
use App\Services\BusinessDiscoveryService;
use App\Services\GameService;
use App\Services\GameSetupService;
use App\Services\LootService;
use App\Services\RewardService;
use App\Services\ShopSeoService;
use App\Services\SpinnerService;
use App\Services\VisitService;
use App\Support\ApiResponse;
use App\Support\Festival;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public business profile opened from a QR scan (document/phase/02 §QR Code
 * Rules, phase/11 GET /business/{slug}). Works logged-out (shows profile, spin
 * locked); when authenticated it reports whether today's spin is still available.
 */
class PublicBusinessController extends Controller
{
    public function __construct(
        private readonly SpinnerService $spinner,
        private readonly BusinessDiscoveryService $discovery,
        private readonly VisitService $visits,
        private readonly GameService $games,
        private readonly ShopSeoService $seo,
    ) {}

    /** GET /businesses — discovery list (search / category / sort / nearby). */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->only(['search', 'category', 'city', 'sort', 'lat', 'lng', 'page', 'perPage', 'verified', 'featured', 'new', 'withContent']);
        $page = $this->discovery->list($filters, $request->user('sanctum'));

        return ApiResponse::success(
            data: BusinessListItemResource::collection($page->getCollection()),
            message: 'Businesses retrieved.',
            meta: [
                'currentPage' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'perPage' => $page->perPage(),
                'total' => $page->total(),
            ],
        );
    }

    /**
     * Constrain an orderItems sub-query to non-cancelled orders within the
     * "most ordered" window (config/orders.php) — the basis of the Popular badge.
     */
    private function orderedRecently($query)
    {
        return $query->whereHas('order', fn ($o) => $o
            ->where('status', '!=', 'cancelled')
            ->where('created_at', '>=', now()->subDays((int) config('orders.popular.window_days', 90))));
    }

    /** GET /businesses/{slug} */
    public function show(Request $request, string $slug): JsonResponse
    {
        $business = Business::where('slug', $slug)
            ->where('status', BusinessStatus::Active->value)
            ->with([
                'category',
                'gallery',
                'liveOffers',
                // Service layer (Phase 7.6): enabled modes + active dine-in tables.
                'serviceSetting',
                'tables' => fn ($q) => $q->where('status', 'active'),
                // Menu (Phase 7.4): visible products grouped into their sections,
                // with active promotions so effective prices show.
                'productCategories' => fn ($q) => $q->orderBy('position')->orderBy('name'),
                'products' => fn ($q) => $q->where('is_visible', true)
                    ->orderBy('position')->latest('id')->with(['category', 'promotions'])
                    ->withSum(['orderItems as order_count' => fn ($oi) => $this->orderedRecently($oi)], 'quantity'),
                'combos' => fn ($q) => $q->where('is_visible', true)
                    ->orderBy('position')->latest('id')->with('items.product')
                    ->withSum(['orderItems as order_count' => fn ($oi) => $this->orderedRecently($oi)], 'quantity'),
            ])
            ->withCount('followers')
            ->first();

        if ($business === null) {
            return ApiResponse::error('Business not found.', status: 404);
        }

        // Only combos running right now: one outside its start/end window
        // can't be ordered, so it must not sit on the menu either.
        $business->setRelation('combos', $business->combos->filter(fn ($c) => $c->isActiveNow())->values());

        // Optional auth: resolve the customer from a bearer token if one is
        // present, without requiring it (logged-out visitors still see the page).
        $user = $request->user('sanctum');

        // Whether THIS viewer follows the shop, for the Follow button. A
        // logged-out visitor is simply not following, and still sees the count.
        $business->setAttribute(
            'is_following',
            $user !== null && $business->followers()->where('customer_id', $user->id)->exists(),
        );
        $wheel = $this->spinner->wheel($business);

        // Count the profile open as a visit (document/phase/02 §Customer Visit).
        // Best-effort: analytics logging must never break the page load. The
        // owner's preview in Settings (?preview=1) is not a visit.
        try {
            if (! $request->boolean('preview')) {
                $this->visits->record($business, $user, $request);
            }
        } catch (\Throwable) {
            // swallow — visit tracking is non-critical
        }

        $running = $this->games->forShop($business, $user);

        return ApiResponse::success([
            'business' => new PublicBusinessResource($business),
            // Bill discount, come-back, loyalty progress and coupons — the
            // "why order here" strip. Guests see the rules, not their progress.
            'perks' => app(RewardService::class)->perks($business, $user),
            'spin' => [
                // It can be turned right now: the shop is open and a prize can be won.
                'available' => $wheel['open'],
                'endsAt' => $wheel['endsAt']?->toIso8601String(),
                // It has prizes but waits: when it opens.
                'opensAt' => $wheel['opensAt']?->toIso8601String(),
                // "Only 3 prizes left today"; what they are is never told.
                'left' => $wheel['left'],
                'requiresLogin' => $user === null,
                // One slice says "better luck next time", as the shop chose.
                'luck' => $business->spin_better_luck !== null,
                // Coins that may be in the box; 0 while the shop's coins are off.
                'coins' => $this->spinner->coinsInBox($business),
                'alreadySpunToday' => $user !== null
                    ? $this->spinner->hasSpunToday($user, $business)
                    : null,
                // "1,240 played · 860 won" -- only while the admin shows counts.
                ...SpinFeedController::counts($business),
                'opened' => SpinFeedController::showCounts() ? $this->spinner->openedLately($business) : null,
            ],
            // Food Tower games running now; empty where the shop has none.
            'games' => $running,
            // Listee Loot, where the admin turned it on; null = not offered.
            'loot' => app(LootService::class)->forShop($business),
            // The page opens with the game zone.
            'gameZone' => GameSetupService::zoneOpenFor($business, $wheel['open'] || $wheel['opensAt'] !== null || $running !== []),
            // What the shop front wears today; null = its everyday look.
            'festival' => Festival::today(),
            // The page's title, description and links for search engines.
            'seo' => $this->seo->head($business),
        ], 'Business profile.');
    }
}
