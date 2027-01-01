<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuditService;
use App\Services\WhatsApp\WhatsAppBroadcastService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Admin → WhatsApp → Greetings: one message from Listee to all customers or all shops. */
class WhatsAppBroadcastController extends Controller
{
    public function __construct(
        private readonly WhatsAppBroadcastService $broadcasts,
        private readonly AuditService $audit,
    ) {}

    /** GET /admin/whatsapp/broadcasts — how many people, what it costs, and past sends. */
    public function index(): JsonResponse
    {
        return ApiResponse::success($this->broadcasts->summary(), 'WhatsApp greetings.');
    }

    /** GET /admin/whatsapp/broadcasts/preview — who one send would reach now, and its cost. */
    public function preview(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        return ApiResponse::success($this->broadcasts->preview($data['audience'], $data['template'], $data['plainTemplate'] ?? null), 'Greeting counted.');
    }

    /** POST /admin/whatsapp/broadcasts */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        $broadcast = $this->broadcasts->send($request->user(), $data['audience'], $data['template'], $data['plainTemplate'] ?? null);
        $this->audit->log(
            $request->user(),
            'whatsapp.broadcast',
            null,
            "WhatsApp greeting to {$broadcast->recipients} people (about ₹".number_format($broadcast->estimated_cost, 2).')',
            ['audience' => $broadcast->audience, 'recipients' => $broadcast->recipients],
        );

        return ApiResponse::success(
            ['id' => $broadcast->uuid, 'recipients' => $broadcast->recipients, 'estimatedCost' => $broadcast->estimated_cost],
            "Sending to {$broadcast->recipients} people.",
        );
    }

    /** POST /admin/whatsapp/broadcasts/one — the same greeting to one number first. */
    public function one(Request $request): JsonResponse
    {
        $data = $this->validated($request) + $request->validate(['phone' => ['required', 'string', 'max:20']]);

        $sent = $this->broadcasts->sendOne($data['audience'], $data['template'], $data['plainTemplate'] ?? null, $data['phone']);
        $this->audit->log($request->user(), 'whatsapp.broadcast_one', null, 'WhatsApp greeting to one number'.($sent['name'] !== null ? " ({$sent['name']})" : ''), ['audience' => $data['audience']]);

        return ApiResponse::success($sent, 'Sent. Check WhatsApp on that phone.');
    }

    /** @return array{audience: string, template: string, plainTemplate?: ?string} */
    private function validated(Request $request): array
    {
        return $request->validate([
            'audience' => ['required', Rule::in(array_keys(WhatsAppBroadcastService::AUDIENCES))],
            'template' => ['required', 'string', Rule::exists('whatsapp_templates', 'uuid')],
            // Without a name in it, for people whose name we don't have.
            'plainTemplate' => ['nullable', 'string', Rule::exists('whatsapp_templates', 'uuid')],
        ]);
    }
}
