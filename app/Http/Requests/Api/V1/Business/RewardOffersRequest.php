<?php

namespace App\Http\Requests\Api\V1\Business;

use App\Services\GameSetupService;
use App\Services\ReportHistoryService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Which customer offers the shop wants to see: today's, unless it says otherwise. */
class RewardOffersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // The route is behind the owner / staff checks already.
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'tab' => ['nullable', Rule::in(['waiting', 'taken'])],
            'period' => ['nullable', Rule::in(['today', 'yesterday', 'week', 'custom', 'open'])],
            'from' => ['required_if:period,custom', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'date_format:Y-m-d', 'after_or_equal:from'],
            'game' => ['nullable', Rule::in(GameSetupService::keys())],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'from.required_if' => 'Pick the first day.',
            'to.required_if' => 'Pick the last day.',
            'to.after_or_equal' => 'The last day must be after the first day.',
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->input('period') !== 'custom' || $validator->errors()->isNotEmpty()) {
                return;
            }
            if (Carbon::parse($this->input('from'))->diffInDays(Carbon::parse($this->input('to'))) + 1 > ReportHistoryService::MAX_DAYS) {
                $validator->errors()->add('from', 'Pick at most one year at a time.');
            }
        }];
    }

    /** @return array{period: string, tab: string, game?: string, page?: int, from?: string, to?: string} */
    public function filters(): array
    {
        return array_filter($this->validated(), fn ($v) => $v !== null) + ['tab' => 'waiting', 'period' => 'today'];
    }
}
