<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Business\StoreBusinessRequest;
use App\Http\Requests\Api\V1\Business\UpdateBusinessRequest;
use App\Http\Resources\BusinessResource;
use App\Services\BusinessService;
use App\Services\DailyIdeaService;
use App\Services\GameSetupService;
use App\Services\OwnerTodayService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Business owner profile + dashboard (document/phase/07, phase/11 §Business
 * Owner Endpoints). Every action is scoped to the authenticated owner's own
 * business — ownership is enforced by resolving the business from the user.
 */
class BusinessController extends Controller
{
    public function __construct(private readonly BusinessService $businesses) {}

    /** GET /business/profile — the owner's business, or 404 if none yet. */
    public function show(Request $request): JsonResponse
    {
        $business = $request->user()->business();

        if ($business === null) {
            return ApiResponse::error('No business found for this account.', status: 404);
        }

        $business->load(['category', 'gallery', 'qrCode']);

        return ApiResponse::success(new BusinessResource($business), 'Business profile.');
    }

    /** POST /business — register a business (one per owner in the current plan). */
    public function store(StoreBusinessRequest $request): JsonResponse
    {
        $owner = $request->user();

        if ($owner->businesses()->exists()) {
            return ApiResponse::error(
                'You already have a business registered.',
                status: 409,
            );
        }

        $business = $this->businesses->register(
            owner: $owner,
            data: $request->businessData(),
            files: array_filter([
                'logo' => $request->file('logo'),
                'cover' => $request->file('cover'),
            ]),
            draft: $request->boolean('draft'),
        );

        return ApiResponse::success(
            data: new BusinessResource($business),
            message: 'Business created successfully.',
            status: 201,
        );
    }

    /** PUT /business/profile — update the owner's business. */
    public function update(UpdateBusinessRequest $request): JsonResponse
    {
        $business = $request->user()->business();

        if ($business === null) {
            return ApiResponse::error('No business found for this account.', status: 404);
        }

        $business = $this->businesses->update(
            business: $business,
            data: $request->businessData(),
            files: array_filter([
                'logo' => $request->file('logo'),
                'cover' => $request->file('cover'),
            ]),
            editor: $request->user(),
        );

        return ApiResponse::success(new BusinessResource($business), 'Business updated.');
    }

    /** POST /business/setup/complete — take a draft shop (from the vendor app) live. */
    public function completeSetup(Request $request): JsonResponse
    {
        $business = $request->user()->business();
        if ($business === null) {
            return ApiResponse::error('No business found for this account.', status: 404);
        }

        $business = $this->businesses->completeSetup($business);

        return ApiResponse::success(
            new BusinessResource($business->load(['category', 'gallery', 'qrCode'])),
            'Your shop is live! Customers can now see your menu.',
        );
    }

    /** GET /business/dashboard — headline metrics + onboarding + plan. */
    public function dashboard(Request $request, DailyIdeaService $dailyIdea, GameSetupService $games): JsonResponse
    {
        $business = $request->user()->business();

        if ($business === null) {
            return ApiResponse::error('No business found for this account.', status: 404);
        }

        $data = $this->businesses->dashboard($business);
        $data['business'] = new BusinessResource($data['business']);
        // Staff see the shop, not its money, unless allowed to see sales.
        if (! $request->user()->canAtShop('reports')) {
            unset($data['sales'], $data['metrics']);
        } else {
            $data['dailyIdea'] = $dailyIdea->forDashboard($business, $request->user());
            // The four games stand first on the dashboard of a shop that has them.
            if (GameSetupService::enabledFor($business) && $request->user()->canAtShop('marketing')) {
                $data['games'] = $games->overview($business);
                $data['dailyIdea']['showPopup'] = false;
            }
        }

        return ApiResponse::success($data, 'Dashboard data.');
    }

    /** POST /business/dashboard/daily-idea/seen — the popup was shown; it never opens again for this person. */
    public function dailyIdeaSeen(Request $request, DailyIdeaService $dailyIdea): JsonResponse
    {
        $business = $request->user()->business();
        if ($business === null) {
            return ApiResponse::error('No business found for this account.', status: 404);
        }
        $dailyIdea->markSeen($request->user());

        return ApiResponse::success(null, 'Seen.');
    }

    /**
     * GET /business/dashboard/today — the web dashboard's day: money by way of
     * payment, every bill, live orders, tables, staff, low stock, khata.
     * Each part only for someone allowed to see it.
     */
    public function today(Request $request, OwnerTodayService $today): JsonResponse
    {
        $business = $request->user()->business();
        if ($business === null) {
            return ApiResponse::error('No business found for this account.', status: 404);
        }

        return ApiResponse::success($today->today($business, $request->user()), 'Today.');
    }
}
