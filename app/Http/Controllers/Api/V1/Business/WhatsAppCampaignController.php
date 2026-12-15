<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Services\WhatsApp\WhatsAppCampaignService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The owner's "WhatsApp offers" screen: ready-made templates, quota, sending. */
class WhatsAppCampaignController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly WhatsAppCampaignService $campaigns) {}

    /** GET /business/whatsapp */
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->campaigns->summary($this->business($request)), 'WhatsApp offers.');
    }

    /** POST /business/whatsapp */
    public function store(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $data = $request->validate([
            'template' => ['required', 'string', 'uuid'],
            'audience' => ['required', Rule::in([...array_keys(WhatsAppCampaignService::AUDIENCES), WhatsAppCampaignService::PICKED])],
            'phones' => ['required_if:audience,'.WhatsAppCampaignService::PICKED, 'array', 'max:'.WhatsAppCampaignService::MAX_PICKED],
            'phones.*' => ['string', 'max:20'],
            'values' => ['nullable', 'array'],
            'values.*' => ['nullable', 'string', 'max:200'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'draft' => ['nullable', 'string', 'max:64'],
        ]);

        $campaign = $this->campaigns->send($business, $request->user(), $data);

        return ApiResponse::success(
            ['id' => $campaign->uuid, 'recipients' => $campaign->recipients],
            "Sending on WhatsApp to {$campaign->recipients} customers.",
            201,
        );
    }

    /** POST /business/whatsapp/drafts · PUT /business/whatsapp/drafts/{uuid} */
    public function saveDraft(Request $request, ?string $uuid = null): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'string', 'max:100'],
            'values' => ['nullable', 'array'],
            'values.*' => ['nullable', 'string', 'max:200'],
            'audience' => ['required', Rule::in([...array_keys(WhatsAppCampaignService::AUDIENCES), WhatsAppCampaignService::PICKED])],
            'phones' => ['nullable', 'array', 'max:'.WhatsAppCampaignService::MAX_PICKED],
            'phones.*' => ['string', 'max:20'],
        ]);
        $business = $this->business($request);
        $this->campaigns->saveDraft($business, $uuid, $data);

        return ApiResponse::success(['drafts' => $this->campaigns->drafts($business)], 'Offer saved.', $uuid === null ? 201 : 200);
    }

    /** DELETE /business/whatsapp/drafts/{uuid} */
    public function deleteDraft(Request $request, string $uuid): JsonResponse
    {
        $business = $this->business($request);
        $this->campaigns->deleteDraft($business, $uuid);

        return ApiResponse::success(['drafts' => $this->campaigns->drafts($business)], 'Offer deleted.');
    }

    /** GET /business/whatsapp/people — everyone an offer can go to, to tick. */
    public function people(Request $request): JsonResponse
    {
        return ApiResponse::success(['people' => $this->campaigns->people($this->business($request))], 'Customers.');
    }

    /** GET /business/whatsapp/report?from&to&template&page */
    public function report(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'template' => ['nullable', 'string', 'max:64'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return ApiResponse::success($this->campaigns->report($this->business($request), $filters), 'WhatsApp report.');
    }

    /** GET /business/whatsapp/report/{uuid}?status */
    public function detail(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(['sent', 'delivered', 'read', 'failed', 'queued'])]]);
        $detail = $this->campaigns->detail($this->business($request), $uuid, $data['status'] ?? null);

        return $detail === null
            ? ApiResponse::error('Not found.', status: 404)
            : ApiResponse::success($detail, 'WhatsApp send.');
    }
}
