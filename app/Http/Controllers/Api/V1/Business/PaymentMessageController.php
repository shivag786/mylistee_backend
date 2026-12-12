<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessPosSetting;
use App\Services\WhatsApp\WhatsAppEventService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Payment message on WhatsApp: the shop's choice (off / send button / send by
 * itself after a counter bill) and the "Send payment on WhatsApp" button on an
 * unpaid order. The customer gets the amount and a Pay button that opens
 * listee.org/pay/{order} with the shop's UPI.
 */
class PaymentMessageController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly WhatsAppEventService $whatsapp) {}

    /** GET /business/payment-message */
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->payload($this->business($request)), 'Payment message.');
    }

    /** PUT /business/payment-message */
    public function update(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $data = $request->validate(['mode' => ['required', Rule::in(BusinessPosSetting::PAY_MESSAGE_MODES)]]);
        if ($data['mode'] !== 'off' && blank($business->posSettings()->upi_id)) {
            return ApiResponse::error('Add your UPI ID in Billing settings first, so the customer can pay.', ['mode' => ['Add your UPI ID in Billing settings first.']], 422);
        }

        $business->posSettings()->update(['pay_message' => $data['mode']]);
        $business->unsetRelation('posSetting');

        return ApiResponse::success($this->payload($business), 'Payment message saved.');
    }

    /** POST /business/orders/{uuid}/payment-message */
    public function send(Request $request, string $uuid): JsonResponse
    {
        $order = $this->business($request)->orders()->where('uuid', $uuid)->first();
        if ($order === null) {
            return ApiResponse::error('Order not found.', status: 404);
        }

        $result = $this->whatsapp->sendPayment($order);
        if (is_string($result)) {
            return ApiResponse::error($result, null, 422);
        }
        if ($result->status === 'failed') {
            return ApiResponse::error('Not sent: '.($result->error ?: 'WhatsApp did not take it.'), null, 422);
        }

        return ApiResponse::success(['status' => $result->status], "Payment message sent for order #{$order->token}.");
    }

    /** @return array<string, mixed> */
    private function payload(Business $business): array
    {
        $settings = $business->posSettings();

        return [
            'mode' => $settings->pay_message ?: 'off',
            'upiReady' => filled($settings->upi_id),
            // Listee has an approved payment template switched on.
            'ready' => $this->whatsapp->templateFor('order_payment') !== null,
        ];
    }
}
