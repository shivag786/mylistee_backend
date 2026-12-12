<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\AuditService;
use App\Services\WhatsApp\MetaCloudClient;
use App\Services\WhatsApp\WhatsAppSender;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\WhatsAppTemplateService;
use App\Services\WhatsApp\WhatsAppWalletService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Admin → WhatsApp: connect Meta's WhatsApp Cloud API, keep the message wallet,
 * set the money rules, make and sync templates, choose which template each
 * automatic message uses, and see every message sent with its cost.
 */
class WhatsAppController extends Controller
{
    public function __construct(
        private readonly WhatsAppSettings $settings,
        private readonly WhatsAppTemplateService $templates,
        private readonly MetaCloudClient $client,
        private readonly WhatsAppSender $sender,
        private readonly WhatsAppWalletService $wallet,
        private readonly AuditService $audit,
    ) {}

    /** GET /admin/whatsapp — settings, templates and the reference lists the screen needs. */
    public function show(): JsonResponse
    {
        return ApiResponse::success($this->state(), 'WhatsApp settings.');
    }

    /** PUT /admin/whatsapp */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'autoMessages' => ['sometimes', 'boolean'],
            'skipAppUsers' => ['sometimes', 'boolean'],
            'token' => ['nullable', 'string', 'max:1000'],
            'clearToken' => ['sometimes', 'boolean'],
            'appSecret' => ['nullable', 'string', 'max:255'],
            'verifyToken' => ['sometimes', 'string', 'min:8', 'max:100', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'phoneNumberId' => ['sometimes', 'nullable', 'regex:/^\d{5,30}$/'],
            'wabaId' => ['sometimes', 'nullable', 'regex:/^\d{5,30}$/'],
            'appId' => ['sometimes', 'nullable', 'regex:/^\d{5,30}$/'],
            'countryCode' => ['sometimes', 'string', 'regex:/^\+\d{1,4}$/'],
            'events' => ['sometimes', 'array'],
            'events.*' => ['nullable', 'string', Rule::exists('whatsapp_templates', 'uuid')],
            'rates' => ['sometimes', 'array'],
            'rates.*' => ['numeric', 'min:0', 'max:100'],
            'gstPercent' => ['sometimes', 'numeric', 'min:0', 'max:50'],
            'minBalance' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'lowBalanceAlert' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'dailyLimit' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'shopDailyLimit' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);

        $connected = (filled($data['token'] ?? null) || $this->settings->masked()['tokenSet'])
            && filled($data['phoneNumberId'] ?? $this->settings->phoneNumberId());
        if (! empty($data['enabled']) && ! $connected) {
            return ApiResponse::error('Add the Meta access token and the Phone number ID before switching WhatsApp on.', status: 422);
        }

        $this->settings->update($data);
        $this->audit->log($request->user(), 'settings.whatsapp', null, 'Updated WhatsApp settings');

        return ApiResponse::success($this->state(), 'WhatsApp settings saved.');
    }

    /** POST /admin/whatsapp/test-connection — does Meta accept the token, and how is the number doing? */
    public function testConnection(): JsonResponse
    {
        try {
            $phone = $this->client->phoneInfo();
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), status: 422);
        }

        $info = [
            'number' => $phone['display_phone_number'] ?? null,
            'name' => $phone['verified_name'] ?? null,
            'nameStatus' => $phone['name_status'] ?? null,
            'quality' => $phone['quality_rating'] ?? null,
            'limitTier' => $phone['messaging_limit_tier'] ?? null,
        ];

        return ApiResponse::success($info, 'Connected to WhatsApp'.($info['number'] ? " — {$info['number']}" : '').'.');
    }

    /** POST /admin/whatsapp/subscribe — let the webhook receive this account's events. */
    public function subscribe(Request $request): JsonResponse
    {
        try {
            $this->client->subscribeApp();
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), status: 422);
        }
        $this->audit->log($request->user(), 'whatsapp.subscribe', null, 'Subscribed the Meta app to the WhatsApp account');

        return ApiResponse::success(null, 'Webhook events switched on for this WhatsApp account.');
    }

    /**
     * POST /admin/whatsapp/wallet — record money added at Meta, or set the
     * balance to what Meta's Billing shows.
     */
    public function wallet(Request $request): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['add', 'set'])],
            'amount' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $amount = round((float) $data['amount'], 2);

        if ($data['action'] === 'add') {
            if ($amount <= 0) {
                return ApiResponse::error('Enter the amount you added at Meta.', status: 422);
            }
            $this->wallet->add($amount, 'topup', $data['note'] ?? null, $request->user());
            $this->audit->log($request->user(), 'whatsapp.wallet.topup', null, 'Added ₹'.number_format($amount, 2).' to the WhatsApp wallet');
            $message = '₹'.number_format($amount, 2).' added to the WhatsApp wallet.';
        } else {
            $this->wallet->setBalance($amount, $request->user());
            $this->audit->log($request->user(), 'whatsapp.wallet.set', null, 'Set the WhatsApp wallet to ₹'.number_format($amount, 2));
            $message = 'WhatsApp wallet set to ₹'.number_format($amount, 2).'.';
        }

        return ApiResponse::success($this->state(), $message);
    }

    /** POST /admin/whatsapp/sync — pull templates and their approval status from Meta. */
    public function sync(Request $request): JsonResponse
    {
        try {
            $result = $this->templates->sync();
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), status: 422);
        }
        $this->audit->log($request->user(), 'whatsapp.sync', null, "Synced WhatsApp templates (+{$result['added']})");

        return ApiResponse::success($this->state() + ['sync' => $result], "Synced: {$result['added']} new, {$result['updated']} updated.");
    }

    /** POST /admin/whatsapp/templates — submit a new template for approval. */
    public function storeTemplate(Request $request): JsonResponse
    {
        // A login-code template's words and button come from Meta: only its name matters.
        if ($request->input('category') === 'AUTHENTICATION') {
            $request->replace($request->only(['name', 'displayName', 'language', 'category']));
        }

        // Sent as multipart when there is a header image: nested fields come as JSON.
        foreach (['bodyVars', 'buttons', 'headerVar'] as $key) {
            if (is_string($request->input($key))) {
                $request->merge([$key => json_decode((string) $request->input($key), true)]);
            }
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'displayName' => ['nullable', 'string', 'max:120'],
            'language' => ['sometimes', Rule::in(array_keys(MetaCloudClient::LANGUAGES))],
            'category' => ['required', Rule::in(['MARKETING', 'UTILITY', 'AUTHENTICATION'])],
            'headerFormat' => ['nullable', Rule::in(['TEXT', 'IMAGE'])],
            'header' => ['nullable', 'required_if:headerFormat,TEXT', 'string', 'max:60'],
            'headerVar' => ['nullable', 'array'],
            'image' => ['nullable', 'required_if:headerFormat,IMAGE', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
            'body' => ['required_unless:category,AUTHENTICATION', 'nullable', 'string', 'max:1024'],
            'bodyVars' => ['nullable', 'array', 'max:20'],
            'bodyVars.*.source' => ['required', Rule::in(array_keys(WhatsAppTemplateService::SOURCES))],
            'bodyVars.*.label' => ['nullable', 'string', 'max:40'],
            'bodyVars.*.value' => ['nullable', 'string', 'max:500'],
            'bodyVars.*.sample' => ['nullable', 'string', 'max:120'],
            'footer' => ['nullable', 'string', 'max:60'],
            'buttons' => ['nullable', 'array', 'max:3'],
            'buttons.*.type' => ['required', Rule::in(['URL', 'PHONE_NUMBER', 'QUICK_REPLY'])],
            'buttons.*.text' => ['required', 'string', 'max:25'],
            // A full https link; may end in {{1}} for the part that changes (the shop's page).
            'buttons.*.url' => ['nullable', 'required_if:buttons.*.type,URL', 'string', 'max:2000', 'regex:#^https://[^\s{}]+(\{\{1\}\})?$#'],
            'buttons.*.phone_number' => ['nullable', 'required_if:buttons.*.type,PHONE_NUMBER', 'regex:/^\+\d{8,15}$/'],
            'buttons.*.var' => ['nullable', 'array'],
            'forShops' => ['sometimes', 'boolean'],
        ]);

        try {
            $template = $this->templates->create($data, $request->file('image'));
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), status: 422);
        }
        $this->audit->log($request->user(), 'whatsapp.template.create', null, "Submitted WhatsApp template {$template->name}");

        return ApiResponse::success($this->templates->present($template), 'Sent to WhatsApp for approval. It usually takes a few minutes to a day.', 201);
    }

    /** PATCH /admin/whatsapp/templates/{uuid} — who may use it and how blanks are filled. */
    public function updateTemplate(Request $request, string $uuid): JsonResponse
    {
        $template = WhatsAppTemplate::query()->where('uuid', $uuid)->firstOrFail();
        $data = $request->validate([
            'displayName' => ['sometimes', 'nullable', 'string', 'max:120'],
            'forShops' => ['sometimes', 'boolean'],
            'variables' => ['sometimes', 'array'],
            'variables.header' => ['nullable', 'array'],
            'variables.body' => ['present_with:variables', 'array'],
            'variables.body.*.source' => ['required', Rule::in(array_keys(WhatsAppTemplateService::SOURCES))],
            'variables.buttons' => ['nullable', 'array'],
        ]);

        $template = $this->templates->updateUsage($template, $data);
        $this->audit->log($request->user(), 'whatsapp.template.update', null, "Updated WhatsApp template {$template->name}");

        return ApiResponse::success($this->templates->present($template), 'Template saved.');
    }

    /** DELETE /admin/whatsapp/templates/{uuid} — remove from Listee (it stays on the WhatsApp account). */
    public function destroyTemplate(Request $request, string $uuid): JsonResponse
    {
        $template = WhatsAppTemplate::query()->where('uuid', $uuid)->firstOrFail();
        $events = array_filter($this->settings->all()['events'], fn ($id) => $id !== $template->uuid);
        $this->settings->update(['events' => $events]);
        $template->delete();
        $this->audit->log($request->user(), 'whatsapp.template.delete', null, "Removed WhatsApp template {$template->name}");

        return ApiResponse::success($this->state(), 'Template removed from Listee.');
    }

    /** POST /admin/whatsapp/templates/{uuid}/test — send it to a number with sample values. */
    public function testTemplate(Request $request, string $uuid): JsonResponse
    {
        $template = WhatsAppTemplate::query()->where('uuid', $uuid)->firstOrFail();
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:20'],
            'values' => ['nullable', 'array'],
        ]);

        $context = collect(WhatsAppTemplateService::SOURCES)->map(fn ($s) => $s['sample'])->all();
        $typed = array_map('strval', array_filter((array) ($data['values'] ?? []), 'is_scalar'));
        foreach ($this->templates->ownerFields($template) as $field) {
            $typed[$field['key']] ??= $field['sample'] ?: $field['label'];
        }

        $message = $this->sender->send($template, $data['phone'], 'test', $context, $typed);
        if ($message->status === 'failed') {
            return ApiResponse::error($message->error ?: 'Could not send.', status: 422);
        }

        return ApiResponse::success(['id' => $message->uuid], 'Test message sent. Check WhatsApp on that phone.');
    }

    /** GET /admin/whatsapp/messages?status=&purpose=&search=&page= */
    public function messages(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['queued', 'sent', 'delivered', 'read', 'failed'])],
            'purpose' => ['nullable', 'string', 'max:40'],
            'search' => ['nullable', 'string', 'max:20'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $page = WhatsAppMessage::query()
            ->with(['template:id,name,display_name', 'business:id,name'])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['purpose'] ?? null, fn ($q, $p) => $q->where('purpose', $p))
            ->when($data['search'] ?? null, fn ($q, $s) => $q->where('phone', 'like', '%'.preg_replace('/\D/', '', $s).'%'))
            ->latest('id')
            ->paginate(30, page: (int) ($data['page'] ?? 1));

        return ApiResponse::success([
            'messages' => collect($page->items())->map(fn (WhatsAppMessage $m) => [
                'id' => $m->uuid,
                'phone' => $m->phone,
                'purpose' => $m->purpose,
                'status' => $m->status,
                'error' => $m->error,
                'template' => $m->template?->display_name ?: $m->template?->name,
                'business' => $m->business?->name,
                'category' => $m->category,
                'cost' => round((float) $m->cost, 2),
                // What the shop paid for it from its WhatsApp balance.
                'shopCharge' => round((float) $m->shop_charge, 2),
                'billable' => $m->billable,
                'createdAt' => $m->created_at?->toIso8601String(),
                'updatedAt' => $m->updated_at?->toIso8601String(),
            ])->all(),
            'page' => $page->currentPage(),
            'lastPage' => $page->lastPage(),
            'total' => $page->total(),
        ], 'WhatsApp messages.');
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $monthStart = now(config('app.business_timezone'))->startOfMonth()->utc();
        $counts = WhatsAppMessage::query()
            ->where('created_at', '>=', $monthStart)
            ->selectRaw('status, count(*) as n')
            ->groupBy('status')
            ->pluck('n', 'status');

        return [
            'settings' => $this->settings->masked(),
            'webhookUrl' => url('/api/v1/webhooks/whatsapp'),
            'wallet' => $this->wallet->summary(),
            'templates' => WhatsAppTemplate::query()->orderByRaw("status = 'APPROVED' desc")->latest('id')->get()
                ->map(fn (WhatsAppTemplate $t) => $this->templates->present($t))->all(),
            'events' => collect(WhatsAppSettings::EVENTS)->map(fn ($e, $key) => ['key' => $key] + $e)->values()->all(),
            'sources' => collect(WhatsAppTemplateService::SOURCES)->map(fn ($s, $key) => ['key' => $key] + $s)->values()->all(),
            'presets' => WhatsAppTemplateService::PRESETS,
            'languages' => MetaCloudClient::LANGUAGES,
            'inboxUnread' => WhatsAppInboxController::unreadTotal(),
            'month' => [
                'sent' => (int) $counts->only(['sent', 'delivered', 'read'])->sum(),
                'delivered' => (int) $counts->only(['delivered', 'read'])->sum(),
                'read' => (int) ($counts['read'] ?? 0),
                'failed' => (int) ($counts['failed'] ?? 0),
            ],
        ];
    }
}
