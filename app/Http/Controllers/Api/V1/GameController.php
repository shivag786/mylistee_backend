<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\RewardResource;
use App\Models\Business;
use App\Services\GameService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Food Tower on a shop's page: start, finish, and take what was won. */
class GameController extends Controller
{
    public function __construct(private readonly GameService $games) {}

    /** POST /games/start { businessSlug, game } — no sign-in needed. */
    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'businessSlug' => ['required', 'string', Rule::exists('businesses', 'slug')],
            'game' => ['required', 'string', Rule::in(array_keys((array) config('games.levels')))],
        ]);
        $business = Business::where('slug', $data['businessSlug'])->firstOrFail();

        return ApiResponse::success($this->games->start($business, $data['game']), 'Started.');
    }

    /** POST /games/finish { token, layers } */
    public function finish(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'size:48'],
            'layers' => ['required', 'integer', 'min:0', 'max:255'],
        ]);

        return ApiResponse::success($this->games->finish($data['token'], (int) $data['layers'], $request->user('sanctum')), 'Finished.');
    }

    /** POST /games/claim { token, prizeId? } — into the wallet of the signed-in customer. */
    public function claim(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'size:48'],
            'prizeId' => ['nullable', 'uuid'],
        ]);
        $result = $this->games->claim($request->user(), $data['token'], $data['prizeId'] ?? null);

        return ApiResponse::success([
            'reward' => $result['reward'] ? new RewardResource($result['reward']->load('business')) : null,
            'coinsEarned' => $result['coinsEarned'],
            // The shop's WhatsApp message about it is on its way.
            'whatsapp' => $result['whatsapp'],
        ], 'It is in your Rewards.');
    }
}
