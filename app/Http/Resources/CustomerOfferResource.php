<?php

namespace App\Http\Resources;

use App\Enums\RewardStatus;
use App\Models\Reward;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One customer's offer in the shop's list. The number comes masked, its last
 * three digits to tell two customers apart, and whole for when the shop asks to see it.
 *
 * @mixin Reward
 */
class CustomerOfferResource extends JsonResource
{
    private const DIGITS_SHOWN = 3;

    private const MOBILE_LENGTH = 10;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            // Matched with the one on the customer's phone.
            'code' => $this->code,
            'title' => $this->title,
            // Before and now, in rupees; null when it is not on something priced.
            'normalPrice' => $this->normal_price,
            'payPrice' => $this->pay_price,
            'from' => $this->wonIn(),
            'customerName' => $this->customer?->name,
            'customerPhone' => self::masked($this->customer?->phone),
            'customerPhoneFull' => self::whole($this->customer?->phone),
            'status' => $this->status === RewardStatus::Active && $this->isExpired() ? RewardStatus::Expired->value : $this->status->value,
            // It ended, but the shop may still give it.
            'canGiveLate' => $this->canGiveLate(),
            'wonAt' => $this->won_at?->toIso8601String(),
            'expiresAt' => $this->expires_at?->toIso8601String(),
            'takenAt' => $this->redeemed_at?->toIso8601String(),
        ];
    }

    /** What the customer got it from. */
    private function wonIn(): ?string
    {
        $game = $this->gamePrize?->run?->game;

        return match (true) {
            $game !== null => config("games.levels.{$game}.name"),
            $this->offer_id !== null => 'Spin & win',
            $this->type === 'loyalty' => 'Loyalty coins',
            $this->type === 'coupon' => 'Combo coupon',
            default => null,
        };
    }

    /** "9876543210"; with its country code when it is not an Indian one. */
    private static function whole(?string $phone): ?string
    {
        return $phone ? preg_replace('/^\+91(?=\d{10}$)/', '', $phone) : null;
    }

    /** "XXXXXXX210" */
    public static function masked(?string $phone): ?string
    {
        $digits = substr((string) preg_replace('/\D/', '', (string) $phone), -self::MOBILE_LENGTH);

        return $digits === '' ? null : str_repeat('X', max(0, strlen($digits) - self::DIGITS_SHOWN)).substr($digits, -self::DIGITS_SHOWN);
    }
}
