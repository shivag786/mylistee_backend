<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\PlayWinnerResource;
use App\Models\Business;
use App\Services\AdminPlayService;
use App\Services\GameSetupService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The wheel and the games of all shops, and who won what. Read only. */
class PlayController extends Controller
{
    public function __construct(private readonly AdminPlayService $plays) {}

    /** GET /admin/plays?period — totals, and the shops to choose from. */
    public function index(Request $request): JsonResponse
    {
        $period = $request->validate($this->periodRule())['period'] ?? AdminPlayService::ALL;

        return ApiResponse::success(['totals' => $this->plays->totals($period), 'shops' => $this->plays->shops($period)], 'Spins and games.');
    }

    /** GET /admin/plays/{uuid}?period&game&result&page — one shop: each game's state, and its winners. */
    public function show(Request $request, string $uuid): JsonResponse
    {
        $filters = $request->validate($this->periodRule() + [
            'game' => ['nullable', Rule::in(GameSetupService::keys())],
            'result' => ['nullable', Rule::in(['all', 'waiting', 'taken'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $business = Business::query()->where('uuid', $uuid)->firstOrFail();
        ['counts' => $counts, 'winners' => $winners] = $this->plays->winners($business, $filters);

        return ApiResponse::success([
            'shop' => ['id' => $business->uuid, 'name' => $business->name, 'city' => $business->city],
            'games' => $this->plays->games($business, $filters['period'] ?? AdminPlayService::ALL),
            'counts' => $counts,
            'winners' => PlayWinnerResource::collection($winners->items()),
            'page' => ['current' => $winners->currentPage(), 'last' => $winners->lastPage(), 'total' => $winners->total()],
        ], 'Spins and games of the shop.');
    }

    /** @return array<string, list<mixed>> */
    private function periodRule(): array
    {
        return ['period' => ['nullable', Rule::in(AdminPlayService::PERIODS)]];
    }
}
