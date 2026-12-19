<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\User;
use App\Services\ReportHistoryService;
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
 * Reports & history: every money entry for a stretch of days with filters,
 * the day-by-day report, and the same as a PDF or Excel file.
 *
 * A cashier who handles the drawer but may not see sales gets the drawer only
 * (cash bills, cash in, cash out, the cash count).
 */
class ReportHistoryController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly ReportHistoryService $reports) {}

    /** GET /business/reports/history?from&to&kind&method&staff&page&perPage */
    public function history(Request $request): JsonResponse
    {
        $business = $this->business($request);
        [$params, $full] = $this->params($request, $business);
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(10, (int) $request->query('perPage', 30)));

        $data = $this->reports->build($business, $params['from'], $params['to'], $params);
        if (! $full) {
            $data = ReportHistoryService::cashOnly($data);
        }
        $rows = $data['rows'];

        return ApiResponse::success([
            'from' => $data['from'],
            'to' => $data['to'],
            'today' => $business->businessDateOf(),
            'full' => $full,
            'summary' => $data['summary'],
            'days' => $data['days'],
            'staff' => $data['staff'],
            'hiddenTotal' => $full ? $this->reports->hiddenCount($business) : 0,
            'rows' => array_values(array_map(fn ($r) => array_diff_key($r, ['byId' => 1]) + ['staffId' => $r['byId']], array_slice($rows, ($page - 1) * $perPage, $perPage))),
            'meta' => ['page' => $page, 'perPage' => $perPage, 'total' => count($rows), 'lastPage' => max(1, (int) ceil(count($rows) / $perPage))],
        ], 'Report history.');
    }

    /**
     * POST /business/reports/export {format: pdf|xlsx, report: transactions|daily, from, to, kind?, method?, staff?}
     * A short-lived download link, so the browser or the phone can save the file.
     */
    public function export(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $extra = $request->validate([
            'format' => ['required', Rule::in(['pdf', 'xlsx'])],
            'report' => ['nullable', Rule::in(['transactions', 'daily'])],
        ]);
        [$params, $full] = $this->params($request, $business);

        // The link carries what to build, sealed with the app key, for 15 minutes.
        $key = Crypt::encryptString((string) json_encode($params + [
            'business' => $business->id,
            'user' => $request->user()->id,
            'full' => $full,
            'format' => $extra['format'],
            'report' => $extra['report'] ?? 'transactions',
            'expires' => now()->addMinutes(15)->timestamp,
        ]));

        $name = $this->filename($business, $params, $extra['report'] ?? 'transactions', $extra['format']);

        return ApiResponse::success(['url' => route('reports.download', ['key' => $key]), 'filename' => $name], 'Your file is ready.');
    }

    /** GET /reports/download?key=… — no sign-in; the sealed link itself is the key (15 min). */
    public function download(Request $request): Response
    {
        try {
            $job = json_decode(Crypt::decryptString((string) $request->query('key', '')), true);
        } catch (DecryptException) {
            $job = null;
        }
        if (! is_array($job) || ($job['expires'] ?? 0) < now()->timestamp) {
            return response('This download link has expired. Make the report again.', 410, ['Content-Type' => 'text/plain']);
        }
        $business = Business::find($job['business']);
        if ($business === null) {
            abort(404);
        }

        $data = $this->reports->build($business, $job['from'], $job['to'], $job);
        if (! $job['full']) {
            $data = ReportHistoryService::cashOnly($data);
        }
        $data['filters'] = $job;
        $name = $this->filename($business, $job, $job['report'], $job['format']);

        if ($job['format'] === 'xlsx') {
            return response($this->reports->xlsx($business, $data, $job['full']), 200, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Disposition' => 'attachment; filename="'.$name.'"',
                'Cache-Control' => 'no-store',
            ]);
        }

        return response($this->reports->pdf($business, $data, $job['report'], $job['full']), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * POST /business/reports/hide {ids: ["order:{uuid}", "cash:{uuid}", "khata:{uuid}"], hide?: bool}
     * Hide entries from Reports & history (list, totals, PDF / Excel), or show them again.
     */
    public function hide(Request $request): JsonResponse
    {
        $business = $this->business($request);
        if (! $request->user()->canAtShop('reports')) {
            return ApiResponse::error('Only someone who may see the reports can hide entries.', status: 403);
        }
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['string', 'max:80'],
            'hide' => ['nullable', 'boolean'],
        ]);
        $hide = $data['hide'] ?? true;
        $n = $this->reports->setHidden($business, $data['ids'], $hide, $request->user());

        return ApiResponse::success(
            ['changed' => $n, 'hiddenTotal' => $this->reports->hiddenCount($business)],
            $hide ? ($n === 1 ? '1 entry hidden.' : "{$n} entries hidden.") : ($n === 1 ? '1 entry is back.' : "{$n} entries are back."),
        );
    }

    /** @return array{0: array{from: string, to: string, kind: string, method: ?string, staff: ?string, staffName: ?string, hidden: bool}, 1: bool} */
    private function params(Request $request, Business $business): array
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'kind' => ['nullable', Rule::in(ReportHistoryService::KINDS)],
            'method' => ['nullable', Rule::in(ReportHistoryService::METHODS)],
            'staff' => ['nullable', 'string', 'max:64'],
            'hidden' => ['nullable', 'boolean'],
        ]);
        $today = $business->businessDateOf();
        $from = $data['from'] ?? $today;
        $to = $data['to'] ?? $from;
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1 > ReportHistoryService::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => ['Pick at most one year at a time.']]);
        }

        $full = $request->user()->canAtShop('reports');
        $kind = $data['kind'] ?? ($full ? 'all' : 'cash');
        if (! $full && ! in_array($kind, ReportHistoryService::CASH_KINDS, true)) {
            $kind = 'cash';
        }
        $staffName = ! empty($data['staff']) ? User::where('uuid', $data['staff'])->value('name') : null;

        return [[
            'from' => $from,
            'to' => $to,
            'kind' => $kind,
            'method' => $full ? ($data['method'] ?? null) : null,
            'staff' => $data['staff'] ?? null,
            'staffName' => $staffName,
            // The Hidden transactions list (people who may see the reports only).
            'hidden' => $full && filter_var($data['hidden'] ?? false, FILTER_VALIDATE_BOOL),
        ], $full];
    }

    /** @param array<string, mixed> $p */
    private function filename(Business $business, array $p, string $report, string $format): string
    {
        $slug = Str::slug($business->name) ?: 'shop';
        $period = $p['from'] === $p['to'] ? $p['from'] : $p['from'].'_to_'.$p['to'];
        $what = $report === 'daily' ? 'daily-report' : (($p['kind'] ?? 'all') === 'all' ? 'transactions' : str_replace('_', '-', $p['kind']));

        return "{$slug}-{$what}-{$period}.{$format}";
    }
}
