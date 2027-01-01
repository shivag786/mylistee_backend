<?php

namespace App\Services\WhatsApp;

use App\Enums\UserRole;
use App\Jobs\SendWhatsAppBroadcast;
use App\Models\Business;
use App\Models\ShopCustomer;
use App\Models\User;
use App\Models\WhatsAppBroadcast;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A WhatsApp greeting from Listee itself (Happy New Year, a festival) to all
 * customers or all shops. Listee's wallet pays, so the admin sees how many
 * people there are and what it costs before anything goes.
 *
 * A template that says the person's name goes only to people whose name we
 * have; the others get the second template, the one without a name.
 *
 * Nobody gets the same greeting twice: sending again reaches only people who
 * are new or whose message failed. Demo accounts, people who replied STOP and
 * numbers outside India (another price at Meta) are left out. Customers a shop
 * added to its own book are never included: they agreed to hear from the shop.
 */
class WhatsAppBroadcastService
{
    public const PURPOSE = 'broadcast';

    public const AUDIENCES = ['customers' => 'Customers', 'shops' => 'Shops'];

    /** What a greeting can fill in by itself: the person's (or shop's) name. */
    private const SOURCES = ['customer_name', 'fixed'];

    /** Names the app puts in when it was not told one. */
    private const NOT_NAMES = ['listee user', 'dev user', 'customer', 'guest', 'user'];

    /** A send not finished after this long has died; another may start. */
    private const STUCK_MINUTES = 15;

    public function __construct(
        private readonly WhatsAppSettings $settings,
        private readonly WhatsAppTemplateService $templates,
        private readonly WhatsAppWalletService $wallet,
        private readonly WhatsAppSender $sender,
    ) {}

    /** @return array<string, mixed> everything the admin's Greetings screen needs */
    public function summary(): array
    {
        $stopped = $this->stopped();

        return [
            'active' => $this->settings->active(),
            'groups' => collect(self::AUDIENCES)->map(function (string $label, string $key) use ($stopped): array {
                $accounts = $this->accounts($key);
                $people = $this->people($accounts);

                return [
                    'key' => $key,
                    'label' => $label,
                    'total' => $accounts->count(),
                    'withMobile' => $people->count(),
                    'withName' => $people->whereNotNull('name')->count(),
                    'withoutName' => $people->whereNull('name')->count(),
                    'stopped' => $people->filter(fn ($p) => $stopped->has($p['phone']))->count(),
                ];
            })->values()->all(),
            'templates' => $this->usable()->map(fn (WhatsAppTemplate $t) => $this->templates->present($t) + [
                'usesName' => $this->usesName($t),
                'price' => $this->wallet->price((string) $t->category),
            ])->all(),
            'recent' => $this->recent(),
        ];
    }

    /**
     * Who one send would reach now, and what it would cost.
     *
     * @return array<string, mixed>
     */
    public function preview(string $audience, string $templateUuid, ?string $plainUuid): array
    {
        $plan = $this->plan($audience, ...$this->pick($templateUuid, $plainUuid));

        return array_diff_key($plan, ['people' => true]);
    }

    /** Send a greeting. Delivery runs after the response. */
    public function send(User $actor, string $audience, string $templateUuid, ?string $plainUuid): WhatsAppBroadcast
    {
        if (! $this->settings->active()) {
            $this->fail('WhatsApp is switched off.');
        }
        [$template, $plain] = $this->pick($templateUuid, $plainUuid);

        // Two quick clicks must not pay twice.
        $started = Cache::lock('whatsapp-broadcast', 30)->get(function () use ($actor, $audience, $template, $plain): array {
            if (WhatsAppBroadcast::query()->whereNull('finished_at')->where('created_at', '>', now()->subMinutes(self::STUCK_MINUTES))->exists()) {
                $this->fail('A greeting is still going out. Wait for it to finish.');
            }
            $plan = $this->plan($audience, $template, $plain);
            if ($plan['recipients'] === 0) {
                $this->fail('Nobody is left to send this to: everyone already got it, or has no mobile number or name.');
            }
            if (! $plan['affordable']) {
                $this->fail('This needs ₹'.number_format($plan['cost'], 2).' but the WhatsApp wallet can spend only ₹'.number_format($plan['spendable'], 2).'. Add money at Meta and record it in the wallet.');
            }

            return [WhatsAppBroadcast::create([
                'template_id' => $template->id,
                'plain_template_id' => $plain?->id,
                'audience' => $audience,
                'recipients' => $plan['recipients'],
                'estimated_cost' => $plan['cost'],
                'created_by' => $actor->id,
            ]), $plan['people']];
        });
        if (! is_array($started)) {
            $this->fail('A greeting is still going out. Wait for it to finish.');
        }

        [$broadcast, $people] = $started;
        SendWhatsAppBroadcast::dispatchAfterResponse($broadcast->id, $people);

        return $broadcast;
    }

    /**
     * The greeting to one number, before it goes to everyone. A number of the
     * group gets its real message (its own name) and is left out of the big send;
     * any other number gets the template with its sample name.
     *
     * @return array{name: ?string, inGroup: bool}
     */
    public function sendOne(string $audience, string $templateUuid, ?string $plainUuid, string $phone): array
    {
        if (! $this->settings->active()) {
            $this->fail('WhatsApp is switched off.');
        }
        [$template, $plain] = $this->pick($templateUuid, $plainUuid);
        $digits = ShopCustomer::normalizePhone($phone);
        if ($digits === null) {
            $this->fail('Enter a 10-digit mobile number.');
        }
        if ($this->stopped()->has($digits)) {
            $this->fail('This number replied STOP, so it gets no greetings.');
        }

        $person = $this->people($this->accounts($audience))->firstWhere('phone', $digits);
        $name = $person['name'] ?? null;
        if ($person !== null && $name === null && $this->usesName($template)) {
            $template = $plain ?? $this->fail('We have no name for this number. Pick the template without a name too.');
        }
        $sample = $this->blanks($template)->firstWhere('source', 'customer_name')['sample'] ?? WhatsAppTemplateService::SOURCES['customer_name']['sample'];

        $message = $this->sender->send($template, $digits, $person !== null ? self::PURPOSE : 'test', ['customer_name' => $person !== null ? $name : $sample]);
        if ($message->status === 'failed') {
            $this->fail($message->error ?: 'Could not send.');
        }

        return ['name' => $name, 'inGroup' => $person !== null];
    }

    /** @return array{0: WhatsAppTemplate, 1: ?WhatsAppTemplate} */
    private function pick(string $templateUuid, ?string $plainUuid): array
    {
        $usable = $this->usable();
        $template = $usable->firstWhere('uuid', $templateUuid);
        if ($template === null) {
            $this->fail('Pick an approved greeting template.');
        }
        // The second template only matters when the first one says a name.
        if ($plainUuid === null || ! $this->usesName($template)) {
            return [$template, null];
        }
        $plain = $usable->firstWhere('uuid', $plainUuid);
        if ($plain === null || $this->usesName($plain)) {
            $this->fail('For people without a name, pick an approved template that has no name in it.');
        }

        return [$template, $plain];
    }

    /** @return array<string, mixed> */
    private function plan(string $audience, WhatsAppTemplate $template, ?WhatsAppTemplate $plain): array
    {
        $stopped = $this->stopped();
        $got = WhatsAppMessage::query()->whereIn('template_id', array_filter([$template->id, $plain?->id]))
            ->where('purpose', self::PURPOSE)->where('status', '!=', 'failed')->pluck('phone')->flip();

        $reachable = $this->people($this->accounts($audience))->reject(fn ($p) => $stopped->has($p['phone']));
        $left = $reachable->reject(fn ($p) => $got->has($p['phone']));
        $needsName = $this->usesName($template);
        [$first, $nameless] = $left->partition(fn ($p) => ! $needsName || $p['name'] !== null);
        $second = $plain !== null ? $nameless : $nameless->take(0);

        $cost = round($first->count() * $this->wallet->price((string) $template->category)
            + ($plain !== null ? $second->count() * $this->wallet->price((string) $plain->category) : 0), 2);
        $spendable = round(max(0, $this->wallet->balance() - $this->settings->minBalance()), 2);

        return [
            'recipients' => $first->count() + $second->count(),
            'first' => $first->count(),
            'second' => $second->count(),
            // No name, and no template without a name was picked.
            'skippedNoName' => $nameless->count() - $second->count(),
            'alreadyGot' => $reachable->count() - $left->count(),
            'cost' => $cost,
            'spendable' => $spendable,
            'affordable' => $cost <= $spendable,
            'people' => $first->map(fn ($p) => $p + ['plain' => false])
                ->concat($second->map(fn ($p) => $p + ['plain' => true]))->values()->all(),
        ];
    }

    /**
     * Approved templates a greeting can send as they are: every blank is the
     * person's name or a fixed text (an order number or offer has no value here).
     *
     * @return Collection<int, WhatsAppTemplate>
     */
    private function usable(): Collection
    {
        return WhatsAppTemplate::query()->approved()->whereIn('category', ['MARKETING', 'UTILITY'])->latest('id')->get()->toBase()
            ->filter(function (WhatsAppTemplate $t): bool {
                $media = in_array($t->header_format, ['IMAGE', 'VIDEO', 'DOCUMENT'], true);
                if ($media ? blank($t->header_media_url) : (WhatsAppTemplate::countVars($t->header) > 0 && empty($t->variables['header']))) {
                    return false;
                }

                return count((array) ($t->variables['body'] ?? [])) >= WhatsAppTemplate::countVars($t->body)
                    && $this->blanks($t)->every(fn ($var) => in_array($var['source'] ?? null, self::SOURCES, true)
                        && ($var['source'] !== 'fixed' || filled($var['value'] ?? null)));
            })->values();
    }

    /** Every blank of a template: heading, text and buttons. */
    private function blanks(WhatsAppTemplate $t): Collection
    {
        $header = $t->header_format === 'TEXT' && WhatsAppTemplate::countVars($t->header) > 0 ? [$t->variables['header'] ?? null] : [];

        return collect([...$header, ...array_values((array) ($t->variables['body'] ?? [])), ...array_values((array) ($t->variables['buttons'] ?? []))]);
    }

    private function usesName(WhatsAppTemplate $t): bool
    {
        return $this->blanks($t)->contains(fn ($var) => ($var['source'] ?? null) === 'customer_name');
    }

    /** One row per Indian mobile number. */
    private function people(Collection $accounts): Collection
    {
        return $accounts->whereNotNull('phone')->unique('phone')->values();
    }

    /**
     * Active accounts of a group, with or without a mobile number. A shop is
     * reached on its owner's login number and greeted by the shop's name.
     *
     * @return Collection<int, array{phone: ?string, name: ?string}>
     */
    private function accounts(string $group): Collection
    {
        $row = fn (?string $phone, ?string $name) => ['phone' => ShopCustomer::normalizePhone($phone), 'name' => $this->realName($name)];

        return $group === 'shops'
            ? Business::query()->where('status', 'active')->whereHas('owner', fn ($q) => $q->where('is_demo', false))
                ->with('owner:id,phone')->get(['id', 'name', 'owner_id'])->toBase()
                ->map(fn (Business $b) => $row($b->owner?->phone, $b->name))
            : User::query()->where('role', UserRole::Customer->value)->where('status', 'active')->where('is_demo', false)
                ->get(['id', 'name', 'phone'])->toBase()
                ->map(fn (User $u) => $row($u->phone, $u->name));
    }

    /** The name on one line, or null when there is none (empty, a number, "Listee User"). */
    private function realName(?string $name): ?string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));

        return preg_match('/\pL/u', $name) === 1 && ! in_array(mb_strtolower($name), self::NOT_NAMES, true) ? $name : null;
    }

    /** @return Collection<string, int> numbers that replied STOP, as keys */
    private function stopped(): Collection
    {
        return DB::table('whatsapp_opt_outs')->pluck('phone')->flip();
    }

    /** @return list<array<string, mixed>> */
    private function recent(): array
    {
        return WhatsAppBroadcast::query()->with('template:id,name,display_name')->latest('id')->limit(10)->get()
            ->map(function (WhatsAppBroadcast $b): array {
                $rows = WhatsAppMessage::query()->where('ref', 'like', $b->refPrefix().'%')
                    ->selectRaw('status, COUNT(*) as n, SUM(cost) as spent')->groupBy('status')->get()->toBase()->keyBy('status');
                $n = fn (string ...$s) => (int) collect($s)->sum(fn ($k) => $rows->get($k)?->n ?? 0);

                return [
                    'id' => $b->uuid,
                    'template' => $b->template?->display_name ?: $b->template?->name,
                    'audience' => self::AUDIENCES[$b->audience] ?? $b->audience,
                    'recipients' => $b->recipients,
                    'estimatedCost' => $b->estimated_cost,
                    'cost' => round((float) $rows->except('failed')->sum('spent'), 2),
                    'sent' => $n('sent', 'delivered', 'read'),
                    'delivered' => $n('delivered', 'read'),
                    'read' => $n('read'),
                    'failed' => $n('failed'),
                    'status' => $b->finished_at !== null ? 'done'
                        : ($b->created_at?->lt(now()->subMinutes(self::STUCK_MINUTES)) ? 'stopped' : 'sending'),
                    'createdAt' => $b->created_at?->toIso8601String(),
                ];
            })->all();
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['whatsapp' => [$message]]);
    }
}
