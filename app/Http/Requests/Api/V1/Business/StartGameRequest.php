<?php

namespace App\Http\Requests\Api\V1\Business;

use App\Models\GamePrize;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Prizes, time and winners' choice for one game. Prices are checked against the menu in GameSetupService. */
class StartGameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'hours' => ['required', 'integer', Rule::in((array) config('games.hours'))],
            'show' => ['required', 'integer', Rule::in((array) config('games.show'))],
            'message' => ['sometimes', 'boolean'],
            'prizes' => ['required', 'array', 'list', 'min:1', 'max:'.(int) config('games.max_prizes')],
            'prizes.*.kind' => ['required', Rule::in([GamePrize::PRODUCT, GamePrize::COMBO])],
            'prizes.*.price' => ['required', 'numeric', 'min:1', 'max:1000000'],
            'prizes.*.items' => ['required', 'array', 'list', 'min:1', 'max:'.(int) config('games.combo_items.max')],
            'prizes.*.items.*.productId' => ['required', 'uuid'],
            'prizes.*.items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:9'],
            // The small prize that stays after losing; only games with a place for it have one.
            'safePrize' => ['nullable', 'array', Rule::prohibitedIf(config("games.levels.{$this->route('game')}.safe_prize_at") === null)],
            'safePrize.kind' => ['required_with:safePrize', Rule::in([GamePrize::PRODUCT, GamePrize::COMBO])],
            'safePrize.price' => ['required_with:safePrize', 'numeric', 'min:1', 'max:1000000'],
            'safePrize.items' => ['required_with:safePrize', 'array', 'list', 'min:1', 'max:'.(int) config('games.combo_items.max')],
            'safePrize.items.*.productId' => ['required', 'uuid'],
            'safePrize.items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:9'],
        ];
    }
}
