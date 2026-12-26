<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Services\GrowService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The owner's Grow page (web panel and vendor app).
 *
 *   GET  /business/grow             running combos, offers, coupons and spin prizes, with use counts
 *   POST /business/grow/spin-again  the last day's spin prizes again, for today
 *   POST /business/grow/better-luck {level: off|rarely|sometimes}  "better luck next time" on the wheel
 *   POST /business/grow/stop        {type: combo|promotion|coupon|prize, id}
 */
class GrowController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly GrowService $grow) {}

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::success($this->grow->summary($this->business($request)), 'Grow.');
    }

    /** POST /business/grow/spin-again — the last day's prizes back on the wheel, for today. */
    public function spinAgain(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $count = $this->grow->spinAgain($business, $request->user());

        return ApiResponse::success($this->grow->summary($business), $count.($count === 1 ? ' prize is' : ' prizes are').' on the wheel today.');
    }

    public function betterLuck(Request $request): JsonResponse
    {
        $data = $request->validate(['level' => ['required', Rule::in(['off', ...array_keys((array) config('spin.better_luck'))])]]);
        $business = $this->business($request);
        $this->grow->setBetterLuck($business, $data['level']);

        return ApiResponse::success($this->grow->summary($business), 'Saved.');
    }

    public function stop(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['combo', 'promotion', 'coupon', 'prize'])],
            'id' => ['required', 'string', 'max:64'],
        ]);
        $business = $this->business($request);
        $this->grow->stop($business, $data['type'], $data['id']);

        return ApiResponse::success($this->grow->summary($business), 'Stopped.');
    }
}
