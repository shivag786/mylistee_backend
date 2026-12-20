<?php

namespace App\Services\WhatsApp;

use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\CakeOrder;
use App\Models\Order;
use App\Models\ShopCustomer;
use App\Services\CakeOrderService;
use Illuminate\Support\Facades\DB;

/**
 * Order messages the SHOP pays for from its WhatsApp balance:
 *  - to the shop: a new online order (app or website), and every step of a
 *    cake order the customer takes (new, edited, price agreed, paid, cancelled,
 *    photo liked or change asked);
 *  - to the customer: every step of their cake order.
 *
 * Each needs: WhatsApp on, the approved template set for the event, the
 * admin's "WhatsApp orders" switch on the shop's category, and the shop's own
 * switch (Settings → WhatsApp). A shop with no balance simply gets no message
 * (the app's push still goes); the failed try shows in its message list.
 *
 * Sending happens after the response, so it never slows down the order.
 */
class OrderWhatsAppService
{
    public function __construct(
        private readonly WhatsAppEventService $events,
        private readonly WhatsAppSender $sender,
    ) {}

    /** A customer placed an order from the app or website: ring the shop on WhatsApp. True when it is on its way. */
    public function newOrder(Order $order): bool
    {
        if ($order->source === 'counter') {
            return false;
        }
        $order->loadMissing(['business.owner', 'business.category', 'customer:id,name,phone', 'items']);
        $business = $order->business;
        if ($business === null || ! $this->shopOn($business)) {
            return false;
        }

        return $this->toShop($business, 'shop_order_alert', 'you have a new order. Open it to accept.', [
            'order_token' => (string) $order->token,
            'customer_name' => $this->clean($order->customer?->name ?: 'Customer'),
            'order_details' => $this->clean(WhatsAppEventService::itemList($order) ?: 'Order'),
            'order_when' => $this->clean(($order->created_at?->timezone($this->tz())->format('D j M, g:i A') ?? 'Now').' · '.$order->serviceLabel()),
            'order_total' => '₹'.$this->amount((float) $order->total),
            'shop_order_link' => 'order-'.$order->uuid,
        ], "order:{$order->uuid}:shop_alert");
    }

    /** A cake order step the shop should hear about. */
    public function cakeToShop(CakeOrder $order, string $step, string $line, bool $always = false): void
    {
        $order->loadMissing(['business.owner', 'business.category']);
        $business = $order->business;
        // $always: a payment — sent even with the shop's alert switch off.
        if ($business === null || ! $business->customCakesAvailable()
            || ! ($always ? $business->whatsappOrdersAvailable() : $this->shopOn($business))) {
            return;
        }
        $this->toShop($business, 'shop_order_alert', $line, $this->cakeContext($order) + [
            'shop_order_link' => 'cake-'.$order->uuid,
        ], 'cake:'.$order->uuid.':shop:'.$step.':'.now()->format('YmdHis'));
    }

    /** A cake order step the customer should hear about. */
    public function cakeToCustomer(CakeOrder $order, string $step, string $line, bool $always = false): void
    {
        $order->loadMissing(['business.owner', 'business.category', 'customer:id,name,phone']);
        $business = $order->business;
        // $always: a payment — the customer gets the order details even with updates off.
        if ($business === null || ! $business->customCakesAvailable() || ! $business->whatsappOrdersAvailable()
            || (! $always && ! $business->posSettings()->wa_customer_updates)) {
            return;
        }
        $phone = ShopCustomer::normalizePhone($order->phone ?: $order->customer?->phone);
        $template = $this->events->templateFor('order_update_customer');
        if ($phone === null || $template === null) {
            return;
        }
        $context = WhatsAppSender::shopContext($business) + $this->cakeContext($order) + [
            'status_line' => $this->clean($line),
            'customer_order_link' => (string) $order->uuid,
        ];
        $context['shop_phone'] = $context['shop_phone'] ?: ($business->owner?->phone ?? '');
        $ref = 'cake:'.$order->uuid.':customer:'.$step.':'.now()->format('YmdHis');
        $businessId = $business->id;
        $templateId = $template->id;
        DB::afterCommit(fn () => SendWhatsAppMessage::dispatchAfterResponse($templateId, $phone, 'order_update_customer', $context, $businessId, $ref));
    }

    /** The admin's category switch and the shop's own "order alerts on WhatsApp" switch. */
    public function shopOn(Business $business): bool
    {
        return $business->whatsappOrdersAvailable() && (bool) $business->posSettings()->wa_order_alerts;
    }

    /** The number the shop gets alerts on: its WhatsApp, else its phone, else the owner's mobile. */
    public function shopPhone(Business $business): ?string
    {
        $business->loadMissing('owner');

        return ShopCustomer::normalizePhone($business->whatsapp ?: $business->phone ?: $business->owner?->phone);
    }

    /** @param  array<string, string|null>  $context */
    private function toShop(Business $business, string $event, string $line, array $context, string $ref): bool
    {
        $template = $this->events->templateFor($event);
        $phone = $this->shopPhone($business);
        if ($template === null || $phone === null || $this->sender->alreadySent($ref)) {
            return false;
        }
        $context = WhatsAppSender::shopContext($business) + $context + ['status_line' => $this->clean($line)];
        $context['status_line'] = $this->clean($line);
        $businessId = $business->id;
        $templateId = $template->id;
        DB::afterCommit(fn () => SendWhatsAppMessage::dispatchAfterResponse($templateId, $phone, $event, $context, $businessId, $ref));

        return true;
    }

    /** @return array<string, string> */
    private function cakeContext(CakeOrder $o): array
    {
        $bits = array_filter([
            $o->design_name ?: ($o->kind === 'quick' ? 'Cake from photo / note' : 'Custom cake'),
            $o->flavour,
            $o->weight ? \App\Models\BusinessCakeSetting::weightLabel((float) $o->weight) : null,
            $o->eggless ? 'eggless' : null,
            $o->message ? 'message: "'.$o->message.'"' : null,
        ]);
        $service = app(CakeOrderService::class);
        $price = $o->price ?? $o->estimate;

        return [
            'customer_name' => $this->clean($o->name ?: 'Customer'),
            'order_token' => $o->code(),
            'order_details' => $this->clean(implode(', ', $bits)),
            'order_when' => $this->clean($service->when($o).' · '.($o->fulfilment === 'pickup' ? 'pickup' : 'delivery')),
            'order_total' => $price > 0 ? '₹'.$this->amount((float) $o->total()) : 'price to be set',
        ];
    }

    /** Meta refuses new lines, tabs and long runs of spaces inside a variable. */
    private function clean(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_substr($text !== '' ? $text : '-', 0, 300);
    }

    private function amount(float $n): string
    {
        return number_format($n, $n == floor($n) ? 0 : 2);
    }

    private function tz(): string
    {
        return (string) config('app.business_timezone', 'Asia/Kolkata');
    }
}
