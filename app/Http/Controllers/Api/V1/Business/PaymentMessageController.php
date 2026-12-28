<?php

namespace App\Http\Controllers\Api\V1\Business;

use App\Enums\OrderStatus;
use App\Http\Controllers\Api\V1\Business\Concerns\ResolvesBusiness;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Business;
use App\Models\BusinessPosSetting;
use App\Models\WhatsAppMessage;
use App\Services\OrderService;
use App\Services\RewardService;
use App\Services\ShopCustomerService;
use App\Services\WhatsApp\WhatsAppEventService;
use App\Services\WhatsApp\WhatsAppShopWalletService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The final bill and the bill on WhatsApp.
 *
 * The shop chooses (Settings → Orders & payment) whether the final bill
 * prints, and whether its bill goes on WhatsApp: off, by a button, or by
 * itself. On WhatsApp the customer gets a payment request with Pay now (the
 * shop's UPI) while money is due, or the paid bill with View bill once
 * settled — paid from the shop's WhatsApp balance.
 */
class PaymentMessageController extends Controller
{
    use ResolvesBusiness;

    public function __construct(
        private readonly WhatsAppEventService $whatsapp,
        private readonly WhatsAppShopWalletService $shopWallet,
        private readonly ShopCustomerService $customers,
        private readonly OrderService $orders,
        private readonly RewardService $rewards,
    ) {}

    /** GET /business/payment-message */
    public function show(Request $request): JsonResponse
    {
        return ApiResponse::success($this->payload($this->business($request)), 'Final bill settings.');
    }

    /** PUT /business/payment-message */
    public function update(Request $request): JsonResponse
    {
        $business = $this->business($request);
        $data = $request->validate([
            'mode' => ['sometimes', Rule::in(BusinessPosSetting::PAY_MESSAGE_MODES)],
            'billPrint' => ['sometimes', 'boolean'],
            'orderAlerts' => ['sometimes', 'boolean'],
            'customerUpdates' => ['sometimes', 'boolean'],
            // Kitchen ticket per order type; null hands it back to each device's switch.
            'kotDineIn' => ['sometimes', 'nullable', 'boolean'],
            'kotPickup' => ['sometimes', 'nullable', 'boolean'],
            'kotOnAccept' => ['sometimes', 'boolean'],
        ]);

        $changes = [];
        if (array_key_exists('mode', $data)) {
            $changes['pay_message'] = $data['mode'];
        }
        if (array_key_exists('billPrint', $data)) {
            $changes['bill_print'] = (bool) $data['billPrint'];
        }
        if (array_key_exists('kotOnAccept', $data)) {
            $changes['kot_on_accept'] = (bool) $data['kotOnAccept'];
        }
        if (array_key_exists('orderAlerts', $data)) {
            $changes['wa_order_alerts'] = (bool) $data['orderAlerts'];
        }
        if (array_key_exists('customerUpdates', $data)) {
            $changes['wa_customer_updates'] = (bool) $data['customerUpdates'];
        }
        foreach (['kotDineIn' => 'kot_dine_in', 'kotPickup' => 'kot_pickup'] as $key => $column) {
            if (array_key_exists($key, $data)) {
                $changes[$column] = $data[$key] === null ? null : (bool) $data[$key];
            }
        }
        if ($changes !== []) {
            $business->posSettings()->update($changes);
            $business->unsetRelation('posSetting');
        }

        return ApiResponse::success($this->payload($business), 'Final bill settings saved.');
    }

    /** POST /business/orders/{uuid}/payment-message — the "WhatsApp bill" button. */
    public function send(Request $request, string $uuid): JsonResponse
    {
        $order = $this->business($request)->orders()->where('uuid', $uuid)->first();
        if ($order === null) {
            return ApiResponse::error('Order not found.', status: 404);
        }

        $result = $this->whatsapp->sendBill($order);
        if (is_string($result)) {
            return ApiResponse::error($result, null, 422);
        }
        if ($result->status === 'failed') {
            return ApiResponse::error('Not sent: '.($result->error ?: 'WhatsApp did not take it.'), null, 422);
        }

        return ApiResponse::success(
            ['status' => $result->status, 'kind' => $result->purpose === 'order_payment' ? 'payment' : 'receipt', 'balance' => $this->shopWallet->balance($order->business_id)],
            "Bill #{$order->token} sent on WhatsApp.",
        );
    }

    /**
     * GET /business/orders/{uuid}/final-bill — what the final bill would do,
     * for the screen to show before it is sent: print or not, and whether the
     * WhatsApp bill can go (and if not, why: no number, low balance, off).
     */
    public function finalBillPreview(Request $request, string $uuid): JsonResponse
    {
        $business = $this->business($request);
        $order = $business->orders()->where('uuid', $uuid)->first();
        if ($order === null) {
            return ApiResponse::error('Order not found.', status: 404);
        }
        $settings = $business->posSettings();
        $mode = $settings->pay_message ?: 'off';

        return ApiResponse::success([
            'print' => (bool) ($settings->bill_print ?? true),
            'mode' => $mode,
            'whatsappBlocked' => $this->whatsapp->billBlockedReason($order),
            'shopPays' => $this->shopWallet->enabled(),
            'balance' => $this->shopWallet->balance($business),
            'price' => $this->shopWallet->price('utility'),
        ], 'Final bill preview.');
    }

    /**
     * POST /business/final-bill/customer — who the final bill is for: an old
     * customer's name for the mobile typed (null: new here), and the coupons
     * they hold at this shop, priced for this bill. A POST, so the number
     * stays out of web addresses and logs.
     */
    public function finalBillCustomer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required_without:order', 'nullable', 'string', 'max:20'],
            'order' => ['nullable', 'string', 'max:64'],
        ]);
        $business = $this->business($request);
        $order = null;
        if (filled($data['order'] ?? null)) {
            $order = $business->orders()->with(['business', 'customer:id,name,phone'])->where('uuid', $data['order'])->first();
            if ($order === null) {
                return ApiResponse::error('Order not found.', status: 404);
            }
        }
        [$customer, $phone] = $order !== null ? $this->orders->billCustomer($order, $data['phone'] ?? null) : [null, $data['phone']];

        return ApiResponse::success([
            'name' => $this->customers->knownName($business, $phone) ?? $customer?->name,
            'coupons' => $order !== null ? $this->rewards->billCoupons($order, $customer, $phone) : [],
            // The shop's own offer that comes back when a coupon is taken off.
            'billOffer' => $order !== null ? $this->rewards->billDiscount($business, (float) $order->subtotal) : 0.0,
        ], 'Customer looked up.');
    }

    /**
     * POST /business/orders/{uuid}/final-bill — the table asked for the bill
     * (or the order is done). Sends the bill on WhatsApp when the shop chose
     * "by itself", and tells the screen whether to print.
     */
    public function finalBill(Request $request, string $uuid): JsonResponse
    {
        $business = $this->business($request);
        $order = $business->orders()->where('uuid', $uuid)->first();
        if ($order === null) {
            return ApiResponse::error('Order not found.', status: 404);
        }
        if ($order->status === OrderStatus::Cancelled) {
            return ApiResponse::error('This order is cancelled.', null, 422);
        }

        $request->validate([
            'print' => ['sometimes', 'boolean'],
            'whatsapp' => ['sometimes', 'boolean'],
        ]);
        $settings = $business->posSettings();
        $mode = $settings->pay_message ?: 'off';
        // The final bill box sends its own switches; older apps leave them
        // out and get the shop's settings.
        $sendNow = $request->has('whatsapp') ? $mode !== 'off' && $request->boolean('whatsapp') : $mode === 'auto';
        $print = $request->has('print') ? $request->boolean('print') : (bool) ($settings->bill_print ?? true);
        // The table board shows the bill as handed over (printed or sent).
        $order->forceFill(['bill_printed_at' => now()])->saveQuietly();
        $whatsapp = null;
        if ($sendNow) {
            $result = $this->whatsapp->sendBill($order);
            $whatsapp = $result instanceof WhatsAppMessage
                ? ['sent' => $result->status !== 'failed', 'message' => $result->status === 'failed' ? 'WhatsApp not sent: '.($result->error ?: 'WhatsApp did not take it.') : 'Bill sent on WhatsApp.']
                : ['sent' => false, 'skipped' => true, 'message' => 'WhatsApp skipped: '.$result];
        }

        return ApiResponse::success([
            'order' => new OrderResource($order->fresh()->load(['items', 'customer:id,name,phone', 'diningTable:id,label', 'creator:id,name,role', 'creator.staffProfile:id,user_id,role', 'latestWhatsApp'])),
            'print' => $print,
            'whatsapp' => $whatsapp,
            // "By a button": the screen offers the WhatsApp bill button instead.
            'canSend' => ! $sendNow && $mode === 'button' && $this->whatsapp->billBlockedReason($order) === null,
        ], "Final bill #{$order->token}.");
    }

    /** @return array<string, mixed> */
    private function payload(Business $business): array
    {
        $settings = $business->posSettings();

        return [
            'mode' => $settings->pay_message ?: 'off',
            'billPrint' => (bool) ($settings->bill_print ?? true),
            // KOT for dine-in, and for pickup / takeaway / delivery (null: not chosen yet).
            'kotDineIn' => $settings->kot_dine_in,
            'kotPickup' => $settings->kot_pickup,
            // Print the KOT by itself when an order is accepted (off: only by a tap).
            'kotOnAccept' => (bool) ($settings->kot_on_accept ?? false),
            'upiReady' => filled($settings->upi_id),
            // Listee has the approved bill templates switched on.
            'ready' => $this->whatsapp->templateFor('order_payment') !== null || $this->whatsapp->templateFor('order_receipt') !== null,
            'paymentReady' => $this->whatsapp->templateFor('order_payment') !== null,
            'receiptReady' => $this->whatsapp->templateFor('order_receipt') !== null,
            'shopPays' => $this->shopWallet->enabled(),
            'balance' => $this->shopWallet->balance($business),
            'price' => $this->shopWallet->price('utility'),
            // Order messages on WhatsApp (paid from the balance): only for
            // categories the admin switched on.
            'orderWhatsApp' => [
                'available' => $business->whatsappOrdersAvailable(),
                'alerts' => (bool) $settings->wa_order_alerts,
                'customerUpdates' => (bool) $settings->wa_customer_updates,
                'alertsReady' => $this->whatsapp->templateFor('shop_order_alert') !== null,
                'customerReady' => $this->whatsapp->templateFor('order_update_customer') !== null,
            ],
        ];
    }
}
