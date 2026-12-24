<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\PublicOfferResource;
use App\Http\Resources\RewardResource;
use App\Models\Business;
use App\Services\SpinnerService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The spin action (document/phase/11 POST /spinner/spin). Authenticated
 * customers only; the backend decides the winning reward.
 */
class SpinnerController extends Controller
{
    public function __construct(private readonly SpinnerService $spinner) {}

    /** POST /spinner/draw { businessSlug, token? } — turn the wheel; no sign-in needed. */
    public function draw(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'businessSlug' => ['required', 'string', Rule::exists('businesses', 'slug')],
            'token' => ['nullable', 'string', 'size:48'],
        ]);
        $business = Business::where('slug', $validated['businessSlug'])->firstOrFail();

        return ApiResponse::success($this->spinner->draw($business, $request->user('sanctum'), $validated['token'] ?? null), 'Spun.');
    }

    /** POST /spinner/open { businessSlug, token } — open the box the wheel stopped on. */
    public function open(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'businessSlug' => ['required', 'string', Rule::exists('businesses', 'slug')],
            'token' => ['required', 'string', 'size:48'],
        ]);
        $business = Business::where('slug', $validated['businessSlug'])->firstOrFail();
        $result = $this->spinner->open($request->user(), $business, $validated['token'], [
            'ip' => $request->ip(),
            'device' => $request->userAgent(),
        ]);

        return ApiResponse::success([
            'reward' => $result['reward'] ? new RewardResource($result['reward']->load('business')) : null,
            'coinsEarned' => $result['coinsEarned'],
        ], 'The box is open.');
    }

    /** POST /spinner/spin { businessSlug } */
    public function spin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'businessSlug' => ['required', 'string', Rule::exists('businesses', 'slug')],
        ]);

        $business = Business::where('slug', $validated['businessSlug'])->firstOrFail();

        $result = $this->spinner->spin($request->user(), $business, [
            'ip' => $request->ip(),
            'device' => $request->userAgent(),
        ]);

        return ApiResponse::success([
            'reward' => new RewardResource($result['reward']->load('business')),
            'offer' => new PublicOfferResource($result['offer']),
            'coinsEarned' => $result['coinsEarned'],
        ], 'Congratulations! You won a reward.');
    }
}
