<?php

namespace App\Services\WhatsApp;

use App\Models\Business;
use App\Models\ShopCustomer;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Support\Phone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Sends one approved template to one number through Meta and logs it, with
 * its cost. Never throws: a failed WhatsApp must not break an order or a
 * login — the reason is kept on the message row for the admin's Messages list.
 *
 * Money rules, checked before anything goes out:
 *  - a utility message to someone who wrote to us in the last 24 hours is free;
 *  - a paid message needs the wallet above the admin's minimum and stays
 *    inside the daily limits (WhatsAppWalletService::blockedReason);
 *  - a message the shop pays for (bill, payment request, offer, test) takes
 *    the shop's price from its WhatsApp balance first, and gives it back if
 *    the message doesn't go (WhatsAppShopWalletService).
 */
class WhatsAppSender
{
    public function __construct(
        private readonly MetaCloudClient $client,
        private readonly WhatsAppSettings $settings,
        private readonly WhatsAppTemplateService $templates,
        private readonly WhatsAppWalletService $wallet,
        private readonly WhatsAppShopWalletService $shopWallet,
    ) {}

    /**
     * @param  array<string, string|null>  $context  see WhatsAppTemplateService::SOURCES
     * @param  array<string, string>  $typed  owner-typed values
     * @param  string|null  $ref  the same ref is never sent twice (e.g. order:{uuid}:order_ready)
     * @param  int|null  $orderId  the order it is about, so the order can show how far it got
     */
    public function send(
        WhatsAppTemplate $template,
        string $phone,
        string $purpose,
        array $context = [],
        array $typed = [],
        ?int $businessId = null,
        ?int $campaignId = null,
        ?string $ref = null,
        ?int $orderId = null,
    ): WhatsAppMessage {
        // The same order update (or offer to one number) never goes out twice.
        if ($ref !== null) {
            $earlier = WhatsAppMessage::query()->where('ref', $ref)->where('status', '!=', 'failed')->first();
            if ($earlier !== null) {
                return $earlier;
            }
        }

        $digits = ShopCustomer::normalizePhone($phone);
        // A number from another country ("+971…"): sent as it is, never re-prefixed.
        $international = $digits === null ? Phone::international($phone) : null;
        $category = strtolower((string) $template->category);

        $message = WhatsAppMessage::create([
            'template_id' => $template->id,
            'business_id' => $businessId,
            'campaign_id' => $campaignId,
            'purpose' => $purpose,
            'phone' => (string) ($digits ?? ($international !== null ? '+'.$international : preg_replace('/\D+/', '', $phone))),
            'status' => 'queued',
            'category' => $category,
            'ref' => $ref,
            'order_id' => $orderId,
        ]);

        $cost = match (true) {
            $digits !== null => $this->wallet->estimate($category, $this->windowOpen($digits)),
            $international !== null => $this->wallet->estimate($category, false),
            default => 0.0,
        };

        $error = match (true) {
            ! $this->settings->active() => 'WhatsApp is switched off.',
            ! $template->isApproved() => 'The template is not approved yet.',
            $digits === null && $international === null => 'Not a valid mobile number.',
            $category === 'marketing' && $this->optedOut((string) ($digits ?? '+'.$international)) => 'This number asked not to get offers (STOP).',
            default => $this->wallet->blockedReason($cost, $businessId, $purpose),
        };
        // The shop pays for its own messages: take the price before it goes.
        // Utility messages take one of the shop's credits first, else the ₹ price.
        $shopCharge = 0.0;
        $shopCredits = 0;
        if ($error === null && $this->shopWallet->charges($businessId, $purpose)) {
            $paid = $this->shopWallet->take((int) $businessId, $category, $message->id, self::purposeLabel($purpose).' to '.$message->phone);
            if (! $paid['ok']) {
                $error = $category === 'utility'
                    ? 'WhatsApp balance is low and no credits left. Recharge or buy a credit pack in WhatsApp → Balance to send.'
                    : 'WhatsApp balance is low. Recharge in WhatsApp → Balance to send.';
            }
            $shopCharge = $paid['charge'];
            $shopCredits = $paid['credits'];
        }
        if ($error !== null) {
            $message->update(['status' => 'failed', 'error' => $error]);

            return $message;
        }
        if ($shopCharge > 0 || $shopCredits > 0) {
            $message->update(['shop_charge' => $shopCharge, 'shop_credits' => $shopCredits]);
        }

        try {
            $values = $this->templates->resolve($template, $context, $typed);
            $id = $this->client->sendTemplate(
                to: $international ?? $this->settings->countryDigits().$digits,
                name: $template->name,
                language: $template->language,
                headerFormat: $template->header_format,
                headerValues: $values['header'],
                bodyValues: $values['body'],
                buttonValues: $values['buttons'],
            );
            $message->update(['status' => 'sent', 'wamid' => $id ?: null, 'cost' => $cost, 'body' => self::render((string) $template->body, $values['body'])]);
        } catch (Throwable $e) {
            Log::warning('WhatsApp send failed', ['purpose' => $purpose, 'template' => $template->name, 'error' => $e->getMessage()]);
            if ($e->getCode() === 131042) {
                Log::critical('WhatsApp: Meta could not charge for messages (131042). Add money in Meta Business → Billing.');
            }
            $message->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);
            $this->shopWallet->refund($message);
        }

        return $message;
    }

    /** What a message was for, in the shop's words. */
    public static function purposeLabel(string $purpose): string
    {
        return match ($purpose) {
            'order_payment' => 'Payment request',
            'order_receipt' => 'Paid bill',
            'next_visit' => 'Bill + next-visit offer',
            'shop_order_alert' => 'Order alert to you',
            'order_update_customer' => 'Order update to customer',
            'campaign' => 'Offer',
            'game_won' => 'Game prize, play again',
            'shop_test' => 'Test message',
            'otp' => 'Login code',
            WhatsAppBroadcastService::PURPOSE => 'Greeting from Listee',
            default => str_starts_with($purpose, 'order_') ? 'Order update' : ucfirst(str_replace('_', ' ', $purpose)),
        };
    }

    /** Has this ref already gone out (or is it on its way)? */
    public function alreadySent(string $ref): bool
    {
        return WhatsAppMessage::query()->where('ref', $ref)->where('status', '!=', 'failed')->exists();
    }

    /** The number wrote to us within the last 24 hours (Meta's free window). */
    public function windowOpen(string $phone): bool
    {
        $last = DB::table('whatsapp_contacts')->where('phone', $phone)->value('last_inbound_at');

        // 5 minutes' margin so a message never lands just after the window shut.
        return $last !== null && now()->subHours(24)->addMinutes(5)->lt($last);
    }

    public function optedOut(string $phone): bool
    {
        return DB::table('whatsapp_opt_outs')->where('phone', $phone)->exists();
    }

    /** The template text with its values filled in, as the person saw it. @param list<string> $values */
    public static function render(string $body, array $values): string
    {
        return mb_substr((string) preg_replace_callback('/\{\{(\d+)\}\}/', fn ($m) => (string) ($values[(int) $m[1] - 1] ?? $m[0]), $body), 0, 4000);
    }

    /** The values a shop supplies to its templates. @return array<string, string|null> */
    public static function shopContext(Business $business): array
    {
        $base = rtrim((string) config('app.frontend_url'), '/');

        return [
            'shop_name' => $business->name,
            'shop_slug' => $business->slug,
            'shop_link' => "{$base}/b/{$business->slug}",
            'shop_phone' => $business->whatsapp ?: $business->phone,
            'shop_image' => $business->displayCoverUrl($business->cover_path ? Storage::disk('public')->url($business->cover_path) : null),
        ];
    }
}
