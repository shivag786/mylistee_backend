<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Enums\RewardStatus;
use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Business\RewardOffersRequest;
use App\Http\Resources\CustomerOfferResource;
use App\Http\Resources\RedemptionResource;
use App\Services\RedemptionService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Reward redemption for the business owner (document/phase/11 §Redemption).
 * Scoped to the owner's own business.
 */
class RedemptionController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly RedemptionService $redemptions) {}

    /** POST /business/redeem/verify { code } — preview a code before redeeming. */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:16']]);
        $business = $request->user()->business();
        if ($business === null) {
            return ApiResponse::error('No business found for this account.', status: 404);
        }

        $reward = $this->redemptions->verify($business, $data['code']);

        return ApiResponse::success(new RedemptionResource($reward), 'Reward is valid.');
    }

    /** POST /business/redeem { code } — mark a reward redeemed. */
    public function redeem(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:16']]);
        $business = $request->user()->business();
        if ($business === null) {
            return ApiResponse::error('No business found for this account.', status: 404);
        }

        $reward = $this->redemptions->redeem($business, $data['code'], $request->user());

        return ApiResponse::success(new RedemptionResource($reward), 'Reward redeemed successfully.');
    }

    /** GET /business/customer-offers?tab&period&game&from&to&page — customers' offers, taken or not. */
    public function offers(RewardOffersRequest $request): JsonResponse
    {
        $list = $this->redemptions->offers($this->business($request), $request->filters());
        $offers = $list['offers'];

        return ApiResponse::success([
            'offers' => CustomerOfferResource::collection($offers->items()),
            'page' => ['current' => $offers->currentPage(), 'last' => $offers->lastPage(), 'total' => $offers->total()],
        ] + $list, 'Customer offers.');
    }

    /** POST /business/customer-offers/find { code } — whose offer it is, before it is given. */
    public function find(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:16']]);

        return ApiResponse::success(new CustomerOfferResource($this->redemptions->find($this->business($request), $data['code'])), 'Offer found.');
    }

    /** POST /business/customer-offers/{uuid}/taken — the customer has taken it. */
    public function taken(Request $request, string $uuid): JsonResponse
    {
        $reward = $this->redemptions->take($this->business($request), $uuid, $request->user());

        return ApiResponse::success(new CustomerOfferResource($reward), 'Marked as taken.');
    }

    /** GET /business/redemptions — recent redemptions for this business. */
    public function history(Request $request): JsonResponse
    {
        $business = $request->user()->business();
        if ($business === null) {
            return ApiResponse::error('No business found for this account.', status: 404);
        }

        $rewards = $business->rewards()
            ->where('status', RewardStatus::Redeemed->value)
            ->with('customer')
            ->latest('redeemed_at')
            ->limit(50)
            ->get();

        return ApiResponse::success(RedemptionResource::collection($rewards), 'Redemption history.');
    }
}
