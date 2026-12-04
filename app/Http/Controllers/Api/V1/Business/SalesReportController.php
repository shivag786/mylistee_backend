<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Services\SalesReportService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Sales for today, yesterday, 7 / 30 days or this month (vendor app Money tab and Sales report). */
class SalesReportController extends Controller
{
    use ResolvesBusiness;

    public function __construct(private readonly SalesReportService $reports) {}

    /** GET /business/sales-report?period=today|yesterday|7d|30d|month */
    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['period' => ['nullable', Rule::in(SalesReportService::PERIODS)]]);

        return ApiResponse::success(
            $this->reports->report($this->business($request), $data['period'] ?? 'today'),
            'Sales report.',
        );
    }
}
