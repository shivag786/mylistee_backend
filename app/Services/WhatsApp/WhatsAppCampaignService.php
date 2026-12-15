<?php

namespace App\Services\WhatsApp;

use App\Jobs\SendWhatsAppCampaign;
use App\Models\Business;
use App\Models\ShopCustomer;
use App\Models\User;
use App\Models\WhatsAppCampaign;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppOfferDraft;
use App\Models\WhatsAppTemplate;
use App\Services\PlanAccessService;
use App\Services\ShopPushService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A shop's WhatsApp offers: the owner picks one of the admin's ready-made,
 * Meta-approved templates, types their offer into its blanks, and sends it to
 * people connected to the shop — followers, past customers, or the shop's own
 * customer book.
 *
 * Every message costs money and a WhatsApp number that spams gets blocked, so
 * the guard rails are tighter than for push: the plan's monthly message count,
 * one send a day, quiet hours, a few offers per number per month, nobody
 * who replied STOP — and never more than Listee's WhatsApp wallet can pay for.
 */
class WhatsAppCampaignService
{
    public const AUDIENCES = ShopPushService::AUDIENCES + ['book' => 'Customer book (agreed to offers)'];

    /** Customers the owner ticks one by one. */
    public const PICKED = 'picked';

    /** Most numbers one "chosen customers" send can name. */
    public const MAX_PICKED = 2000;

    /** Offers one number can get from one shop in a month. */
    public const PER_PHONE_PER_MONTH = 4;

    private const QUIET_FROM = 21;

    private const QUIET_UNTIL = 9;

    public function __construct(
        private readonly WhatsAppSettings $settings,
        private readonly WhatsAppTemplateService $templates,
        private readonly WhatsAppSender $sender,
        private readonly ShopPushService $push,
        private readonly PlanAccessService $access,
        private readonly WhatsAppWalletService $wallet,
        private readonly WhatsAppShopWalletService $shopWallet,
    ) {}

    /** @return array<string, mixed> everything the owner's WhatsApp screen needs */
    public function summary(Business $business): array
    {
        // Open to every shop, whatever its plan: the shop's own WhatsApp
        // balance pays for each offer.
        $limit = null;
        $used = $this->usedThisMonth($business);

        $audiences = [];
        foreach (self::AUDIENCES as $key => $label) {
            $audiences[] = ['key' => $key, 'label' => $label, 'count' => $this->recipients($business, $key)->count()];
        }

        return [
            'blockedReason' => $this->blockedReason($business, $limit, $used),
            'quota' => ['limit' => $limit, 'used' => $used, 'remaining' => $limit === null ? null : max(0, $limit - $used)],
            'perPhoneLimit' => self::PER_PHONE_PER_MONTH,
            // The shop pays per offer from its WhatsApp balance.
            'shopPays' => true,
            'balance' => $this->shopWallet->balance($business),
            'price' => $this->shopWallet->price('marketing'),
            'affordable' => $this->shopWallet->messagesLeft($business, 'marketing'),
            'shop' => WhatsAppSender::shopContext($business),
            'templates' => $this->shopTemplates()->map(fn (WhatsAppTemplate $t) => [
                'id' => $t->uuid,
                'name' => $t->display_name ?: $t->name,
                'headerFormat' => $t->header_format,
                'header' => $t->header,
                'headerMediaUrl' => $t->header_media_url,
                'body' => $t->body,
                'footer' => $t->footer,
                'buttons' => $t->buttons ?? [],
                'variables' => [
                    'header' => $t->variables['header'] ?? null,
                    'body' => array_values((array) ($t->variables['body'] ?? [])),
                    'buttons' => (object) ($t->variables['buttons'] ?? []),
                ],
                'fields' => $this->templates->ownerFields($t),
            ])->values()->all(),
            'audiences' => $audiences,
            // Every kind of offer a shop can send, approved or not yet, and
            // the offers the shop filled in and kept.
            'kinds' => $this->kinds(),
            'drafts' => $this->drafts($business),
            'recent' => WhatsAppCampaign::query()->with('template:id,name,display_name')
                ->where('business_id', $business->id)->latest('id')->limit(10)->get()
                ->map(fn (WhatsAppCampaign $c) => [
                    'id' => $c->uuid,
                    'template' => $c->template?->display_name ?: $c->template?->name,
                    'audience' => $this->audienceLabel($c->audience),
                    'recipients' => $c->recipients,
                    'sent' => $c->sent,
                    'failed' => $c->failed,
                    'finished' => $c->finished_at !== null,
                    'createdAt' => $c->created_at?->toIso8601String(),
                ])->all(),
        ];
    }

    /**
     * Send an offer. Delivery runs after the response.
     *
     * @param  array{template: string, audience: string, values?: array<string, string>, limit?: ?int, phones?: list<string>}  $data
     */
    public function send(Business $business, User $actor, array $data): WhatsAppCampaign
    {
        $limit = null;
        $used = $this->usedThisMonth($business);
        if (($reason = $this->blockedReason($business, $limit, $used)) !== null) {
            throw ValidationException::withMessages(['whatsapp' => [$reason]]);
        }

        $template = $this->shopTemplates()->firstWhere('uuid', $data['template']);
        if ($template === null) {
            throw ValidationException::withMessages(['template' => ['Pick one of the ready-made templates.']]);
        }

        $values = [];
        foreach ($this->templates->ownerFields($template) as $field) {
            $value = trim((string) ($data['values'][$field['key']] ?? ''));
            if ($value === '') {
                throw ValidationException::withMessages(["values.{$field['key']}" => ["Fill in “{$field['label']}”."]]);
            }
            // WhatsApp rejects new lines and long runs of spaces inside a blank.
            $values[$field['key']] = mb_substr(preg_replace('/\s+/', ' ', $value), 0, 200);
        }

        // Never more than the shop's balance pays for.
        $cap = min($this->wallet->messagesLeft('marketing'), $this->shopWallet->messagesLeft($business, 'marketing'));
        $take = min($cap, max(1, (int) ($data['limit'] ?? PHP_INT_MAX)));
        $capped = $this->capped($business)->flip();
        $pool = $this->audiencePool($business, $data);
        $recipients = $pool
            ->reject(fn ($r) => $capped->has($r['phone']))
            ->reject(fn ($r) => $this->sender->optedOut($r['phone']))
            ->take($take)
            ->values();

        if ($recipients->isEmpty()) {
            throw ValidationException::withMessages(['whatsapp' => [
                $pool->isEmpty()
                    ? ($data['audience'] === self::PICKED
                        ? 'Pick at least one customer with a mobile number.'
                        : ($data['audience'] === 'book'
                        ? 'Nobody in your customer book has agreed to get offers on WhatsApp yet. Tick "Agreed to offers" on a customer first.'
                        : 'Nobody in this group has a mobile number yet.'))
                    : 'These customers already got all the offers they can this month.',
            ]]);
        }

        $campaign = WhatsAppCampaign::create([
            'business_id' => $business->id,
            'template_id' => $template->id,
            'audience' => $data['audience'],
            'values' => $values,
            'recipients' => $recipients->count(),
            'created_by' => $actor->id,
        ]);

        SendWhatsAppCampaign::dispatchAfterResponse($campaign->id, $recipients->all());

        if (! empty($data['draft'])) {
            WhatsAppOfferDraft::query()->where('business_id', $business->id)->where('uuid', $data['draft'])
                ->update(['times_sent' => DB::raw('times_sent + 1'), 'last_sent_at' => now()]);
        }

        return $campaign;
    }

    /**
     * Who a send goes to: a group, or the customers the owner ticked. Ticked
     * numbers must be the shop's own people, never any number typed in.
     *
     * @param  array<string, mixed>  $data
     * @return Collection<int, array{phone: string, name: ?string}>
     */
    private function audiencePool(Business $business, array $data): Collection
    {
        if ($data['audience'] !== self::PICKED) {
            return $this->recipients($business, $data['audience']);
        }
        $wanted = collect((array) ($data['phones'] ?? []))
            ->map(fn ($p) => ShopCustomer::normalizePhone((string) $p))->filter()->flip();

        return collect($this->people($business))
            ->filter(fn ($p) => $wanted->has($p['phone']))
            ->map(fn ($p) => ['phone' => $p['phone'], 'name' => $p['name']])
            ->values();
    }

    /**
     * Everyone the shop can send an offer to, one row per number, with the
     * groups they are in (for the owner's filters and ticks).
     *
     * @return list<array{phone: string, name: ?string, groups: list<string>, optedOut: bool}>
     */
    public function people(Business $business): array
    {
        $rows = [];
        foreach (['followers', 'customers', 'lapsed', 'occasions', 'book'] as $group) {
            foreach ($this->recipients($business, $group) as $r) {
                $rows[$r['phone']] ??= ['phone' => $r['phone'], 'name' => $r['name'], 'groups' => []];
                $rows[$r['phone']]['name'] ??= $r['name'];
                $rows[$r['phone']]['groups'][] = $group;
            }
        }
        $capped = $this->capped($business)->flip();

        return collect($rows)
            ->map(fn ($r) => $r + [
                'optedOut' => $this->sender->optedOut($r['phone']),
                'monthFull' => $capped->has($r['phone']),
            ])
            ->sortBy(fn ($r) => mb_strtolower((string) ($r['name'] ?? '~'.$r['phone'])))
            ->values()->all();
    }

    /**
     * Sends so far, for the owner's report: filter by dates and message, and
     * how each went (sent, delivered, read, failed, cost).
     *
     * @param  array{from?: ?string, to?: ?string, template?: ?string, page?: ?int}  $filters
     * @return array<string, mixed>
     */
    public function report(Business $business, array $filters): array
    {
        $zone = config('app.business_timezone', 'Asia/Kolkata');
        $from = Carbon::parse($filters['from'] ?? now($zone)->subDays(29)->toDateString(), $zone)->startOfDay()->utc();
        $to = Carbon::parse($filters['to'] ?? now($zone)->toDateString(), $zone)->endOfDay()->utc();

        $query = WhatsAppCampaign::query()->with('template:id,uuid,name,display_name')
            ->where('business_id', $business->id)
            ->whereBetween('created_at', [$from, $to])
            ->when($filters['template'] ?? null, fn ($q, $t) => $q->whereHas('template', fn ($w) => $w->where('uuid', $t)));

        $ids = (clone $query)->pluck('id');
        $byStatus = DB::table('whatsapp_messages')->whereIn('campaign_id', $ids)
            ->selectRaw('campaign_id, status, COUNT(*) as n, COALESCE(SUM(shop_charge), 0) as cost')
            ->groupBy('campaign_id', 'status')->get()->groupBy('campaign_id');
        $tally = function ($rows): array {
            $n = fn (string $k) => (int) ($rows?->firstWhere('status', $k)?->n ?? 0);

            return [
                'sent' => $n('sent') + $n('delivered') + $n('read'),
                'delivered' => $n('delivered') + $n('read'),
                'read' => $n('read'),
                'failed' => $n('failed'),
                'waiting' => $n('queued'),
                'cost' => round((float) ($rows?->sum('cost') ?? 0), 2),
            ];
        };

        $page = $query->latest('id')->paginate(20, ['*'], 'page', max(1, (int) ($filters['page'] ?? 1)));
        $all = collect($ids)->map(fn ($id) => $tally($byStatus->get($id)));

        return [
            'from' => $from->copy()->timezone($zone)->toDateString(),
            'to' => $to->copy()->timezone($zone)->toDateString(),
            'totals' => [
                'campaigns' => $ids->count(),
                'recipients' => (int) (clone $query)->sum('recipients'),
                'sent' => $all->sum('sent'),
                'delivered' => $all->sum('delivered'),
                'read' => $all->sum('read'),
                'failed' => $all->sum('failed'),
                'cost' => round($all->sum('cost'), 2),
            ],
            'templates' => $this->shopTemplates()->map(fn (WhatsAppTemplate $t) => ['id' => $t->uuid, 'name' => $t->display_name ?: $t->name])->values()->all(),
            'campaigns' => collect($page->items())->map(fn (WhatsAppCampaign $c) => [
                'id' => $c->uuid,
                'template' => $c->template?->display_name ?: $c->template?->name,
                'audience' => $this->audienceLabel($c->audience),
                'values' => array_values((array) $c->values),
                'recipients' => $c->recipients,
                'finished' => $c->finished_at !== null,
                'createdAt' => $c->created_at?->toIso8601String(),
            ] + $tally($byStatus->get($c->id)))->all(),
            'meta' => ['page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()],
        ];
    }

    /**
     * One send, number by number: who got it and how far it got.
     *
     * @return array<string, mixed>|null
     */
    public function detail(Business $business, string $uuid, ?string $status): ?array
    {
        $campaign = WhatsAppCampaign::query()->with('template:id,name,display_name')
            ->where('business_id', $business->id)->where('uuid', $uuid)->first();
        if ($campaign === null) {
            return null;
        }
        $names = collect($this->people($business))->pluck('name', 'phone');
        $messages = WhatsAppMessage::query()->where('campaign_id', $campaign->id)
            ->when($status === 'sent', fn ($q) => $q->whereIn('status', ['sent', 'delivered', 'read']))
            ->when(in_array($status, ['delivered', 'read', 'failed', 'queued'], true), fn ($q) => $status === 'delivered'
                ? $q->whereIn('status', ['delivered', 'read'])
                : $q->where('status', $status))
            ->latest('id')->limit(2000)->get(['phone', 'status', 'error', 'shop_charge', 'created_at', 'updated_at']);

        return [
            'id' => $campaign->uuid,
            'template' => $campaign->template?->display_name ?: $campaign->template?->name,
            'audience' => $this->audienceLabel($campaign->audience),
            'values' => array_values((array) $campaign->values),
            'createdAt' => $campaign->created_at?->toIso8601String(),
            'messages' => $messages->map(fn (WhatsAppMessage $m) => [
                'phone' => $m->phone,
                'name' => $names[$m->phone] ?? $names[ShopCustomer::normalizePhone($m->phone)] ?? null,
                'status' => $m->status,
                'error' => $m->error,
                'cost' => (float) $m->shop_charge,
                'at' => $m->updated_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * The offer messages shops can send: Listee's ready-made ones (whether
     * WhatsApp approved them yet or not) and any other approved shop template.
     * `status`: ready | pending (with WhatsApp) | rejected | soon (not sent for approval).
     *
     * @return list<array<string, mixed>>
     */
    public function kinds(): array
    {
        $presets = collect(WhatsAppTemplateService::PRESETS)->where('forShops', true)->keyBy('name');
        $made = WhatsAppTemplate::query()->whereIn('name', $presets->keys())->orWhere('for_shops', true)->get()->keyBy('name');
        $out = [];

        foreach ($presets as $name => $p) {
            $t = $made->get($name);
            $status = $t === null ? 'soon'
                : ($t->status === 'APPROVED' && $t->for_shops ? 'ready'
                    : ($t->status === 'REJECTED' ? 'rejected' : 'pending'));
            $out[] = $status === 'ready' ? $this->kindFromTemplate($t) : $this->kindFromPreset($p, $status, $t);
        }
        foreach ($this->shopTemplates() as $t) {
            if (! $presets->has($t->name)) {
                $out[] = $this->kindFromTemplate($t);
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function kindFromTemplate(WhatsAppTemplate $t): array
    {
        return [
            'key' => $t->name,
            'templateId' => $t->uuid,
            'title' => $t->display_name ?: $t->name,
            'status' => 'ready',
            'headerFormat' => $t->header_format,
            'header' => $t->header,
            'headerMediaUrl' => $t->header_media_url,
            'body' => $t->body,
            'footer' => $t->footer,
            'buttons' => $t->buttons ?? [],
            'variables' => [
                'header' => $t->variables['header'] ?? null,
                'body' => array_values((array) ($t->variables['body'] ?? [])),
                'buttons' => (object) ($t->variables['buttons'] ?? []),
            ],
            'fields' => $this->templates->ownerFields($t),
        ];
    }

    /**
     * A ready-made message WhatsApp has not approved yet: the same blanks, so
     * the shop can fill it in and keep it until it is approved.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private function kindFromPreset(array $p, string $status, ?WhatsAppTemplate $t): array
    {
        $fields = [];
        if (($p['header']['var']['source'] ?? null) === 'custom') {
            $fields[] = ['key' => 'header', 'label' => (string) ($p['header']['var']['label'] ?? 'Heading'), 'sample' => (string) ($p['header']['var']['sample'] ?? '')];
        }
        foreach (array_values($p['bodyVars']) as $i => $v) {
            if (($v['source'] ?? null) === 'custom') {
                $fields[] = ['key' => "body.{$i}", 'label' => (string) ($v['label'] ?? 'Value '.($i + 1)), 'sample' => (string) ($v['sample'] ?? '')];
            }
        }
        $buttonVars = [];
        foreach (array_values($p['buttons'] ?? []) as $i => $b) {
            if (isset($b['var'])) {
                $buttonVars[(string) $i] = $b['var'];
            }
        }

        return [
            'key' => $p['name'],
            'templateId' => null,
            'title' => $p['title'],
            'status' => $status,
            'headerFormat' => $p['header'] ? 'TEXT' : null,
            'header' => $p['header']['text'] ?? null,
            'headerMediaUrl' => null,
            'body' => $p['body'],
            'footer' => $p['footer'] ?? null,
            'buttons' => array_map(fn ($b) => array_diff_key($b, ['var' => true]), $p['buttons'] ?? []),
            'variables' => [
                'header' => $p['header']['var'] ?? null,
                'body' => array_values($p['bodyVars']),
                'buttons' => (object) $buttonVars,
            ],
            'fields' => $fields,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function drafts(Business $business): array
    {
        return WhatsAppOfferDraft::query()->where('business_id', $business->id)->latest('updated_at')->limit(50)->get()
            ->map(fn (WhatsAppOfferDraft $d) => [
                'id' => $d->uuid,
                'kind' => $d->kind,
                'values' => (object) ($d->values ?? []),
                'audience' => $d->audience,
                'phones' => $d->phones ?? [],
                'timesSent' => $d->times_sent,
                'lastSentAt' => $d->last_sent_at?->toIso8601String(),
                'updatedAt' => $d->updated_at?->toIso8601String(),
            ])->all();
    }

    /**
     * Keep an offer the shop filled in (new, or changing one of its own).
     *
     * @param  array{kind: string, values?: array<string, string|null>, audience: string, phones?: list<string>}  $data
     */
    public function saveDraft(Business $business, ?string $uuid, array $data): WhatsAppOfferDraft
    {
        if (! collect($this->kinds())->contains('key', $data['kind'])) {
            throw ValidationException::withMessages(['kind' => ['Pick one of the offer messages.']]);
        }
        $draft = $uuid === null
            ? new WhatsAppOfferDraft(['business_id' => $business->id])
            : WhatsAppOfferDraft::query()->where('business_id', $business->id)->where('uuid', $uuid)->firstOrFail();
        $values = collect((array) ($data['values'] ?? []))
            ->map(fn ($v) => mb_substr(trim(preg_replace('/\s+/', ' ', (string) $v)), 0, 200))
            ->filter(fn ($v) => $v !== '')->all();
        $draft->fill([
            'kind' => $data['kind'],
            'values' => $values,
            'audience' => $data['audience'],
            'phones' => $data['audience'] === self::PICKED ? array_values(array_unique((array) ($data['phones'] ?? []))) : null,
        ])->save();

        return $draft;
    }

    public function deleteDraft(Business $business, string $uuid): bool
    {
        return WhatsAppOfferDraft::query()->where('business_id', $business->id)->where('uuid', $uuid)->delete() > 0;
    }

    private function audienceLabel(string $audience): string
    {
        return $audience === self::PICKED ? 'Chosen customers' : (self::AUDIENCES[$audience] ?? $audience);
    }

    /** Approved marketing templates the admin made available to shops. @return Collection<int, WhatsAppTemplate> */
    public function shopTemplates(): Collection
    {
        return WhatsAppTemplate::query()->approved()->where('for_shops', true)->orderBy('display_name')->get();
    }

    /**
     * The people in an audience who have a valid mobile number, newest first,
     * one entry per number.
     *
     * @return Collection<int, array{phone: string, name: ?string}>
     */
    public function recipients(Business $business, string $audience): Collection
    {
        $rows = $audience === 'book'
            ? ShopCustomer::query()->where('business_id', $business->id)->where('whatsapp_ok', true)->latest('id')->get(['name', 'phone'])
            : $this->push->audienceQuery($business, $audience)->whereNotNull('phone')->latest('id')->get(['name', 'phone']);

        return $rows
            ->map(fn ($row) => ['phone' => ShopCustomer::normalizePhone($row->phone), 'name' => $row->name])
            ->filter(fn ($r) => $r['phone'] !== null)
            ->unique('phone')
            ->values();
    }

    /** Messages the shop's offers used this month (failed ones don't count). */
    public function usedThisMonth(Business $business): int
    {
        return WhatsAppMessage::query()
            ->where('business_id', $business->id)
            ->where('purpose', 'campaign')
            ->where('status', '!=', 'failed')
            ->where('created_at', '>=', $this->localStartOf('month'))
            ->count();
    }

    private function blockedReason(Business $business, ?int $limit, int $used): ?string
    {
        if (! $this->settings->active()) {
            return 'WhatsApp offers are not switched on yet.';
        }
        if ($this->wallet->messagesLeft('marketing') < 1) {
            return 'WhatsApp offers are paused for now. Please try again later.';
        }
        // Every shop can send; its WhatsApp balance pays.
        $price = $this->shopWallet->price('marketing');
        $balance = $this->shopWallet->balance($business);
        if ($balance + 0.0001 < $price) {
            return 'Recharge your WhatsApp balance to send offers (₹'.WhatsAppShopWalletService::money($price).' a message). Balance now ₹'.WhatsAppShopWalletService::money($balance).'.';
        }
        if ($this->shopTemplates()->isEmpty()) {
            return 'No WhatsApp templates are ready yet. They appear here once approved.';
        }
        if ($limit !== null && $used >= $limit) {
            return $limit === 0
                ? 'Your plan does not include WhatsApp messages. Upgrade to send them.'
                : "All {$limit} WhatsApp messages your plan allows this month are used.";
        }

        $local = now(config('app.business_timezone'));
        if ($local->hour >= self::QUIET_FROM || $local->hour < self::QUIET_UNTIL) {
            return 'WhatsApp offers go out between 9 AM and 9 PM so customers aren’t disturbed.';
        }
        if (WhatsAppCampaign::query()->where('business_id', $business->id)->where('created_at', '>=', $this->localStartOf('day'))->exists()) {
            return 'One WhatsApp offer a day keeps customers from blocking you. Send again tomorrow.';
        }

        return null;
    }

    /** Numbers that already got the monthly per-number cap of offers. @return Collection<int, string> */
    private function capped(Business $business): Collection
    {
        return DB::table('whatsapp_messages')
            ->where('business_id', $business->id)
            ->where('purpose', 'campaign')
            ->where('status', '!=', 'failed')
            ->where('created_at', '>=', $this->localStartOf('month'))
            ->groupBy('phone')
            ->havingRaw('count(*) >= ?', [self::PER_PHONE_PER_MONTH])
            ->pluck('phone');
    }

    private function localStartOf(string $unit): Carbon
    {
        return now(config('app.business_timezone'))->startOf($unit)->utc();
    }
}
