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
 *   POST /business/games/{game}/start  {always | hours | endsAt, show, message, prizes}
 *   POST /business/games/{game}/stop
 *   POST /business/games/{game}/keep   what runs now stays until it is stopped
 *   POST /business/games/off-day       {day: 1 (Monday) … 7 | null}, for the wheel and all games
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

        return ApiResponse::success($this->games->page($business, $game, (int) $request->query('page', '1'), $request->boolean('sizes')), 'Game.');
    }

    public function start(StartGameRequest $request, string $game): JsonResponse
    {
        $business = $this->shop($request);
        $this->tower($game);
        $this->games->start($business, $game, $request->validated(), $request->user());

        return ApiResponse::success($this->games->page($business, $game, sizes: $request->boolean('sizes')), 'The game is on.');
    }

    public function stop(Request $request, string $game): JsonResponse
    {
        $business = $this->shop($request);
        $this->tower($game);
        $this->games->stop($business, $game);

        return ApiResponse::success($this->games->page($business, $game, sizes: $request->boolean('sizes')), 'The game is off.');
    }

    public function keep(Request $request, string $game): JsonResponse
    {
        abort_unless(in_array($game, GameSetupService::keys(), true), 404);
        $business = $game === GameSetupService::SPIN ? $this->business($request) : $this->shop($request);
        $this->games->keepOn($business, $game);

        return ApiResponse::success($this->games->page($business, $game, sizes: $request->boolean('sizes')), 'It runs every day now.');
    }

    public function offDay(Request $request): JsonResponse
    {
        $data = $request->validate(['day' => ['present', 'nullable', 'integer', 'between:1,7']]);
        $business = $this->business($request);
        $this->games->setOffDay($business, isset($data['day']) ? (int) $data['day'] : null);

        return ApiResponse::success(GameSetupService::times($business), 'Saved.');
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
