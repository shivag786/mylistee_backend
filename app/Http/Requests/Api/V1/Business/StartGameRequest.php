<?php

namespace App\Http\Requests\Api\V1\Business;

use App\Models\GamePrize;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Prizes (each with its layer, hours and daily count), time and winners' choice for one game. Prices are checked against the menu in GameSetupService. */
class StartGameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $layers = array_keys((array) config("games.levels.{$this->route('game')}.safe", []));

        return [
            // Every day until it is stopped, one of the ready lengths, or the shop's own start and end.
            'always' => ['sometimes', 'boolean'],
            'hours' => [Rule::requiredIf(! $this->boolean('always') && ! $this->filled('endsAt')), 'nullable', 'integer', Rule::in((array) config('games.hours'))],
            'startsAt' => ['nullable', 'date'],
            'endsAt' => ['nullable', 'date', 'after:now', ...($this->filled('startsAt') ? ['after:startsAt'] : [])],
            'show' => ['required', 'integer', Rule::in((array) config('games.show'))],
            'message' => ['sometimes', 'boolean'],
            'prizes' => ['required', 'array', 'list', 'min:1', 'max:'.(int) config('games.max_prizes') * (1 + count($layers))],
            // Won from this many layers on, even after losing; without it, by finishing the game.
            'prizes.*.at' => ['nullable', 'integer', Rule::in($layers)],
            // Only in these hours of the day, and only so many a day.
            'prizes.*.from' => ['nullable', 'required_with:prizes.*.to', 'date_format:H:i'],
            'prizes.*.to' => ['nullable', 'required_with:prizes.*.from', 'date_format:H:i', 'different:prizes.*.from'],
            'prizes.*.perDay' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'prizes.*.kind' => ['required', Rule::in([GamePrize::PRODUCT, GamePrize::COMBO])],
            'prizes.*.price' => ['required', 'numeric', 'min:1', 'max:1000000'],
            'prizes.*.items' => ['required', 'array', 'list', 'min:1', 'max:'.(int) config('games.combo_items.max')],
            'prizes.*.items.*.productId' => ['required', 'uuid'],
            // The size, for a dish that has them; without it, the cheapest one.
            'prizes.*.items.*.variant' => ['nullable', 'string', 'max:16'],
            'prizes.*.items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:9'],
            // How an earlier page sent it: dropped silently, the shop would miss a prize.
            'safePrize' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'safePrize.prohibited' => 'This page is old. Refresh it and try again.',
            'prizes.*.to.different' => 'The prize must start and end at different times.',
        ];
    }
}
