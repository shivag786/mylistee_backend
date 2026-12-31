<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Enums\ServiceType;
use App\Models\Order;
use App\Models\User;
use App\Services\WhatsApp\OrderWhatsAppService;
use App\Services\WhatsApp\WhatsAppEventService;
use Illuminate\Support\Facades\DB;

/**
 * Tells a shop it has a new order: an in-app notification plus an FCM push to
 * every device the owner has switched alerts on for.
 *
 * One place for both ways an order arrives (placed for cash, or once its
 * online payment lands), so the alert always reads the same. The push goes out
 * after the order's transaction commits — never for an order that rolled back,
 * and never holding the transaction open while Firebase answers.
 */
class OrderAlertService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly WhatsAppEventService $whatsapp,
        private readonly OrderWhatsAppService $orderWhatsApp,
        private readonly OrderSoundService $sounds,
    ) {}

    /** @param  string|null  $paymentLine  e.g. "₹200 paid online in full." */
    public function newOrder(Order $order, ?string $paymentLine = null): void
    {
        // WhatsApp both ways, when the admin set templates for them.
        // The shop's own paid alert (category + shop switch) replaces Listee's.
        if (! $this->orderWhatsApp->newOrder($order)) {
            $this->whatsapp->order('order_placed_owner', $order);
        }
        $this->whatsapp->order('order_placed', $order);

        $order->loadMissing(['business.owner', 'customer:id,name', 'items', 'diningTable']);
        $owner = $order->business?->owner;
        if ($owner === null) {
            return;
        }

        // The owner, and staff who take or make orders (their phones ring too).
        $people = [$owner];
        foreach ($order->business->staff()->where('active', true)->with('user')->get() as $staff) {
            if ($staff->user && ($staff->allows('take_orders') || $staff->allows('settle_bills') || $staff->allows('kitchen'))) {
                $people[] = $staff->user;
            }
        }

        DB::afterCommit(function () use ($people, $order, $paymentLine): void {
            foreach ($people as $person) {
                $this->send($person, $order, $paymentLine);
            }
        });
    }

    /**
     * The customer added more to an order the shop already has: the same
     * people hear it, so the kitchen makes the extra and its ticket prints.
     */
    public function itemsAdded(Order $order, float $added): void
    {
        $order->loadMissing(['business.owner', 'customer:id,name', 'diningTable']);
        $owner = $order->business?->owner;
        if ($owner === null) {
            return;
        }
        $people = [$owner];
        foreach ($order->business->staff()->where('active', true)->with('user')->get() as $staff) {
            if ($staff->user && ($staff->allows('take_orders') || $staff->allows('kitchen'))) {
                $people[] = $staff->user;
            }
        }
        $what = collect($order->kitchen_changes ?? [])
            ->filter(fn ($c) => (int) $c['quantity'] > 0)
            ->map(fn ($c) => "{$c['quantity']}× {$c['name']}")
            ->join(', ');
        $where = $order->diningTable ? "Table {$order->tableName()}" : $order->serviceLabel();
        $body = trim(($what !== '' ? $what : 'More items').' · '.$where.' · +₹'.rtrim(rtrim(number_format($added, 2, '.', ''), '0'), '.').' to collect');

        DB::afterCommit(function () use ($people, $order, $body): void {
            foreach ($people as $person) {
                $this->notifications->notify(
                    $person,
                    NotificationType::OrderPlaced,
                    "➕ Added to order {$order->token}".($order->serial ? " · No. {$order->serial}" : ''),
                    $body,
                    [
                        'link' => '/business/orders',
                        'tag' => "order-add-{$order->uuid}",
                        'urgent' => '1',
                        'ring' => $this->sounds->ring(),
                        'orderId' => (string) $order->uuid,
                    ],
                );
            }
        });
    }

    /** The customer is paying the shop's UPI now: look at the bank. */
    public function upiToCheck(Order $order): void
    {
        $order->loadMissing(['business.owner', 'customer:id,name']);
        $owner = $order->business?->owner;
        if ($owner === null) {
            return;
        }
        $people = [$owner];
        foreach ($order->business->staff()->where('active', true)->with('user')->get() as $staff) {
            if ($staff->user && $staff->allows('settle_bills')) {
                $people[] = $staff->user;
            }
        }
        $amount = OwnerAlertService::money((float) $order->upi_amount);
        $who = trim((string) ($order->customer?->name ?? $order->customer_label));

        DB::afterCommit(function () use ($people, $order, $amount, $who): void {
            foreach ($people as $person) {
                $this->notifications->notify(
                    $person,
                    NotificationType::OrderUpdate,
                    "Check your bank: {$amount} by UPI",
                    "Order {$order->token}".($who !== '' ? " · {$who}" : '').'. Tap Received when the money is there.',
                    ['link' => '/business/orders', 'tag' => "order-upi-{$order->uuid}", 'orderId' => (string) $order->uuid],
                );
            }
        });
    }

    /** A sample alert, so an owner can check this phone rings. */
    public function test(User $owner): void
    {
        $this->notifications->notify(
            $owner,
            NotificationType::System,
            '🔔 Order alerts are on',
            'This is how a new order will reach this phone.',
            ['link' => '/business/orders', 'tag' => 'order-test', 'urgent' => '1', 'ring' => $this->sounds->ring()],
        );
    }

    private function send(User $owner, Order $order, ?string $paymentLine): void
    {
        $type = $order->service_type instanceof ServiceType ? $order->service_type : ServiceType::tryFrom((string) $order->service_type);
        $items = (int) $order->items->sum('quantity');
        $customer = trim((string) $order->customer?->name);

        // "Home delivery · ₹340 · 3 items · Priya"
        $summary = implode(' · ', array_filter([
            $type === ServiceType::Delivery ? 'Home delivery' : ($order->diningTable ? "Table {$order->tableName()}" : $order->serviceLabel()),
            '₹'.rtrim(rtrim(number_format((float) $order->total, 2, '.', ''), '0'), '.'),
            $items === 1 ? '1 item' : "{$items} items",
            $customer !== '' ? $customer : null,
        ]));

        $this->notifications->notify(
            $owner,
            NotificationType::OrderPlaced,
            "🛎️ New order {$order->token}".($order->serial ? " · No. {$order->serial}" : ''),
            $paymentLine ? "{$summary}\n{$paymentLine}" : $summary,
            [
                'link' => '/business/orders',
                // One notification per order: a later push for it replaces this one.
                'tag' => "order-{$order->uuid}",
                // Stays on screen and vibrates until the owner acts on it.
                'urgent' => '1',
                // Which sound a closed vendor app rings with.
                'ring' => $this->sounds->ring(),
                'orderId' => (string) $order->uuid,
            ],
        );
    }
}
