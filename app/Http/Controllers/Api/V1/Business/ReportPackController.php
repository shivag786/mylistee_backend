<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\ReportHistoryService;
use App\Services\ReportPackService;
use App\Support\ApiResponse;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ready reports to download: item-wise, GST, staff, khata ageing and more.
 * Only people who may see the shop's sales get these.
 */
class ReportPackController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly ReportPackService $pack) {}

    /** POST /business/reports/pack {report, format: pdf|xlsx, from, to} → a 15-minute link. */
    public function export(Request $request): JsonResponse
    {
        $business = $this->business($request);
        if (! $request->user()->canAtShop('reports')) {
            return ApiResponse::error('Only people who may see sales can download these reports.', status: 403);
        }
        $data = $request->validate([
            'report' => ['required', Rule::in(array_keys(ReportPackService::KINDS))],
            'format' => ['required', Rule::in(['pdf', 'xlsx'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $from = $data['from'] ?? $business->businessDateOf();
        $to = $data['to'] ?? $from;
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1 > ReportHistoryService::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => ['Pick at most one year at a time.']]);
        }

        $key = Crypt::encryptString((string) json_encode([
            'kind' => 'pack',
            'business' => $business->id,
            'report' => $data['report'],
            'format' => $data['format'],
            'from' => $from,
            'to' => $to,
            'expires' => now()->addMinutes(15)->timestamp,
        ]));

        return ApiResponse::success([
            'url' => route('reports.pack.download', ['key' => $key]),
            'filename' => $this->filename($business, $data['report'], $from, $to, $data['format']),
        ], 'Your file is ready.');
    }

    /** GET /reports/pack-download?key=… — the sealed link is the key. */
    public function download(Request $request): Response
    {
        try {
            $job = json_decode(Crypt::decryptString((string) $request->query('key', '')), true);
        } catch (DecryptException) {
            $job = null;
        }
        if (! is_array($job) || ($job['kind'] ?? null) !== 'pack' || ($job['expires'] ?? 0) < now()->timestamp) {
            return response('This download link has expired. Make the report again.', 410, ['Content-Type' => 'text/plain']);
        }
        $business = Business::find($job['business']);
        if ($business === null) {
            abort(404);
        }

        $report = $this->pack->build($business, $job['report'], $job['from'], $job['to']);
        $period = $job['report'] === 'khata' ? 'As of '.Carbon::parse($business->businessDateOf())->format('d M Y')
            : ($job['from'] === $job['to'] ? Carbon::parse($job['from'])->format('d M Y')
                : Carbon::parse($job['from'])->format('d M Y').' to '.Carbon::parse($job['to'])->format('d M Y'));
        $name = $this->filename($business, $job['report'], $job['from'], $job['to'], $job['format']);

        return $job['format'] === 'xlsx'
            ? response($this->pack->xlsx($business, $report, $period), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$name.'"',
                'Cache-Control' => 'no-store',
            ])
            : response($this->pack->pdf($business, $report, $period), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$name.'"',
                'Cache-Control' => 'no-store',
            ]);
    }

    private function filename(Business $business, string $report, string $from, string $to, string $format): string
    {
        $slug = Str::slug($business->name) ?: 'shop';
        $period = $from === $to ? $from : $from.'_to_'.$to;

        return "{$slug}-{$report}-{$period}.{$format}";
    }
}
