<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BusinessStatus;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\ShopSeoService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/** What the website writes into a shop's page before sending it (frontend scripts/site.php). Not a visit. */
class ShopSeoController extends Controller
{
    /** GET /businesses/{slug}/seo */
    public function show(string $slug, ShopSeoService $seo): JsonResponse
    {
        $page = Cache::remember("shop-seo:{$slug}", now()->addMinutes((int) config('seo.keep_minutes')), function () use ($slug, $seo): ?array {
            $business = Business::query()->where('slug', $slug)->where('status', BusinessStatus::Active->value)->first();

            return $business === null ? null : $seo->page($business);
        });

        return $page === null
            ? ApiResponse::error('Business not found.', status: 404)
            : ApiResponse::success($page, 'Shop page.');
    }
}
