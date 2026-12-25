<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Business\StartGameRequest;
use App\Models\Business;
use App\Services\GameSetupService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The shop's games (web panel).
 *
 *   GET  /business/games               the four boxes
 *   GET  /business/games/{game}        one game: state, menu to choose prizes from, winners
 *   POST /business/games/{game}/start  {hours, show, message, prizes}
 *   POST /business/games/{game}/stop
 */
class GameController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly GameSetupService $games) {}

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::success($this->games->overview($this->shop($request)), 'Games.');
    }

    public function show(Request $request, string $game): JsonResponse
    {
        // Every shop has the wheel, so its report is there for all.
        $business = $game === GameSetupService::SPIN ? $this->business($request) : $this->shop($request);
        abort_unless(in_array($game, GameSetupService::keys(), true), 404);

        return ApiResponse::success($this->games->page($business, $game, (int) $request->query('page', '1')), 'Game.');
    }

    public function start(StartGameRequest $request, string $game): JsonResponse
    {
        $business = $this->shop($request);
        $this->tower($game);
        $this->games->start($business, $game, $request->validated(), $request->user());

        return ApiResponse::success($this->games->page($business, $game), 'The game is on.');
    }

    public function stop(Request $request, string $game): JsonResponse
    {
        $business = $this->shop($request);
        $this->tower($game);
        $this->games->stop($business, $game);

        return ApiResponse::success($this->games->page($business, $game), 'The game is off.');
    }

    private function shop(Request $request): Business
    {
        $business = $this->business($request);
        abort_unless(GameSetupService::enabledFor($business), 404, 'Games are not on for this shop yet.');

        return $business;
    }

    /** The wheel starts and stops with its own prizes, not here. */
    private function tower(string $game): void
    {
        abort_unless(array_key_exists($game, (array) config('games.levels')), 404);
    }
}
