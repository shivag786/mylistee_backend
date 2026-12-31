<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessPosSetting;
use App\Services\PlanAccessService;
use App\Services\ReportPackService;
use App\Services\TaxService;
use App\Services\UpiPaymentService;
use App\Support\ApiResponse;
use App\Support\BillDesign;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * GST billing settings: GSTIN and legal name for the bill, tax-inclusive or
 * not, the default GST rate, a service charge, round-off, the invoice prefix,
 * the shop's UPI ID for a pay-by-UPI QR on unpaid bills, and the business
 * day's start hour. Staff can read them (the bill printer
 * needs them); only the owner changes them.
 */
class BillingController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly TaxService $tax, private readonly PlanAccessService $access) {}

    /** GET /business/billing */
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->payload($this->business($request)), 'Billing settings.');
    }

    /** GET /business/billing/gst-month — GST on this month's paid bills, so far. */
    public function gstMonth(Request $request, ReportPackService $reports): JsonResponse
    {
        $business = $this->business($request);
        $today = $business->businessDateOf();
        $from = substr($today, 0, 8).'01';

        return ApiResponse::success(['from' => $from, 'to' => $today] + $reports->gstTotals($business, $from, $today), 'GST this month.');
    }

    /** PUT /business/billing */
    public function update(Request $request, UpiPaymentService $upi): JsonResponse
    {
        $business = $this->business($request);
        $data = $request->validate([
            'gstEnabled' => ['sometimes', 'boolean'],
            // 15-character GSTIN: 2-digit state, PAN, entity, Z, check.
            'gstin' => ['nullable', 'string', 'regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/'],
            'legalName' => ['nullable', 'string', 'max:160'],
            'fssai' => ['nullable', 'string', 'regex:/^[0-9]{14}$/'],
            'pricesIncludeTax' => ['sometimes', 'boolean'],
            'defaultTaxRate' => ['sometimes', 'numeric', Rule::in([0, 5, 12, 18, 28])],
            'serviceChargePercent' => ['sometimes', 'numeric', 'min:0', 'max:20'],
            'roundOff' => ['sometimes', 'boolean'],
            'invoicePrefix' => ['nullable', 'string', 'max:5', 'regex:/^[A-Za-z0-9]*$/'],
            'billFooter' => ['nullable', 'string', 'max:200'],
            // name@bank, as UPI apps show it under the shop's QR.
            'upiId' => ['nullable', 'string', 'max:100', PayWaysController::UPI_ID_RULE],
            // A new UPI ID needs the owner's login PIN.
            'pin' => ['nullable', 'string', 'max:12'],
            'upiName' => ['nullable', 'string', 'max:60'],
            'upiQrOnBill' => ['sometimes', 'boolean'],
            'upiQrWithAmount' => ['sometimes', 'boolean'],
            'dayStartHour' => ['sometimes', 'integer', 'min:0', 'max:8'],
        ], [
            'gstin.regex' => 'Enter a valid 15-character GSTIN, e.g. 08ABCDE1234F1Z5.',
            'fssai.regex' => 'FSSAI licence number is 14 digits.',
            'invoicePrefix.regex' => 'Use letters and numbers only.',
            'upiId.regex' => 'Enter a UPI ID like shopname@okaxis.',
        ]);
        if (array_key_exists('upiId', $data) && $data['upiId'] !== null) {
            $data['upiId'] = strtolower(trim($data['upiId']));
        }
        if (array_key_exists('upiName', $data)) {
            $name = trim(preg_replace('/\s+/', ' ', (string) $data['upiName']));
            $data['upiName'] = $name === '' ? null : $name;
        }

        $settings = $business->posSettings();
        $upiId = array_key_exists('upiId', $data) ? $data['upiId'] : $settings->upi_id;
        $qrOn = $data['upiQrOnBill'] ?? $settings->upi_qr_on_bill;
        if ($qrOn && $upiId === null) {
            return ApiResponse::error('Add your UPI ID to print the QR on bills.', ['upiId' => ['Add your UPI ID to print the QR on bills.']], 422);
        }

        if (! empty($data['gstEnabled']) && empty($data['gstin'] ?? $business->gst)) {
            return ApiResponse::error('Add your GSTIN to charge GST.', ['gstin' => ['Add your GSTIN to charge GST.']], 422);
        }

        // Where the money goes: PIN and an alert to the owner when it changes.
        if (array_key_exists('upiId', $data)) {
            $upi->saveId($business, $request->user(), $data['upiId'], array_key_exists('upiName', $data) ? $data['upiName'] : $settings->upi_name, $data['pin'] ?? null);
            $settings = $business->posSettings();
        }

        if (array_key_exists('gstin', $data)) {
            $business->forceFill(['gst' => $data['gstin'] !== null ? strtoupper($data['gstin']) : null])->save();
        }

        $map = [
            'gstEnabled' => 'gst_enabled', 'legalName' => 'legal_name', 'fssai' => 'fssai',
            'pricesIncludeTax' => 'prices_include_tax', 'defaultTaxRate' => 'default_tax_rate',
            'serviceChargePercent' => 'service_charge_percent', 'roundOff' => 'round_off',
            'invoicePrefix' => 'invoice_prefix', 'billFooter' => 'bill_footer', 'dayStartHour' => 'day_start_hour',
            'upiName' => 'upi_name', 'upiQrOnBill' => 'upi_qr_on_bill', 'upiQrWithAmount' => 'upi_qr_with_amount',
        ];
        $fields = [];
        foreach ($map as $key => $column) {
            if (array_key_exists($key, $data)) {
                $fields[$column] = $key === 'invoicePrefix' && $data[$key] !== null ? strtoupper($data[$key]) : $data[$key];
            }
        }
        // "No GST number" is an answer too: the setup list does not ask again.
        if (array_key_exists('gstEnabled', $data)) {
            $fields['gst_answered'] = true;
        }
        $business->posSettings()->update($fields);
        $business->unsetRelation('posSetting');

        return ApiResponse::success($this->payload($business), 'Billing settings saved.');
    }

    /**
     * PUT /business/bill-design — how the printed bill is laid out (null: the
     * standard bill). Not part of the GST billing plan: every shop prints bills.
     */
    public function saveDesign(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $data = $request->validate(BillDesign::rules(), BillDesign::messages());
        $business->posSettings()->update([
            'bill_design' => $data['design'] === null ? null : BillDesign::tidy($data['design']),
        ]);
        $business->unsetRelation('posSetting');

        return ApiResponse::success($this->payload($business), 'Bill design saved.');
    }

    /** @return array<string, mixed> */
    private function payload(Business $business): array
    {
        /** @var BusinessPosSetting $s */
        $s = $business->posSettings();

        return [
            'available' => $this->access->allows($business, 'billing'),
            'active' => $this->tax->active($business),
            'gstEnabled' => $s->gst_enabled,
            'gstAnswered' => $s->gst_answered || $s->gst_enabled,
            'gstin' => $business->gst,
            'legalName' => $s->legal_name,
            'fssai' => $s->fssai,
            'pricesIncludeTax' => $s->prices_include_tax,
            'defaultTaxRate' => (float) $s->default_tax_rate,
            'serviceChargePercent' => (float) $s->service_charge_percent,
            'roundOff' => $s->round_off,
            'invoicePrefix' => $s->invoice_prefix,
            'billFooter' => $s->bill_footer,
            'billDesign' => $s->bill_design,
            'upiId' => $s->upi_id,
            'upiName' => $s->upi_name,
            // Bills that are not paid yet carry a QR the customer scans to pay by UPI.
            'upiQrOnBill' => $s->upi_qr_on_bill && $s->upi_id !== null,
            'upiQrWithAmount' => $s->upi_qr_with_amount,
            'dayStartHour' => $s->day_start_hour,
            // Restaurant service (SAC) code printed on GST bills.
            'sac' => '996331',
        ];
    }
}
