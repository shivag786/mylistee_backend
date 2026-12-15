<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Models\BusinessServiceSetting;
use App\Services\UpsellService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The shop sets its suggestions up once: kinds on/off, pairs, while-you-wait picks. */
class UpsellSetupController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly UpsellService $upsell) {}

    /** GET /business/upsell */
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->upsell->setup($this->business($request)), 'Suggestions.');
    }

    /** PUT /business/upsell */
    public function update(Request $request): JsonResponse
    {
        $kinds = implode(',', BusinessServiceSetting::UPSELL_KINDS);
        $validated = $request->validate([
            'switches' => ['sometimes', 'array:'.$kinds],
            'switches.*' => ['boolean'],
            'waitItems' => ['sometimes', 'array', 'max:8'],
            'waitItems.*' => ['string', 'max:64'],
            'pairs' => ['sometimes', 'array', 'max:300'],
            'pairs.*.productId' => ['required', 'string', 'max:64'],
            'pairs.*.pairsWith' => ['present', 'array', 'max:4'],
            'pairs.*.pairsWith.*' => ['string', 'max:64'],
        ]);

        return ApiResponse::success($this->upsell->save($this->business($request), $validated), 'Suggestions saved.');
    }
}
