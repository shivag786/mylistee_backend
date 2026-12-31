<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessPayoutAccount;
use App\Services\Payouts\RouteService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The shop's bank account for direct payouts (Razorpay Route). Owner only —
 * staff never reach these routes (see EnforceStaffPermissions).
 */
class PayoutAccountController extends Controller
{
    public function __construct(private readonly RouteService $route) {}

    private function business(Request $request): ?Business
    {
        return $request->user()->business();
    }

    /** GET /business/payout-account */
    public function show(Request $request): JsonResponse
    {
        $business = $this->business($request);
        if ($business === null) {
            return ApiResponse::error('No business found for this account.', status: 404);
        }

        return ApiResponse::success($this->route->state($business), 'Bank payouts.');
    }

    /** POST /business/payout-account — shop details and bank account. */
    public function store(Request $request): JsonResponse
    {
        $business = $this->business($request);
        if ($business === null) {
            return ApiResponse::error('No business found for this account.', status: 404);
        }
        $created = filled($this->route->account($business)?->account_id);
        // Once the account exists the bank account can change on its own; the
        // other details come along only to correct them, and then all together.
        $details = $created ? 'required_with:legalName' : 'required';
        $personal = in_array($created ? $this->route->account($business)->business_type : $request->input('businessType'), ['individual', 'proprietorship'], true);
        $v = $request->validate([
            'legalName' => [$created ? 'nullable' : 'required', 'string', 'min:4', 'max:200'],
            'businessType' => [$created ? 'nullable' : 'required', Rule::in(BusinessPayoutAccount::BUSINESS_TYPES)],
            'subcategory' => ['nullable', Rule::in(BusinessPayoutAccount::SUBCATEGORIES)],
            'contactName' => [$details, 'nullable', 'string', 'min:4', 'max:120'],
            'email' => [$created ? 'nullable' : 'required', 'email', 'max:150'],
            'phone' => [$details, 'nullable', 'string', 'regex:/^[0-9+\-\s]{10,15}$/'],
            'street' => [$details, 'nullable', 'string', 'min:5', 'max:200'],
            'city' => [$details, 'nullable', 'string', 'min:2', 'max:100'],
            'state' => [$details, 'nullable', 'string', 'min:2', 'max:32'],
            'postalCode' => [$details, 'nullable', 'digits:6'],
            // One owner: the owner's own PAN, whose 4th letter is P.
            'pan' => [$details, 'nullable', 'string', $personal ? 'regex:/^[A-Za-z]{3}[Pp][A-Za-z][0-9]{4}[A-Za-z]$/' : 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'],
            'gst' => ['nullable', 'string', 'size:15'],
            'accountNumber' => ['required', 'string', 'regex:/^[0-9]{6,20}$/', 'confirmed'],
            'ifsc' => ['required', 'string', 'regex:/^[A-Za-z]{4}0[A-Za-z0-9]{6}$/'],
            'beneficiaryName' => ['required', 'string', 'min:3', 'max:120'],
        ], [
            'accountNumber.regex' => 'Enter the bank account number (digits only).',
            'accountNumber.confirmed' => 'The two account numbers don’t match.',
            'ifsc.regex' => 'Enter a valid IFSC code, like SBIN0001234.',
            'pan.regex' => $personal ? 'Enter the owner’s own PAN, like ABCPE1234F.' : 'Enter a valid PAN, like ABCDE1234F.',
            'pan.required' => 'Razorpay needs the PAN to verify the shop.',
            'contactName.min' => 'Enter the owner’s full name, as on the PAN card.',
            'postalCode.digits' => 'Enter the 6-digit PIN code.',
        ]);

        $account = $this->route->submit($business, $v);

        return ApiResponse::success(
            $this->route->state($business),
            $account->active() ? 'Bank account saved. Payments go straight to it.' : 'Sent to Razorpay. They put a small test amount in the account to check it.',
        );
    }

    /** POST /business/payout-account/refresh — ask Razorpay for the latest status. */
    public function refresh(Request $request): JsonResponse
    {
        $business = $this->business($request);
        if ($business === null) {
            return ApiResponse::error('No business found for this account.', status: 404);
        }
        $this->route->refresh($business);

        return ApiResponse::success($this->route->state($business), 'Status updated.');
    }
}
