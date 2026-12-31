<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\OrderPaymentService;
use App\Services\PlatformFeeService;
use App\Services\ServiceSettingService;
use App\Services\UpiPaymentService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * How customers pay this shop: cash, the shop's own UPI and Listee Pay, and for
 * how long a second order joins the first bill. Owner only.
 */
class PayWaysController extends Controller
{
    use ResolvesBusiness;

    /** The UPI ID as UPI apps write it: name@bank. */
    public const UPI_ID_RULE = 'regex:/^[A-Za-z0-9._-]{2,256}@[A-Za-z][A-Za-z0-9.-]{1,64}$/';

    public function __construct(
        private readonly ServiceSettingService $settings,
        private readonly UpiPaymentService $upi,
        private readonly OrderPaymentService $payments,
        private readonly PlatformFeeService $fees,
    ) {}

    /** GET /business/pay-ways */
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->payload($this->business($request)), 'Ways to pay.');
    }

    /** PUT /business/pay-ways — only the switches sent are changed. */
    public function update(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $data = $request->validate([
            'cash' => ['sometimes', 'boolean'],
            'upi' => ['sometimes', 'boolean'],
            'autoPaid' => ['sometimes', 'boolean'],
            'repeatMinutes' => ['sometimes', 'integer', Rule::in([0, ...config('orders.repeat.choices')])],
        ]);
        if (($data['upi'] ?? false) && blank($business->posSettings()->upi_id)) {
            return ApiResponse::error('Set your UPI ID first.', ['upi' => ['Set your UPI ID first.']], 422);
        }

        $map = ['cash' => 'cod_enabled', 'upi' => 'upi_enabled', 'autoPaid' => 'upi_auto_paid', 'repeatMinutes' => 'repeat_minutes'];
        $fields = [];
        foreach ($map as $key => $column) {
            if (array_key_exists($key, $data)) {
                $fields[$column] = $data[$key];
            }
        }
        $this->settings->for($business)->update($fields);
        $business->unsetRelation('serviceSetting');

        return ApiResponse::success($this->payload($business), 'Saved.');
    }

    /** PUT /business/upi { upiId, upiName, pin } — a new ID needs the owner's login PIN. */
    public function saveUpi(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $data = $request->validate([
            'upiId' => ['nullable', 'string', 'max:100', self::UPI_ID_RULE],
            'upiName' => ['nullable', 'string', 'max:60'],
            'pin' => ['nullable', 'string', 'max:12'],
        ], ['upiId.regex' => 'Enter a UPI ID like shopname@okaxis.']);

        $name = trim(preg_replace('/\s+/', ' ', (string) ($data['upiName'] ?? '')));
        $this->upi->saveId($business, $request->user(), $data['upiId'] ?? null, $name === '' ? null : $name, $data['pin'] ?? null);
        // Saved from "Set your UPI": customers can pay it straight away.
        if (filled($data['upiId'] ?? null)) {
            $this->settings->for($business)->update(['upi_enabled' => true]);
            $business->unsetRelation('serviceSetting');
        }

        return ApiResponse::success($this->payload($business), 'Your UPI is saved.');
    }

    /** @return array<string, mixed> */
    private function payload(Business $business): array
    {
        $setting = $this->settings->for($business);
        $pos = $business->posSettings();

        return [
            'cash' => (bool) $setting->cod_enabled,
            'upi' => [
                'on' => $setting->upi_enabled && filled($pos->upi_id),
                'id' => $pos->upi_id,
                'name' => $pos->upi_name,
                'autoPaid' => (bool) $setting->upi_auto_paid,
            ],
            'listeePay' => [
                'on' => ! $business->online_pay_hidden,
                'blocker' => $this->payments->onlinePayBlocker($business),
                'feePercent' => $this->fees->gatewayPercent(),
            ],
            // 0: a second order is always a new bill.
            'repeatMinutes' => $setting->repeatMinutes(),
            'repeatChoices' => array_values(config('orders.repeat.choices')),
        ];
    }
}
