<?php

namespace App\Jobs;

use App\Models\WhatsAppBroadcast;
use App\Services\WhatsApp\WhatsAppBroadcastService;
use App\Services\WhatsApp\WhatsAppSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Delivers Listee's greeting one number at a time (Meta has no bulk send).
 * Dispatched after the response, so it runs without a queue worker.
 */
class SendWhatsAppBroadcast implements ShouldQueue
{
    use Queueable;

    /** @param  list<array{phone: string, name: ?string, plain: bool}>  $recipients */
    public function __construct(
        public readonly int $broadcastId,
        public readonly array $recipients,
    ) {}

    public function handle(WhatsAppSender $sender): void
    {
        $broadcast = WhatsAppBroadcast::with(['template', 'plainTemplate'])->find($this->broadcastId);
        if ($broadcast?->template === null) {
            return;
        }

        @set_time_limit(0);
        ignore_user_abort(true);
        foreach ($this->recipients as $r) {
            $template = $r['plain'] ? $broadcast->plainTemplate : $broadcast->template;
            if ($template === null) {
                continue;
            }
            $sender->send(
                $template,
                $r['phone'],
                WhatsAppBroadcastService::PURPOSE,
                ['customer_name' => $r['name']],
                ref: $broadcast->refPrefix().$r['phone'],
            );
        }

        $broadcast->update(['finished_at' => now()]);
    }
}
