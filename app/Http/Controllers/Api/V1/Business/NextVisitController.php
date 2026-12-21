<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Services\WhatsApp\NextVisitService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The shop's next-visit offer on WhatsApp (owner only).
 *
 *   GET /business/whatsapp/next-visit   offer, credits left, report (?days=&status=&page=)
 *   PUT /business/whatsapp/next-visit   save the offer / switch it on or off
 */
class NextVisitController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly NextVisitService $nextVisit) {}

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->nextVisit->screen($this->business($request), [
            'days' => $request->integer('days', 30),
            'status' => (string) $request->query('status', ''),
            'page' => $request->integer('page', 1),
        ]), 'Next-visit offer.');
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'active' => ['sometimes', 'boolean'],
            'type' => ['sometimes', 'in:percent,flat'],
            'value' => ['sometimes', 'numeric', 'min:1', 'max:100000'],
            'maxOff' => ['sometimes', 'nullable', 'numeric', 'min:1', 'max:100000'],
            'minBill' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000'],
            'minOrder' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000'],
            'validDays' => ['sometimes', 'integer', 'min:1', 'max:180'],
            // Send one of the shop's own coupons (its uuid), or null for the offer above.
            'couponId' => ['sometimes', 'nullable', 'string', 'max:64'],
        ]);
        if (($data['type'] ?? null) === 'percent' && isset($data['value']) && $data['value'] > 90) {
            return ApiResponse::error('A percent offer can be at most 90%.', ['value' => ['A percent offer can be at most 90%.']], 422);
        }
        $business = $this->business($request);
        $offer = $this->nextVisit->save($business, $data);

        return ApiResponse::success($this->nextVisit->screen($business), $offer->active
            ? 'Next-visit offer is ON. Every paid POS bill with a mobile gets it on WhatsApp.'
            : 'Next-visit offer saved. It is OFF.');
    }
}
