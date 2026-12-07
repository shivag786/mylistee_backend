<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Models\KhataEntry;
use App\Services\KhataService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The shop's khata (udhaar book): who owes what, their lines, money paid back
 * and old udhaar written in by hand.
 */
class KhataController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly KhataService $khata) {}

    /** GET /business/khata?search= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:40']]);

        return ApiResponse::success($this->khata->customers($this->business($request), $data['search'] ?? null), 'Khata.');
    }

    /** GET /business/khata/{phone} */
    public function show(Request $request, string $phone): JsonResponse
    {
        if (KhataService::phone($phone) === null) {
            return ApiResponse::error('Enter a valid 10-digit mobile number.', status: 422);
        }

        return ApiResponse::success($this->khata->ledger($this->business($request), $phone), 'Khata.');
    }

    /**
     * POST /business/khata/{phone} {type: payment|credit, amount, method?, name?, note?}
     * — money paid back (cash goes into today's drawer), or old udhaar.
     */
    public function store(Request $request, string $phone): JsonResponse
    {
        $business = $this->business($request);
        $data = $request->validate([
            'type' => ['required', Rule::in([KhataEntry::PAYMENT, KhataEntry::CREDIT])],
            'amount' => ['required', 'numeric', 'min:1', 'max:9999999'],
            'method' => ['nullable', Rule::in(['cod', 'upi', 'card'])],
            'name' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:160'],
        ]);

        $entry = $this->khata->add(
            $business,
            $phone,
            $data['type'],
            (float) $data['amount'],
            $data['method'] ?? null,
            $data['name'] ?? null,
            $data['note'] ?? null,
            $request->user(),
        );

        return ApiResponse::success(
            $this->khata->ledger($business, $entry->phone),
            $entry->type === KhataEntry::PAYMENT ? 'Payment saved.' : 'Udhaar added.',
            status: 201,
        );
    }

    /** DELETE /business/khata/entries/{uuid} — a line added by hand. */
    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $business = $this->business($request);
        $entry = KhataEntry::where('business_id', $business->id)->where('uuid', $uuid)->first();
        if ($entry === null) {
            return ApiResponse::error('Entry not found.', status: 404);
        }
        $this->khata->remove($entry);

        return ApiResponse::success($this->khata->ledger($business, $entry->phone), 'Removed.');
    }
}
