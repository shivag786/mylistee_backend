<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\RewardService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer's loyalty rewards as scratch cards: one per step they reached
 * at a shop (3rd order, 5th order…), hidden until they scratch it open.
 */
class RewardCardController extends Controller
{
    public function __construct(private readonly RewardService $rewards) {}

    /** GET /rewards/cards */
    public function index(Request $request): JsonResponse
    {
        return ApiResponse::success($this->rewards->scratchCards($request->user()), 'Your reward cards.');
    }

    /** GET /rewards/loyalty?shop={slug} — the loyalty card of each shop they order from. */
    public function loyalty(Request $request): JsonResponse
    {
        $data = $request->validate(['shop' => ['nullable', 'string', 'max:255']]);

        return ApiResponse::success($this->rewards->loyaltyCards($request->user(), $data['shop'] ?? null), 'Your loyalty cards.');
    }

    /** POST /rewards/cards/{uuid}/reveal */
    public function reveal(Request $request, string $uuid): JsonResponse
    {
        $card = $this->rewards->reveal($request->user(), $uuid);
        if ($card === null) {
            return ApiResponse::error('Reward card not found.', status: 404);
        }

        return ApiResponse::success($card, 'Card scratched.');
    }
}
