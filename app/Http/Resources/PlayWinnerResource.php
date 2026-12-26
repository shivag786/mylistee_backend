<?php

namespace App\Http\Resources;

use App\Models\Reward;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * A prize a customer won, for the admin: as the shop sees it, without the code
 * that claims it, and marked when it was won with the demo number.
 *
 * @mixin Reward
 */
class PlayWinnerResource extends CustomerOfferResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return Arr::except(parent::toArray($request), ['code', 'canGiveLate']) + ['demo' => (bool) $this->customer?->is_demo];
    }
}
