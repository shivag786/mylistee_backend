<?php

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\ShopCustomer;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\WhatsAppWalletService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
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

        foreach ((array) $request->input('entry', []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $field = (string) ($change['field'] ?? '');
                $value = (array) ($change['value'] ?? []);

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
            $changes['error'] = mb_substr((string) ($error['error_data']['details'] ?? $error['title'] ?? $error['message'] ?? 'WhatsApp could not deliver it.'), 0, 500);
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
