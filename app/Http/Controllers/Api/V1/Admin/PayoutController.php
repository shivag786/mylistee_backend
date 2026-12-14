<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Payment;
use App\Services\Payouts\CakePaySettings;
use App\Services\Payouts\RouteService;
use App\Services\Payouts\RouteSettings;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin → Shop payouts (Razorpay Route): the switch, Listee's share, every
 * shop's bank account status and the transfers sent.
 */
class PayoutController extends Controller
{
    public function __construct(
        private readonly RouteService $route,
        private readonly RouteSettings $settings,
        private readonly CakePaySettings $cakePay,
    ) {}

    /** @return array<string, mixed> */
    private function state(): array
    {
        return $this->route->adminState() + ['cakePay' => $this->cakePay->all()];
    }

    /** GET /admin/payouts */
    public function index(): JsonResponse
    {
        return ApiResponse::success($this->state(), 'Shop payouts.');
    }

    /** PUT /admin/payouts/settings */
    public function settings(Request $request): JsonResponse
    {
        $v = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'keepPercent' => ['sometimes', 'numeric', 'min:0', 'max:20'],
            'holdCakes' => ['sometimes', 'boolean'],
            // Listee Pay fee on cake payments: who bears it, the percent and GST on it.
            'cakePay' => ['sometimes', 'array'],
            'cakePay.payer' => ['sometimes', 'in:'.implode(',', CakePaySettings::PAYERS)],
            'cakePay.percent' => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'cakePay.gstPercent' => ['sometimes', 'numeric', 'min:0', 'max:28'],
        ]);
        if (isset($v['cakePay'])) {
            $this->cakePay->save($v['cakePay']);
            unset($v['cakePay']);
        }
        if ($v !== []) {
            $this->settings->update($v);
        }

        return ApiResponse::success($this->state(), 'Saved.');
    }

    /** POST /admin/payouts/accounts/{business}/refresh */
    public function refreshAccount(int $business): JsonResponse
    {
        $this->route->refresh(Business::findOrFail($business));

        return ApiResponse::success($this->route->adminState(), 'Status updated.');
    }

    /** POST /admin/payouts/transfers/{uuid}/retry — send a waiting or failed transfer again. */
    public function retry(string $uuid): JsonResponse
    {
        $payment = Payment::where('uuid', $uuid)->firstOrFail();
        if (in_array($payment->transfer_status, ['waiting', 'failed'], true) && ! filled($payment->transfer_id)) {
            $this->route->transfer($payment);
        }

        return ApiResponse::success($this->route->adminState(), $payment->fresh()->transfer_id ? 'Sent to the shop.' : 'Not sent yet — see the reason.');
    }

    /** POST /admin/payouts/transfers/{uuid}/release — let held money go to the shop. */
    public function release(string $uuid): JsonResponse
    {
        $this->route->release(Payment::where('uuid', $uuid)->firstOrFail());

        return ApiResponse::success($this->route->adminState(), 'Released to the shop.');
    }
}
