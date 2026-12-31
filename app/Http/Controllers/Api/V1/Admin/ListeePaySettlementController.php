<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\ListeePayService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin: Listee Pay settlements. Every shop's online payments and whether
 * they have reached the shop's bank. Those sent with Razorpay Route are set
 * by Razorpay; only the rest are marked by hand.
 */
class ListeePaySettlementController extends Controller
{
    public function __construct(private readonly ListeePayService $pay) {}

    /** GET /admin/listee-pay?status=pending&shop={uuid}&from&to&page */
    public function index(Request $request): JsonResponse
    {
        $d = $request->validate([
            'status' => ['nullable', Rule::in(ListeePayService::STATUSES)],
            'shop' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $shop = ! empty($d['shop']) ? Business::where('uuid', $d['shop'])->first() : null;
        $q = $this->pay->filter($this->pay->query($shop), $d['from'] ?? null, $d['to'] ?? null, $d['status'] ?? 'pending');
        $rows = $this->pay->load($q->with('business:id,uuid,name'))->map(fn ($p) => $this->pay->row($p, true))->values();
        $page = max(1, (int) $request->query('page', 1));
        $perPage = 50;

        // Per shop: what is still to send to the bank.
        $byShop = $rows->where('status', 'pending')->where('auto', false)->groupBy('shopId')->map(fn ($g) => [
            'shopId' => $g->first()['shopId'],
            'shop' => $g->first()['shop'],
            'count' => $g->count(),
            'amount' => round((float) $g->sum('youGet'), 2),
        ])->sortByDesc('amount')->values();

        return ApiResponse::success([
            'rows' => $rows->slice(($page - 1) * $perPage, $perPage)->values(),
            'byShop' => $byShop,
            'totals' => ['count' => $rows->count(), 'youGet' => round((float) $rows->sum('youGet'), 2), 'paid' => round((float) $rows->sum('paid'), 2),
                'fee' => round((float) $rows->sum('fee'), 2), 'gateway' => round((float) $rows->sum('costs.gateway'), 2),
                'settlement' => round((float) $rows->sum('costs.settlement'), 2), 'listee' => round((float) $rows->sum('costs.listee'), 2)],
            'meta' => ['page' => $page, 'perPage' => $perPage, 'total' => $rows->count(), 'lastPage' => max(1, (int) ceil($rows->count() / $perPage))],
        ], 'Listee Pay settlements.');
    }

    /** POST /admin/listee-pay/settle {ids: [payment uuid], settled: bool, reference?: UTR} */
    public function settle(Request $request): JsonResponse
    {
        $d = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['string', 'max:64'],
            'settled' => ['required', 'boolean'],
            'reference' => ['nullable', 'string', 'max:80'],
        ]);
        $n = $this->pay->settle($d['ids'], (bool) $d['settled'], isset($d['reference']) ? trim($d['reference']) : null, $request->user());

        return ApiResponse::success(['changed' => $n], $d['settled'] ? "{$n} marked as in the shop's bank." : "{$n} back to pending.");
    }
}
