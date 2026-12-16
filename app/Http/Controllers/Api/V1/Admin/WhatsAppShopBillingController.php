<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Payment;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppPack;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\WhatsAppShopWalletService;
use App\Services\WhatsApp\WhatsAppWalletService;
use App\Support\ApiResponse;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Admin → WhatsApp → Shop billing: what shops pay per message, the recharge
 * packs on sale, every shop's balance, and what WhatsApp earns Listee.
 */
class WhatsAppShopBillingController extends Controller
{
    public function __construct(
        private readonly WhatsAppSettings $settings,
        private readonly WhatsAppShopWalletService $shopWallet,
        private readonly WhatsAppWalletService $metaWallet,
    ) {}

    /** GET /admin/whatsapp/shop-billing */
    public function show(): JsonResponse
    {
        return ApiResponse::success($this->payload(), 'Shop billing.');
    }

    /** PUT /admin/whatsapp/shop-billing */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'shopBilling' => ['sometimes', 'boolean'],
            'shopPrices' => ['sometimes', 'array'],
            'shopPrices.utility' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'shopPrices.marketing' => ['sometimes', 'numeric', 'min:0', 'max:100'],
        ]);
        $this->settings->update($data);

        return ApiResponse::success($this->payload(), 'Shop billing saved.');
    }

    /** POST /admin/whatsapp/packs */
    public function storePack(Request $request): JsonResponse
    {
        $pack = WhatsAppPack::create($this->packData($request) + ['position' => (int) WhatsAppPack::query()->max('position') + 1]);

        return ApiResponse::success($this->shopWallet->presentPack($pack), 'Pack added.', status: 201);
    }

    /** PATCH /admin/whatsapp/packs/{uuid} */
    public function updatePack(Request $request, string $uuid): JsonResponse
    {
        $pack = WhatsAppPack::query()->where('uuid', $uuid)->firstOrFail();
        $pack->update($this->packData($request, true));

        return ApiResponse::success($this->shopWallet->presentPack($pack->fresh()), 'Pack saved.');
    }

    /** DELETE /admin/whatsapp/packs/{uuid} */
    public function destroyPack(string $uuid): JsonResponse
    {
        WhatsAppPack::query()->where('uuid', $uuid)->firstOrFail()->delete();

        return ApiResponse::success(null, 'Pack removed.');
    }

    /** GET /admin/whatsapp/shops — balances, newest activity first. */
    public function shops(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));
        $monthStart = $this->monthStart();
        $page = Business::query()
            ->select(['id', 'uuid', 'name', 'slug', 'city', 'whatsapp_balance', 'whatsapp_credits'])
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('slug', 'like', "%{$search}%")))
            ->when($request->boolean('withBalance'), fn ($q) => $q->where(fn ($w) => $w->where('whatsapp_balance', '>', 0)->orWhere('whatsapp_credits', '>', 0)))
            ->orderByDesc('whatsapp_balance')
            ->orderBy('name')
            ->paginate(25);

        $ids = collect($page->items())->pluck('id');
        $spent = WhatsAppMessage::query()->whereIn('business_id', $ids)->where('created_at', '>=', $monthStart)
            ->whereIn('purpose', WhatsAppShopWalletService::SHOP_PAID)
            ->selectRaw('business_id, COUNT(*) as n, SUM(shop_charge) as spent')->groupBy('business_id')->get()->keyBy('business_id');
        $recharged = Payment::query()->whereIn('business_id', $ids)->where('purpose', WhatsAppShopWalletService::PURPOSE)
            ->where('status', PaymentStatus::Captured)
            ->selectRaw('business_id, SUM(amount) as total, MAX(paid_at) as last')->groupBy('business_id')->get()->keyBy('business_id');

        return ApiResponse::success(collect($page->items())->map(fn (Business $b) => [
            'id' => $b->uuid,
            'name' => $b->name,
            'slug' => $b->slug,
            'city' => $b->city,
            'balance' => round((float) $b->whatsapp_balance, 2),
            'credits' => (int) $b->whatsapp_credits,
            'monthMessages' => (int) ($spent[$b->id]->n ?? 0),
            'monthSpent' => round((float) ($spent[$b->id]->spent ?? 0), 2),
            'recharged' => round((float) ($recharged[$b->id]->total ?? 0), 2),
            'lastRecharge' => isset($recharged[$b->id]->last) ? Carbon::parse($recharged[$b->id]->last)->toIso8601String() : null,
        ])->values(), 'Shops.', meta: [
            'currentPage' => $page->currentPage(),
            'lastPage' => $page->lastPage(),
            'total' => $page->total(),
        ]);
    }

    /** GET /admin/whatsapp/shops/{uuid} — one shop's balance history. */
    public function shop(string $uuid): JsonResponse
    {
        $business = Business::query()->where('uuid', $uuid)->firstOrFail();

        return ApiResponse::success([
            'id' => $business->uuid,
            'name' => $business->name,
            'balance' => $this->shopWallet->balance($business),
            'credits' => $this->shopWallet->credits($business),
            'month' => $this->shopWallet->month($business),
            'entries' => $this->shopWallet->entries($business, 50),
        ], 'Shop WhatsApp balance.');
    }

    /** POST /admin/whatsapp/shops/{uuid}/credit — give (or take back) balance. */
    public function credit(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'unit' => ['sometimes', 'in:inr,credit'],
            'amount' => ['required', 'numeric', 'between:-100000,100000', 'not_in:0'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $business = Business::query()->where('uuid', $uuid)->firstOrFail();
        if (($data['unit'] ?? 'inr') === 'credit') {
            $credits = $this->shopWallet->grantCredits($business, (int) round((float) $data['amount']), $request->user(), $data['note'] ?? null);

            return ApiResponse::success(['balance' => $this->shopWallet->balance($business), 'credits' => $credits], 'Credits updated.');
        }
        $balance = $this->shopWallet->grant($business, (float) $data['amount'], $request->user(), $data['note'] ?? null);

        return ApiResponse::success(['balance' => $balance, 'credits' => $this->shopWallet->credits($business)], 'Balance updated.');
    }

    /** @return array<string, mixed> */
    private function packData(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';
        // A utility pack sells message credits ("₹375 for 800 utility credits");
        // a balance pack adds ₹ to the WhatsApp balance.
        $utility = $request->input('kind') === 'utility';
        $data = $request->validate([
            'kind' => ['sometimes', 'in:balance,utility'],
            'name' => [$req, 'string', 'max:60'],
            'price' => [$req, 'numeric', 'min:1', 'max:100000'],
            'credit' => [$utility || $partial ? 'sometimes' : 'required', 'numeric', 'min:0', 'max:200000'],
            'credits' => [$utility && ! $partial ? 'required' : 'sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'tag' => ['nullable', 'string', 'max:30'],
            'isActive' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ]);
        $out = array_intersect_key($data, array_flip(['kind', 'name', 'price', 'credit', 'credits', 'tag', 'position']));
        if ($utility && ! array_key_exists('credit', $out) && ! $partial) {
            $out['credit'] = 0;
        }
        if (array_key_exists('isActive', $data)) {
            $out['is_active'] = (bool) $data['isActive'];
        }
        if (array_key_exists('tag', $out)) {
            $out['tag'] = filled($out['tag']) ? trim((string) $out['tag']) : null;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        $monthStart = $this->monthStart();
        $prices = $this->shopWallet->prices();
        $cost = ['utility' => $this->metaWallet->price('utility'), 'marketing' => $this->metaWallet->price('marketing')];

        $messages = WhatsAppMessage::query()->where('created_at', '>=', $monthStart)
            ->whereIn('purpose', WhatsAppShopWalletService::SHOP_PAID)->where('status', '!=', 'failed')
            ->selectRaw('COUNT(*) as n, SUM(shop_charge) as charged, SUM(cost) as cost')->first();
        $recharges = Payment::query()->where('purpose', WhatsAppShopWalletService::PURPOSE)->where('status', PaymentStatus::Captured)
            ->where('paid_at', '>=', $monthStart)->selectRaw('COUNT(*) as n, SUM(amount) as total')->first();
        $charged = round((float) ($messages->charged ?? 0), 2);
        $metaCost = round((float) ($messages->cost ?? 0), 2);

        return [
            'shopBilling' => $this->settings->shopBilling(),
            'prices' => $prices,
            'metaCost' => $cost,
            'margin' => [
                'utility' => round($prices['utility'] - $cost['utility'], 4),
                'marketing' => round($prices['marketing'] - $cost['marketing'], 4),
            ],
            'packs' => WhatsAppPack::query()->orderBy('position')->orderBy('price')->get()
                ->map(fn (WhatsAppPack $p) => $this->shopWallet->presentPack($p))->values(),
            'paymentsLive' => $this->shopWallet->paymentsLive(),
            'month' => [
                'recharged' => round((float) ($recharges->total ?? 0), 2),
                'recharges' => (int) ($recharges->n ?? 0),
                'messages' => (int) ($messages->n ?? 0),
                'charged' => $charged,
                'metaCost' => $metaCost,
                'profit' => round($charged - $metaCost, 2),
            ],
            'shopsBalance' => round((float) DB::table('businesses')->sum('whatsapp_balance'), 2),
            'shopsCredits' => (int) DB::table('businesses')->sum('whatsapp_credits'),
            'shopsWithBalance' => (int) DB::table('businesses')->where('whatsapp_balance', '>', 0)->count(),
        ];
    }

    private function monthStart(): CarbonInterface
    {
        return now(config('app.business_timezone'))->startOfMonth()->utc();
    }
}
