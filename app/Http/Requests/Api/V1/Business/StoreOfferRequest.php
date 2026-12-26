<?php

namespace App\Http\Requests\Api\V1\Business;

use App\Enums\OfferType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates offer creation (document/phase/07 §Offer Management, phase/11
 * §Offer Endpoints). Plan limits (active count / validity length) are enforced
 * in OfferService, not here.
 */
class StoreOfferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** The panel sends forms with a picture, where a yes is the word "true". */
    protected function prepareForValidation(): void
    {
        if ($this->has('always')) {
            $this->merge(['always' => $this->boolean('always')]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['required', Rule::enum(OfferType::class)],
            'rewardValue' => ['nullable', 'string', 'max:255'],
            // Every day until the shop stops it: no dates needed.
            'always' => ['sometimes', 'boolean'],
            'startsAt' => [Rule::requiredIf(! $this->boolean('always') && ! $this->filled('liveFrom')), 'nullable', 'date'],
            'endsAt' => [Rule::requiredIf(! $this->boolean('always') && ! $this->filled('liveUntil')), 'nullable', 'date', ...($this->filled('startsAt') ? ['after_or_equal:startsAt'] : [])],
            // Exact start and end; the days above follow them.
            'liveFrom' => ['nullable', 'date'],
            'liveUntil' => ['nullable', 'date', 'after:now', ...($this->filled('liveFrom') ? ['after:liveFrom'] : [])],
            // Only in these hours of the day, and only so many a day.
            'dailyFrom' => ['nullable', 'required_with:dailyTo', 'date_format:H:i'],
            'dailyTo' => ['nullable', 'required_with:dailyFrom', 'date_format:H:i', 'different:dailyFrom'],
            'perDay' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'totalQuantity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'weight' => ['nullable', 'integer', 'min:1', 'max:100'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'visibility' => ['nullable', Rule::in(['public', 'hidden'])],
            'image' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:6144'],
        ];
    }

    /**
     * Validated fields mapped to model columns (camelCase → snake_case).
     *
     * @return array<string, mixed>
     */
    public function offerData(): array
    {
        return array_filter([
            'title' => $this->validated('title'),
            'description' => $this->validated('description'),
            'type' => $this->validated('type'),
            'reward_value' => $this->validated('rewardValue'),
            'always' => $this->boolean('always') ?: null,
            'starts_at' => $this->validated('startsAt'),
            'ends_at' => $this->validated('endsAt'),
            'live_from' => $this->validated('liveFrom'),
            'live_until' => $this->validated('liveUntil'),
            'daily_from' => $this->validated('dailyFrom'),
            'daily_to' => $this->validated('dailyTo'),
            'daily_limit' => $this->validated('perDay'),
            'total_quantity' => $this->validated('totalQuantity'),
            'weight' => $this->validated('weight') ?? 1,
            'priority' => $this->validated('priority') ?? 0,
            'visibility' => $this->validated('visibility') ?? 'public',
        ], fn ($v) => $v !== null);
    }
}
