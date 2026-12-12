<?php

namespace App\Services\WhatsApp;

use App\Enums\OrderStatus;
use App\Enums\ServiceType;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Order;
use App\Models\ShopCustomer;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use Illuminate\Support\Facades\DB;

/**
 * Listee's automatic WhatsApp messages — order updates to the customer and the
 * new-order alert to the shop. Each goes out only while the admin has
 * automatic messages on and picked an approved template for it (admin →
 * WhatsApp → Auto messages); otherwise this does nothing and the app's own
 * push notifications carry on alone.
 *
 * To keep the bill small: a person who has the Listee app (and so gets a free
 * push) is skipped while "skip app users" is on, and one order never gets the
 * same update twice.
 *
 * Sending waits for the order's transaction to commit and then for the HTTP
 * response to go out, so a slow Meta never slows down placing an order.
 */
class WhatsAppEventService
{
    public function __construct(
        private readonly WhatsAppSettings $settings,
        private readonly WhatsAppSender $sender,
    ) {}

    /**
     * The approved template set for an event, or null when it's not in use.
     * Order messages also need automatic messages switched on; the login code
     * only needs WhatsApp on.
     */
    public function templateFor(string $event): ?WhatsAppTemplate
    {
        // The login code and the shop's own payment request only need WhatsApp
        // on; the automatic order updates also need automatic messages on.
        $alwaysOn = in_array($event, ['otp', 'order_payment'], true);
        if (! $this->settings->active() || (! $alwaysOn && ! $this->settings->autoMessages())) {
            return null;
        }
        $uuid = $this->settings->eventTemplate($event);
        if ($uuid === null) {
            return null;
        }

        $template = WhatsAppTemplate::query()->where('uuid', $uuid)->first();

        return $template?->isApproved() ? $template : null;
    }

    /** An order message: `order_placed_owner` goes to the shop, the rest to the customer. */
    public function order(string $event, Order $order): void
    {
        $template = $this->templateFor($event);
        if ($template === null) {
            return;
        }

        $order->loadMissing(['business.owner', 'customer:id,name,phone', 'items']);
        $business = $order->business;
        $toShop = $event === 'order_placed_owner';
        $phone = $toShop
            ? ($business?->whatsapp ?: $business?->phone ?: $business?->owner?->phone)
            : $order->customer?->phone;
        if ($business === null || blank($phone)) {
            return;
        }

        // The app already told them, for free.
        if ($this->settings->skipAppUsers() && $this->hasApp($toShop ? $business->owner : $order->customer)) {
            return;
        }

        $ref = "order:{$order->uuid}:{$event}";
        if ($this->sender->alreadySent($ref)) {
            return;
        }

        $context = WhatsAppSender::shopContext($business) + $this->orderContext($order);
        DB::afterCommit(fn () => SendWhatsAppMessage::dispatchAfterResponse($template->id, (string) $phone, $event, $context, $business->id, $ref));
    }

    /**
     * Why the shop can't send a payment request for this order right now, or
     * null when it can. Shared by the send button and the automatic send.
     */
    public function paymentBlockedReason(Order $order): ?string
    {
        $order->loadMissing(['business', 'customer:id,name,phone']);
        $business = $order->business;
        $mode = $business?->posSettings()->pay_message ?? 'off';

        return match (true) {
            $business === null => 'Order not found.',
            $mode === 'off' => 'Payment message on WhatsApp is off. Turn it on in Order settings.',
            ! in_array($order->status, [OrderStatus::Placed, OrderStatus::Confirmed], true) => 'This order is already paid or closed.',
            $order->amountDue() <= 0 => 'Nothing is due on this order.',
            $this->paymentPhone($order) === null => 'This order has no customer mobile number.',
            blank($business->posSettings()->upi_id) => 'Add your UPI ID in Billing settings first, so the customer can pay.',
            $this->templateFor('order_payment') === null => 'Payment message is not ready yet. Listee will switch it on soon.',
            default => null,
        };
    }

    /**
     * The shop taps "Send payment on WhatsApp": sent straight away so the
     * screen can say whether it went. A second tap within a minute is the
     * same message, not a new one.
     */
    public function sendPayment(Order $order): WhatsAppMessage|string
    {
        $reason = $this->paymentBlockedReason($order);
        if ($reason !== null) {
            return $reason;
        }

        return $this->sender->send(
            $this->templateFor('order_payment'),
            (string) $this->paymentPhone($order),
            'order_payment',
            $this->paymentContext($order),
            [],
            $order->business_id,
            null,
            "order:{$order->uuid}:payment:".now()->format('YmdHi'),
        );
    }

    /**
     * After a counter bill is saved unpaid with the customer's mobile, and the
     * shop chose "send by itself": one payment request per bill.
     */
    public function paymentAfterBill(Order $order): void
    {
        $order->loadMissing('business');
        if (($order->business?->posSettings()->pay_message ?? 'off') !== 'auto' || $this->paymentBlockedReason($order) !== null) {
            return;
        }
        $ref = "order:{$order->uuid}:payment";
        if ($this->sender->alreadySent($ref)) {
            return;
        }

        $template = $this->templateFor('order_payment');
        $phone = (string) $this->paymentPhone($order);
        $context = $this->paymentContext($order);
        $businessId = $order->business_id;
        DB::afterCommit(fn () => SendWhatsAppMessage::dispatchAfterResponse($template->id, $phone, 'order_payment', $context, $businessId, $ref));
    }

    /** The customer's number: their account, else the mobile typed at the counter. */
    public function paymentPhone(Order $order): ?string
    {
        return ShopCustomer::normalizePhone($order->customer?->phone ?: $order->delivery_phone);
    }

    /** @return array<string, string|null> */
    private function paymentContext(Order $order): array
    {
        $order->loadMissing(['business.owner', 'customer:id,name,phone', 'items']);
        $context = WhatsAppSender::shopContext($order->business) + $this->orderContext($order);
        $context['order_total'] = '₹'.rtrim(rtrim(number_format($order->amountDue(), 2, '.', ''), '0'), '.');
        $context['customer_name'] = $context['customer_name'] ?? (trim((string) $order->customer_label) ?: null);

        return $context;
    }

    /** Signed in to the Listee app or web with notifications on, used in the last 30 days. */
    private function hasApp(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return DB::table('device_tokens')
            ->where('user_id', $user->id)
            ->where(fn ($q) => $q->whereNull('last_used_at')->orWhere('last_used_at', '>=', now()->subDays(30)))
            ->exists();
    }

    /** @return array<string, string|null> */
    private function orderContext(Order $order): array
    {
        $type = $order->service_type instanceof ServiceType ? $order->service_type : ServiceType::tryFrom((string) $order->service_type);
        $items = (int) $order->items->sum('quantity');

        return [
            'customer_name' => trim((string) ($order->customer?->name ?? '')) ?: null,
            'order_token' => (string) $order->token,
            'order_total' => '₹'.rtrim(rtrim(number_format((float) $order->total, 2, '.', ''), '0'), '.'),
            'order_items' => $items === 1 ? '1 item' : "{$items} items",
            'order_service' => $type === ServiceType::Delivery ? 'Home delivery' : $order->serviceLabel(),
            'order_pay_id' => (string) $order->uuid,
        ];
    }
}
