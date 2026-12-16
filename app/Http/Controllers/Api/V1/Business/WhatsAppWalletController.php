<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Business\VerifyPaymentRequest;
use App\Models\Order;
use App\Models\ShopCustomer;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppPack;
use App\Services\WhatsApp\WhatsAppEventService;
use App\Services\WhatsApp\WhatsAppSender;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\WhatsAppShopWalletService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * The shop's WhatsApp balance (web panel + vendor app). Owner only — staff
 * never reach these routes (config/staff_permissions.php).
 *
 *   GET  /business/whatsapp/wallet            balance, prices, packs, history
 *   POST /business/whatsapp/wallet/checkout   {packId} → Razorpay Checkout options (+ payUrl for the app)
 *   POST /business/whatsapp/wallet/verify     Checkout's signed response
 *   POST /business/whatsapp/test              a ₹1 test bill to the owner's own mobile
 *   GET  /business/whatsapp/messages          every message the shop paid for, with how far it got
 */
class WhatsAppWalletController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly WhatsAppShopWalletService $wallet,
        private readonly WhatsAppEventService $events,
        private readonly WhatsAppSettings $settings,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $business->loadMissing('owner');
        $prices = $this->wallet->prices();
        $settings = $business->posSettings();
        $phone = ShopCustomer::normalizePhone($business->owner?->phone ?: $request->user()->phone ?: $business->phone);

        return ApiResponse::success([
            'active' => $this->settings->active(),
            'shopPays' => $this->wallet->enabled(),
            'balance' => $this->wallet->balance($business),
            'credits' => $this->wallet->credits($business),
            'prices' => $prices,
            'messagesLeft' => [
                'utility' => $this->wallet->messagesLeft($business, 'utility'),
                'marketing' => $this->wallet->messagesLeft($business, 'marketing'),
            ],
            'packs' => $this->wallet->packsForSale(),
            'paymentsLive' => $this->wallet->paymentsLive(),
            'testPhone' => $phone,
            'bill' => [
                'mode' => $settings->pay_message ?: 'off',
                'billPrint' => (bool) ($settings->bill_print ?? true),
                'upiReady' => filled($settings->upi_id),
                'ready' => $this->events->templateFor('order_payment') !== null || $this->events->templateFor('order_receipt') !== null,
            ],
            'month' => $this->wallet->month($business),
            'entries' => $this->wallet->entries($business),
        ], 'WhatsApp balance.');
    }

    public function checkout(Request $request): JsonResponse
    {
        $data = $request->validate(['packId' => ['required', 'string', 'max:64']]);
        $business = $this->business($request);
        $pack = WhatsAppPack::query()->where('uuid', $data['packId'])->first();
        if ($pack === null) {
            return ApiResponse::error('Recharge pack not found.', status: 404);
        }

        try {
            return ApiResponse::success($this->wallet->checkout($business, $pack, $request->user()), 'Checkout ready.');
        } catch (RuntimeException $e) {
            return ApiResponse::error($e->getMessage(), status: 503);
        }
    }

    public function verify(VerifyPaymentRequest $request): JsonResponse
    {
        $business = $this->business($request);
        $payment = $this->wallet->findPayment($business, (string) $request->validated('razorpayOrderId'));
        if ($payment === null) {
            return ApiResponse::error('Payment not found.', status: 404);
        }
        $result = $this->wallet->verify(
            $payment,
            (string) $request->validated('razorpayOrderId'),
            (string) $request->validated('razorpayPaymentId'),
            (string) $request->validated('razorpaySignature'),
        );

        return ApiResponse::success($result, match (true) {
            $result['creditsAdded'] > 0 => $result['creditsAdded'].' WhatsApp credits added.',
            $result['credited'] > 0 => '₹'.WhatsAppShopWalletService::money($result['credited']).' added to your WhatsApp balance.',
            default => 'Already added.',
        });
    }

    public function test(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $result = $this->events->sendTest($business, $request->user());
        if (is_string($result)) {
            return ApiResponse::error($result, null, 422);
        }
        if ($result->status === 'failed') {
            return ApiResponse::error('Not sent: '.($result->error ?: 'WhatsApp did not take it.'), null, 422);
        }

        return ApiResponse::success([
            'status' => $result->status,
            'balance' => $this->wallet->balance($business),
        ], 'Test message sent to '.$result->phone.'. Check your WhatsApp.');
    }

    public function messages(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $status = (string) $request->query('status', '');
        $page = WhatsAppMessage::query()
            ->where('business_id', $business->id)
            ->whereIn('purpose', WhatsAppShopWalletService::SHOP_PAID)
            ->when($status === 'failed', fn ($q) => $q->where('status', 'failed'))
            ->when($status === 'sent', fn ($q) => $q->whereIn('status', ['sent', 'delivered', 'read']))
            ->latest('id')
            ->paginate(min(50, max(10, (int) $request->integer('perPage', 20))));

        $orders = Order::query()->whereIn('id', collect($page->items())->pluck('order_id')->filter()->unique())
            ->pluck('token', 'id');
        $names = ShopCustomer::query()->where('business_id', $business->id)
            ->whereIn('phone', collect($page->items())->pluck('phone')->unique())
            ->pluck('name', 'phone');

        return ApiResponse::success(collect($page->items())->map(fn (WhatsAppMessage $m) => [
            'id' => $m->uuid,
            'phone' => $m->phone,
            'name' => $names[$m->phone] ?? null,
            'purpose' => $m->purpose,
            'label' => WhatsAppSender::purposeLabel($m->purpose),
            'status' => $m->status,
            'error' => $m->status === 'failed' ? $m->error : null,
            'charge' => (float) $m->shop_charge,
            'credits' => (int) $m->shop_credits,
            'orderToken' => $m->order_id ? ($orders[$m->order_id] ?? null) : null,
            'at' => $m->created_at?->toIso8601String(),
        ])->values(), 'WhatsApp messages.', meta: [
            'currentPage' => $page->currentPage(),
            'lastPage' => $page->lastPage(),
            'total' => $page->total(),
        ]);
    }
}
