<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\ListeePayService;
use App\Services\Payouts\RouteService;
use App\Services\PlatformFeeService;
use App\Support\ApiResponse;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Listee Pay for the shop: every online payment from customers, the fee,
 * what the shop gets and whether it has reached the bank, plus an Excel file.
 */
class ListeePayController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly ListeePayService $pay) {}

    /** GET /business/listee-pay?from&to&status&page&perPage */
    public function index(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->allowed($request);
        $p = $this->params($request);
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(10, (int) $request->query('perPage', 30)));

        $rows = $this->pay->load($this->pay->filter($this->pay->query($business), $p['from'], $p['to'], $p['status']))
            ->map(fn ($x) => $this->pay->row($x))->values();

        return ApiResponse::success([
            'summary' => $this->pay->summary($business),
            'bank' => app(RouteService::class)->brief($business),
            // The one fee the shop gives on online payments.
            'feePercent' => app(PlatformFeeService::class)->onlinePercent(),
            'period' => [
                'paid' => round((float) $rows->sum('paid'), 2),
                'fee' => round((float) $rows->sum('fee'), 2),
                'youGet' => round((float) $rows->sum('youGet'), 2),
                'refunded' => round((float) $rows->sum('refunded'), 2),
                'count' => $rows->count(),
            ],
            'rows' => $rows->slice(($page - 1) * $perPage, $perPage)->values(),
            'meta' => ['page' => $page, 'perPage' => $perPage, 'total' => $rows->count(), 'lastPage' => max(1, (int) ceil($rows->count() / $perPage))],
        ], 'Listee Pay.');
    }

    /** POST /business/listee-pay/export {from, to, status} → a 15-minute download link (Excel). */
    public function export(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $this->allowed($request);
        $p = $this->params($request);
        $key = Crypt::encryptString((string) json_encode($p + ['business' => $business->id, 'expires' => now()->addMinutes(15)->timestamp]));

        return ApiResponse::success([
            'url' => route('listee-pay.download', ['key' => $key]),
            'filename' => $this->filename($business, $p),
        ], 'Your file is ready.');
    }

    /** GET /listee-pay/download?key=… — no sign-in; the sealed link is the key. */
    public function download(Request $request): Response
    {
        try {
            $job = json_decode(Crypt::decryptString((string) $request->query('key', '')), true);
        } catch (DecryptException) {
            $job = null;
        }
        if (! is_array($job) || ($job['expires'] ?? 0) < now()->timestamp) {
            return response('This download link has expired. Make it again.', 410, ['Content-Type' => 'text/plain']);
        }
        $business = Business::findOrFail($job['business']);
        $rows = $this->pay->load($this->pay->filter($this->pay->query($business), $job['from'], $job['to'], $job['status']))
            ->map(fn ($x) => $this->pay->row($x))->values()->all();
        $period = trim(($job['from'] ? Carbon::parse($job['from'])->format('d M Y') : 'Start').' to '.($job['to'] ? Carbon::parse($job['to'])->format('d M Y') : 'today'));

        return response($this->pay->xlsx($business, $rows, $period), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$this->filename($business, $job).'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function allowed(Request $request): void
    {
        abort_unless($request->user()->canAtShop('reports'), 403, 'Only someone who may see the reports can open Listee Pay.');
    }

    /** @return array{from: ?string, to: ?string, status: string} */
    private function params(Request $request): array
    {
        $d = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', Rule::in(ListeePayService::STATUSES)],
        ]);

        return ['from' => $d['from'] ?? null, 'to' => $d['to'] ?? null, 'status' => $d['status'] ?? 'all'];
    }

    /** @param array<string, mixed> $p */
    private function filename(Business $business, array $p): string
    {
        $period = ($p['from'] ?? null) ? $p['from'].(($p['to'] ?? null) && $p['to'] !== $p['from'] ? '_to_'.$p['to'] : '') : 'all';

        return (Str::slug($business->name) ?: 'shop')."-listee-pay-{$period}.xlsx";
    }
}
