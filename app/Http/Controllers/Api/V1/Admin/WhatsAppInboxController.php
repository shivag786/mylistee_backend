<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\ShopCustomer;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\AuditService;
use App\Services\WhatsApp\MetaCloudClient;
use App\Services\WhatsApp\WhatsAppSender;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Admin → WhatsApp → Inbox: one conversation per number, with what people
 * wrote to Listee and everything Listee sent them. Admin can reply for free
 * while the 24-hour window is open.
 */
class WhatsAppInboxController extends Controller
{
    public function __construct(
        private readonly WhatsAppSettings $settings,
        private readonly WhatsAppSender $sender,
        private readonly MetaCloudClient $client,
        private readonly AuditService $audit,
    ) {}

    /** GET /admin/whatsapp/inbox?search=&page= — newest conversation first. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:40'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'unread' => ['sometimes', 'boolean'],
        ]);
        $digits = preg_replace('/\D+/', '', (string) ($data['search'] ?? ''));
        $page = (int) ($data['page'] ?? 1);
        $perPage = 30;

        $all = DB::query()->fromSub(
            DB::table('whatsapp_inbox')->select('phone', 'created_at')
                ->unionAll(DB::table('whatsapp_messages')->select('phone', 'created_at')),
            't',
        )->select('phone', DB::raw('MAX(created_at) as last_at'))->groupBy('phone');

        if ($digits !== '') {
            $all->where('phone', 'like', "%{$digits}%");
        } elseif (($data['search'] ?? '') !== '') {
            // A name: match people who wrote in, users and shop owners.
            $phones = $this->phonesForName((string) $data['search']);
            $all->whereIn('phone', $phones->all() ?: ['-']);
        }
        if ($request->boolean('unread')) {
            $all->whereIn('phone', DB::table('whatsapp_inbox')->whereNull('read_at')->select('phone'));
        }

        $total = DB::query()->fromSub($all, 'c')->count();
        $rows = (clone $all)->orderByDesc('last_at')->forPage($page, $perPage)->get();
        $phones = $rows->pluck('phone')->all();

        $unread = DB::table('whatsapp_inbox')->whereIn('phone', $phones)->whereNull('read_at')
            ->selectRaw('phone, count(*) as n')->groupBy('phone')->pluck('n', 'phone');
        $people = $this->people($phones);

        $conversations = $rows->map(function ($row) use ($unread, $people) {
            $last = $this->lastItem((string) $row->phone);

            return [
                'phone' => (string) $row->phone,
                'who' => $people[$row->phone] ?? null,
                'unread' => (int) ($unread[$row->phone] ?? 0),
                'last' => $last,
                'lastAt' => $last['at'] ?? null,
                'windowOpen' => $this->sender->windowOpen((string) $row->phone),
            ];
        })->values();

        return ApiResponse::success([
            'conversations' => $conversations,
            'page' => $page,
            'lastPage' => max(1, (int) ceil($total / $perPage)),
            'total' => $total,
            'unreadTotal' => self::unreadTotal(),
        ]);
    }

    /** GET /admin/whatsapp/inbox/{phone} — the conversation; marks it read. */
    public function show(string $phone): JsonResponse
    {
        $phone = $this->phone($phone);

        $in = DB::table('whatsapp_inbox')->where('phone', $phone)->latest('id')->take(150)->get()
            ->map(fn ($m) => [
                'id' => 'in-'.$m->id,
                'direction' => 'in',
                'type' => $m->type,
                'body' => $m->body,
                'mediaId' => $m->media_id,
                'mime' => $m->media_mime,
                'at' => Carbon::parse($m->created_at)->toIso8601String(),
            ]);

        $out = WhatsAppMessage::query()->with(['template:id,name,display_name', 'business:id,name'])
            ->where('phone', $phone)->latest('id')->take(150)->get()
            ->map(fn (WhatsAppMessage $m) => [
                'id' => 'out-'.$m->uuid,
                'direction' => 'out',
                'type' => $m->purpose === 'reply' ? 'text' : 'template',
                'body' => $m->body,
                'template' => $m->template?->display_name ?: $m->template?->name,
                'purpose' => $m->purpose,
                'business' => $m->business?->name,
                'status' => $m->status,
                'error' => $m->error,
                'at' => $m->created_at?->toIso8601String(),
            ]);

        $items = $in->concat($out)->sortBy('at')->values();
        DB::table('whatsapp_inbox')->where('phone', $phone)->whereNull('read_at')->update(['read_at' => now()]);

        $lastIn = DB::table('whatsapp_contacts')->where('phone', $phone)->value('last_inbound_at');

        return ApiResponse::success([
            'phone' => $phone,
            'who' => $this->people([$phone])[$phone] ?? null,
            'windowOpen' => $this->sender->windowOpen($phone),
            'windowClosesAt' => $lastIn ? Carbon::parse($lastIn)->addHours(24)->toIso8601String() : null,
            'items' => $items,
            'unreadTotal' => self::unreadTotal(),
        ]);
    }

    /** POST /admin/whatsapp/inbox/{phone}/reply {text} — free inside the 24-hour window. */
    public function reply(Request $request, string $phone): JsonResponse
    {
        $phone = $this->phone($phone);
        $data = $request->validate(['text' => ['required', 'string', 'max:4000']]);

        if (! $this->settings->active()) {
            return ApiResponse::error('WhatsApp is switched off.', null, 422);
        }
        if (! $this->sender->windowOpen($phone)) {
            return ApiResponse::error('More than 24 hours since they last wrote, so WhatsApp only allows a template now. Send one from Templates → Test.', null, 422);
        }

        $message = WhatsAppMessage::create([
            'purpose' => 'reply',
            'phone' => $phone,
            'status' => 'queued',
            'category' => 'service',
            'cost' => 0,
            'body' => $data['text'],
        ]);

        try {
            $id = $this->client->sendText($this->settings->countryDigits().$phone, $data['text']);
            $message->update(['status' => 'sent', 'wamid' => $id ?: null]);
        } catch (Throwable $e) {
            Log::warning('WhatsApp reply failed', ['error' => $e->getMessage()]);
            $message->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)]);

            return ApiResponse::error('Not sent: '.$e->getMessage(), null, 422);
        }
        $this->audit->log($request->user(), 'whatsapp.reply', null, "WhatsApp reply to ...".substr($phone, -4));

        return ApiResponse::success(['id' => 'out-'.$message->uuid], 'Sent.');
    }

    /** GET /admin/whatsapp/media/{id} — a photo or file someone sent. */
    public function media(string $mediaId): Response|JsonResponse
    {
        abort_unless(DB::table('whatsapp_inbox')->where('media_id', $mediaId)->exists(), 404);
        try {
            $file = $this->client->downloadMedia($mediaId);
        } catch (Throwable $e) {
            return ApiResponse::error($e->getMessage(), null, 422);
        }

        return response($file['bytes'], 200, [
            'Content-Type' => $file['mime'],
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public static function unreadTotal(): int
    {
        return DB::table('whatsapp_inbox')->whereNull('read_at')->count();
    }

    private function phone(string $input): string
    {
        $phone = ShopCustomer::normalizePhone($input);
        abort_if($phone === null, 404);

        return $phone;
    }

    /** @return array{at: string, direction: string, text: string, status?: string}|null */
    private function lastItem(string $phone): ?array
    {
        $in = DB::table('whatsapp_inbox')->where('phone', $phone)->latest('id')->first();
        $out = WhatsAppMessage::query()->with('template:id,name,display_name')->where('phone', $phone)->latest('id')->first();

        $inAt = $in ? Carbon::parse($in->created_at) : null;
        if ($in && (! $out || $inAt->gte($out->created_at))) {
            return ['at' => $inAt->toIso8601String(), 'direction' => 'in', 'text' => $in->body ?: '['.$in->type.']'];
        }
        if ($out) {
            return [
                'at' => $out->created_at->toIso8601String(),
                'direction' => 'out',
                'text' => $out->body ?: ($out->template?->display_name ?: $out->template?->name ?: $out->purpose),
                'status' => $out->status,
            ];
        }

        return null;
    }

    /**
     * Who each number is: the name they use on WhatsApp, their Listee account
     * and their shop.
     *
     * @param  list<string>  $phones
     * @return array<string, array{name: ?string, role: ?string, shop: ?string}>
     */
    private function people(array $phones): array
    {
        if ($phones === []) {
            return [];
        }
        $variants = collect($phones)->flatMap(fn ($p) => [$p, "+91{$p}", "91{$p}", "0{$p}"])->all();
        $users = User::query()->whereIn('phone', $variants)->get(['id', 'name', 'phone', 'role'])
            ->keyBy(fn (User $u) => ShopCustomer::normalizePhone((string) $u->phone));
        $shops = Business::query()->whereIn('owner_id', $users->pluck('id'))->get(['owner_id', 'name'])->keyBy('owner_id');
        $waNames = DB::table('whatsapp_contacts')->whereIn('phone', $phones)->pluck('name', 'phone');
        $byShopPhone = Business::query()->whereIn('phone', $variants)->orWhereIn('whatsapp', $variants)->get(['name', 'phone', 'whatsapp'])
            ->flatMap(fn ($b) => array_filter([ShopCustomer::normalizePhone((string) $b->phone) => $b->name, ShopCustomer::normalizePhone((string) $b->whatsapp) => $b->name]));

        $out = [];
        foreach ($phones as $p) {
            $user = $users[$p] ?? null;
            $role = $user?->role instanceof UserRole ? $user->role->value : ($user?->role ? (string) $user->role : null);
            $out[$p] = [
                'name' => $user?->name ?: ($waNames[$p] ?? null),
                'waName' => $waNames[$p] ?? null,
                'role' => $role,
                'shop' => $user ? ($shops[$user->id]->name ?? ($byShopPhone[$p] ?? null)) : ($byShopPhone[$p] ?? null),
            ];
        }

        return $out;
    }

    /** @return Collection<int, string> */
    private function phonesForName(string $name): Collection
    {
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $name).'%';
        $wa = DB::table('whatsapp_contacts')->where('name', 'like', $like)->pluck('phone');
        $users = User::query()->where('name', 'like', $like)->pluck('phone');
        $owners = User::query()->whereIn('id', Business::query()->where('name', 'like', $like)->select('owner_id'))->pluck('phone');

        return $wa->concat($users)->concat($owners)
            ->map(fn ($p) => ShopCustomer::normalizePhone((string) $p))->filter()->unique()->values();
    }
}
