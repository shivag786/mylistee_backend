<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\LootPlay;
use App\Services\LootService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Listee Loot on a shop's page. A trial: it counts plays and gives no prize. */
class LootController extends Controller
{
    /** POST /loot/plays { businessSlug, source, caught, won } — no sign-in needed. */
    public function store(Request $request, LootService $loot): JsonResponse
    {
        $data = $request->validate([
            'businessSlug' => ['required', 'string', Rule::exists('businesses', 'slug')],
            'source' => ['required', Rule::in(LootPlay::SOURCES)],
            'caught' => ['required', 'integer', 'min:0', 'max:'.LootService::MAX_CAUGHT],
            'won' => ['required', 'boolean'],
        ]);
        $business = Business::query()->where('slug', $data['businessSlug'])->firstOrFail();
        unset($data['businessSlug']);
        $loot->record($business, $request->user('sanctum'), $data);

        return ApiResponse::success(null, 'Counted.');
    }
}
