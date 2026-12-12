<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Business\VerifyPaymentRequest;
use App\Models\Payment;
use App\Services\WhatsApp\WhatsAppShopWalletService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * The recharge page the vendor app opens in the browser
 * (listee.org/recharge/{payment}): the app opens the Razorpay order while
 * signed in, then the page shows Razorpay Checkout for exactly that order.
 * No sign-in here — the payment id is a long random uuid, nothing private is
 * shown, and money is only added after Razorpay's signature checks out.
 */
class WhatsAppRechargeController extends Controller
{
    public function __construct(private readonly WhatsAppShopWalletService $wallet) {}

    /** GET /recharge/{uuid} */
    public function show(string $uuid): JsonResponse
    {
        $payment = $this->find($uuid);
        if ($payment === null) {
            return ApiResponse::error('Recharge not found.', status: 404);
        }
        $options = $this->wallet->checkoutOptions($payment, $payment->business);
        $options['prefill'] = ['name' => '', 'email' => '', 'contact' => ''];
        $options['balance'] = $payment->status === PaymentStatus::Captured ? $this->wallet->balance($payment->business) : null;

        return ApiResponse::success($options, 'Recharge.');
    }

    /** POST /recharge/{uuid}/verify */
    public function verify(VerifyPaymentRequest $request, string $uuid): JsonResponse
    {
        $payment = $this->find($uuid);
        if ($payment === null) {
            return ApiResponse::error('Recharge not found.', status: 404);
        }
        $result = $this->wallet->verify(
            $payment,
            (string) $request->validated('razorpayOrderId'),
            (string) $request->validated('razorpayPaymentId'),
            (string) $request->validated('razorpaySignature'),
        );

        return ApiResponse::success($result, 'WhatsApp balance added.');
    }

    private function find(string $uuid): ?Payment
    {
        return Payment::query()->where('uuid', $uuid)->where('purpose', WhatsAppShopWalletService::PURPOSE)
            ->with('business:id,uuid,name,owner_name,email,phone')->first();
    }
}
