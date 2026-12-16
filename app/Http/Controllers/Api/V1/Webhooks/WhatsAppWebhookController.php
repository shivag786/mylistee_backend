<?php

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\ShopCustomer;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\WhatsAppShopWalletService;
use App\Services\WhatsApp\WhatsAppWalletService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Meta's WhatsApp webhook (Meta app → WhatsApp → Configuration).
 *
 *  GET  — Meta checks the URL once, with the verify token shown in admin → WhatsApp.
 *  POST — delivery status (sent / delivered / read / failed) with what Meta
 *         billed, template approvals, and people writing to us (opens the free
 *         24-hour window; STOP / START for offers).
 *
 * Every POST must carry Meta's X-Hub-Signature-256 (HMAC of the raw body with
 * the App secret). With no App secret saved, or a bad signature, it is refused
 * — fail closed.
 */
class WhatsAppWebhookController extends Controller
{
    /** Later states never step back to earlier ones (a late "sent" after "read"). */
    private const RANK = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 4];

    public function __construct(
        private readonly WhatsAppSettings $settings,
        private readonly WhatsAppWalletService $wallet,
        private readonly WhatsAppShopWalletService $shopWallet,
    ) {}

    /** GET /webhooks/whatsapp — Meta's one-time check of the URL. */
    public function verify(Request $request): Response
    {
        // PHP turns hub.mode into hub_mode.
        $mode = (string) $request->query('hub_mode', '');
        $token = (string) $request->query('hub_verify_token', '');

        if ($mode === 'subscribe' && $token !== '' && hash_equals($this->settings->verifyToken(), $token)) {
            return response((string) $request->query('hub_challenge', ''), 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    /** POST /webhooks/whatsapp */
    public function handle(Request $request): Response
    {
        $secret = $this->settings->appSecret();
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        if ($secret === '' || ! hash_equals($expected, (string) $request->header('X-Hub-Signature-256', ''))) {
            Log::warning('Rejected WhatsApp webhook with an invalid signature', ['ip' => $request->ip()]);

            return response('Invalid signature', 401);
        }

        $seen = [];
        foreach ((array) $request->input('entry', []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $field = (string) ($change['field'] ?? '');
                $value = (array) ($change['value'] ?? []);
                $seen[] = $field.':'.count((array) ($value['messages'] ?? [])).'in/'
                    .collect((array) ($value['statuses'] ?? []))
                        ->map(fn ($st) => ($st['status'] ?? '?').(isset($st['errors'][0]['code']) ? '#'.$st['errors'][0]['code'] : ''))
                        ->implode(',');

                if ($field === 'message_template_status_update') {
                    $this->templateStatus($value);

                    continue;
                }

                $names = collect((array) ($value['contacts'] ?? []))
                    ->mapWithKeys(fn ($c) => [(string) ($c['wa_id'] ?? '') => $c['profile']['name'] ?? null]);
                foreach ((array) ($value['messages'] ?? []) as $message) {
                    $this->incoming((array) $message, $names[(string) ($message['from'] ?? '')] ?? null);
                }
                foreach ((array) ($value['statuses'] ?? []) as $status) {
                    $this->status((array) $status);
                }
            }
        }

        // One short line per webhook, so "is Meta reaching us?" is easy to answer.
        Log::info('WhatsApp webhook', ['changes' => $seen]);

        // Always answer quickly, or Meta sends the same event again.
        return response('OK', 200);
    }

    /** Delivery status, and what Meta billed for the message. */
    private function status(array $status): void
    {
        $message = WhatsAppMessage::query()->where('wamid', (string) ($status['id'] ?? '-'))->first();
        $state = (string) ($status['status'] ?? '');
        if ($message === null || ! array_key_exists($state, self::RANK)) {
            return;
        }

        $changes = [];
        if (self::RANK[$state] > (self::RANK[$message->status] ?? 0)) {
            $changes['status'] = $state;
        }

        $pricing = (array) ($status['pricing'] ?? []);
        if ($state === 'failed') {
            // Meta doesn't charge for a message it couldn't deliver.
            $error = (array) ($status['errors'][0] ?? []);
            $changes['cost'] = 0;
            $code = (int) ($error['code'] ?? 0);
            $changes['error'] = mb_substr(($code > 0 ? "({$code}) " : '').self::explain($code, (string) ($error['error_data']['details'] ?? $error['title'] ?? $error['message'] ?? 'WhatsApp could not deliver it.')), 0, 500);
            Log::warning('WhatsApp message failed', ['code' => $code, 'error' => $error['title'] ?? $error['message'] ?? null, 'purpose' => $message->purpose]);
            if ((int) ($error['code'] ?? 0) === 131042) {
                Log::critical('WhatsApp: Meta could not charge for messages (131042). Add money in Meta Business → Billing.');
            }
        } elseif ($pricing !== [] && $message->billable === null) {
            // Meta's own word on the cost replaces the estimate, once.
            $billable = (bool) ($pricing['billable'] ?? false);
            $category = strtolower((string) ($pricing['category'] ?? $message->category));
            $changes['billable'] = $billable;
            $changes['category'] = $category;
            $changes['cost'] = $billable ? $this->wallet->price($category) : 0;
        }

        if ($changes !== []) {
            $message->update($changes);
        }
        // The shop doesn't pay for a message that never reached the customer.
        if ($state === 'failed' && ($message->shop_charge > 0 || (int) $message->shop_credits > 0)) {
            $this->shopWallet->refund($message);
        }
    }

    /** Someone wrote to us: their free 24-hour window starts; STOP / START for offers. */
    private function incoming(array $message, ?string $name): void
    {
        $phone = ShopCustomer::normalizePhone((string) ($message['from'] ?? ''));
        if ($phone === null) {
            return;
        }

        DB::table('whatsapp_contacts')->upsert(
            [['phone' => $phone, 'name' => $name !== null ? mb_substr($name, 0, 120) : null, 'last_inbound_at' => now(), 'created_at' => now(), 'updated_at' => now()]],
            ['phone'],
            $name !== null ? ['name', 'last_inbound_at', 'updated_at'] : ['last_inbound_at', 'updated_at'],
        );

        $this->saveToInbox($message, $phone, $name);

        $text = strtoupper(trim((string) ($message['text']['body']
            ?? $message['button']['text']
            ?? $message['interactive']['button_reply']['title']
            ?? '')));
        if (in_array($text, ['STOP', 'UNSUBSCRIBE', 'STOP OFFERS'], true)) {
            DB::table('whatsapp_opt_outs')->insertOrIgnore(['phone' => $phone, 'created_at' => now()]);
        } elseif (in_array($text, ['START', 'SUBSCRIBE'], true)) {
            DB::table('whatsapp_opt_outs')->where('phone', $phone)->delete();
        }
    }

    /** Keep what they wrote, for Admin → WhatsApp → Inbox. */
    private function saveToInbox(array $message, string $phone, ?string $name): void
    {
        $type = (string) ($message['type'] ?? 'text');
        $media = (array) ($message[$type] ?? []);
        $body = match ($type) {
            'text' => $message['text']['body'] ?? null,
            'button' => $message['button']['text'] ?? null,
            'interactive' => $message['interactive']['button_reply']['title'] ?? $message['interactive']['list_reply']['title'] ?? null,
            'reaction' => $message['reaction']['emoji'] ?? null,
            'location' => trim(implode(' ', array_filter([
                $message['location']['name'] ?? null,
                $message['location']['address'] ?? null,
                isset($message['location']['latitude']) ? "https://maps.google.com/?q={$message['location']['latitude']},{$message['location']['longitude']}" : null,
            ]))),
            'image', 'video', 'document', 'audio', 'sticker' => $media['caption'] ?? $media['filename'] ?? null,
            default => null,
        };
        $known = ['text', 'button', 'interactive', 'reaction', 'location', 'image', 'video', 'document', 'audio', 'sticker'];

        DB::table('whatsapp_inbox')->insertOrIgnore([
            'phone' => $phone,
            'name' => $name !== null ? mb_substr($name, 0, 120) : null,
            'wamid' => isset($message['id']) ? mb_substr((string) $message['id'], 0, 128) : null,
            'type' => in_array($type, $known, true) ? $type : 'other',
            'body' => $body !== null && $body !== '' ? mb_substr((string) $body, 0, 4000) : null,
            'media_id' => isset($media['id']) ? mb_substr((string) $media['id'], 0, 128) : null,
            'media_mime' => isset($media['mime_type']) ? mb_substr((string) $media['mime_type'], 0, 80) : null,
            'created_at' => isset($message['timestamp']) && is_numeric($message['timestamp']) ? Carbon::createFromTimestamp((int) $message['timestamp']) : now(),
            'updated_at' => now(),
        ]);
    }

    /** Plain words for the failures that matter. */
    public static function explain(int $code, string $meta): string
    {
        return match ($code) {
            131042 => 'Meta could not charge for this message. Fix the payment method in Meta Business → WhatsApp → Payment methods.',
            131026 => 'This number cannot get WhatsApp messages (not on WhatsApp, or an old app).',
            131049 => 'Meta held back this marketing message to avoid too many offers to this person. Try later or use a utility template.',
            131047 => 'More than 24 hours since they last wrote. Send a template instead of a normal reply.',
            131050 => 'This person has stopped marketing messages from businesses.',
            130472 => 'Meta held this message back as part of an experiment for this user.',
            131056 => 'Too many messages to this number too fast. Try again in a minute.',
            132001, 132000, 132012 => 'The template name, language or values do not match what Meta approved.',
            368 => 'Meta has temporarily blocked this number for policy reasons.',
            default => $meta,
        };
    }

    private function templateStatus(array $value): void
    {
        $status = strtoupper((string) ($value['event'] ?? ''));
        if ($status === '') {
            return;
        }

        $template = WhatsAppTemplate::query()
            ->where('wa_template_id', (string) ($value['message_template_id'] ?? '-'))
            ->orWhere(fn ($q) => $q->where('name', (string) ($value['message_template_name'] ?? '-'))
                ->where('language', (string) ($value['message_template_language'] ?? 'en')))
            ->first();

        $reason = (string) ($value['reason'] ?? '');
        $template?->update([
            'status' => $status,
            'rejection_reason' => $status === 'REJECTED' && $reason !== '' && strtoupper($reason) !== 'NONE' ? mb_substr($reason, 0, 500) : null,
        ]);
    }
}
