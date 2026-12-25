<?php

namespace App\Services\WhatsApp;

use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\GameRun;
use App\Models\Reward;
use App\Models\ShopCustomer;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * "You won … tap to play again" on WhatsApp, after a game prize goes into a
 * customer's wallet. An advertisement at Meta's marketing price, so only when
 * the shop switched it on for this run, and once per customer in a run however
 * often they win. The button opens the games of the shop that pays for it.
 */
class GameWonMessageService
{
    public const EVENT = 'game_won';

    public function __construct(
        private readonly WhatsAppEventService $events,
        private readonly WhatsAppShopWalletService $wallet,
    ) {}

    /** @return array{ready: bool, price: float|null, blockedReason: string|null} what the shop sees beside the switch */
    public function state(Business $business): array
    {
        $ready = $this->events->templateFor(self::EVENT) !== null;

        return [
            'ready' => $ready,
            'price' => $this->wallet->enabled() ? $this->wallet->price('marketing') : null,
            'blockedReason' => $ready ? $this->wallet->lowReason($business, 'marketing') : null,
        ];
    }

    /** Will this customer get the message for a win in this run? */
    public function covers(GameRun $run, User $customer): bool
    {
        $phone = ShopCustomer::normalizePhone($customer->phone);

        return $run->message_winners && ! $customer->is_demo && $phone !== null && $this->events->templateFor(self::EVENT) !== null
            // Someone who told this shop "no WhatsApp" is left alone (STOP is checked when sending).
            && ! ShopCustomer::query()->where('business_id', $run->business_id)->where('phone', $phone)->where('whatsapp_ok', false)->exists();
    }

    public function afterWin(GameRun $run, Business $business, User $customer, Reward $reward): void
    {
        if (! $this->covers($run, $customer)) {
            return;
        }
        $phone = (string) ShopCustomer::normalizePhone($customer->phone);
        $context = WhatsAppSender::shopContext($business) + [
            'customer_name' => trim((string) $customer->name) ?: null,
            'game_prize' => $reward->title,
            'game_valid_till' => $reward->expires_at?->copy()->timezone((string) config('app.business_timezone'))->format('j M, g:i A') ?? '',
            'shop_play' => $business->slug.'?play=1',
        ];
        $templateId = $this->events->templateFor(self::EVENT)->id;
        $businessId = $business->id;
        $ref = "game:{$run->uuid}:{$phone}";
        DB::afterCommit(fn () => SendWhatsAppMessage::dispatchAfterResponse($templateId, $phone, self::EVENT, $context, $businessId, $ref));
    }
}
