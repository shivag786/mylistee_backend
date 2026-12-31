<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Business;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Orders paid to the shop's own UPI. The money never passes through Listee, so
 * nothing here can see it: the customer only chooses to pay this way, and the
 * bill counts as paid when the shop has looked at its bank and says "Received".
 */
class UpiPaymentService
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly OrderAlertService $alerts,
        private readonly OwnerAlertService $ownerAlerts,
        private readonly AuthService $auth,
    ) {}

    /** The shop takes UPI from the order page: switched on, with an ID to pay to. */
    public function available(Business $business): bool
    {
        return (bool) $business->serviceSetting?->upi_enabled && filled($business->posSettings()->upi_id);
    }

    /**
     * The customer opens their UPI app for what is due now. The shop is told
     * once, and asked to check its bank. Asking again changes nothing.
     */
    public function ask(Order $order): Order
    {
        [$order, $new] = DB::transaction(function () use ($order): array {
            $order = $this->locked($order);
            if (! $this->isOpen($order) || $order->amountDue() <= 0 || ! $this->available($order->business)) {
                throw ValidationException::withMessages(['order' => ['This bill can not be paid by UPI here. Please pay at the shop.']]);
            }
            if ($order->upi_state === Order::UPI_WAITING) {
                return [$order, false];
            }
            $order->update($this->asked($order->amountDue()));

            return [$order, true];
        });
        // A shop that marks UPI bills paid by itself is not asked; completing the order closes the bill.
        if ($new && ! $order->business->serviceSetting?->upi_auto_paid) {
            $this->alerts->upiToCheck($order);
        }

        return $order;
    }

    /**
     * What an order carries once its customer goes off to pay [$amount]. Never
     * paid yet: they have still to open their UPI app.
     *
     * @return array<string, mixed>
     */
    public function asked(float $amount): array
    {
        return ['upi_state' => Order::UPI_WAITING, 'upi_amount' => $amount, 'upi_asked_at' => Carbon::now()];
    }

    /** The customer pays later after all: nothing to check any more. */
    public function later(Order $order): Order
    {
        return DB::transaction(function () use ($order): Order {
            $order = $this->locked($order);
            if ($order->upi_state === Order::UPI_WAITING && $this->isOpen($order)) {
                $order->update(['upi_state' => null, 'upi_amount' => 0, 'upi_asked_at' => null]);
            }

            return $order;
        });
    }

    /**
     * The shop looked at its bank. "Received" takes the money off what is due;
     * the order goes on being made and is completed as usual. An order of an
     * earlier day is over, so it closes with it. A wrong tap can be put right
     * while the order is open.
     *
     * @throws ValidationException
     */
    public function answer(Order $order, bool $received, User $actor): Order
    {
        $order = DB::transaction(function () use ($order, $received, $actor): Order {
            $order = $this->locked($order);
            $to = $received ? Order::UPI_RECEIVED : Order::UPI_MISSING;
            if ($order->upi_state === null || ! $this->isOpen($order)) {
                throw ValidationException::withMessages(['order' => ['There is no UPI payment to check on this order.']]);
            }
            if ($order->upi_state === $to) {
                return $order;
            }
            $paid = (float) $order->upi_paid;
            if ($received) {
                $paid += (float) $order->upi_amount;
            } elseif ($order->upi_state === Order::UPI_RECEIVED) {
                $paid -= (float) $order->upi_amount;
            }
            $order->update([
                'upi_state' => $to,
                'upi_paid' => max(0, round($paid, 2)),
                'upi_checked_at' => Carbon::now(),
                'upi_checked_by' => $actor->id,
            ]);
            $this->tellCustomer($order, $received);

            return $order;
        });

        if ($received && $order->status === OrderStatus::Confirmed && $order->amountDue() <= 0 && $this->isOld($order)) {
            return app(OrderService::class)->transition($order, OrderStatus::Paid, $actor, PaymentMethod::Upi);
        }

        return $order;
    }

    /**
     * Payments the shop still has to look for, and this week's count of them.
     *
     * @return array{waiting: Collection<int, Order>, old: Collection<int, Order>, today: int, week: array{checked: int, missing: int, missingAmount: float}, autoPaid: bool}
     */
    public function checks(Business $business): array
    {
        $auto = (bool) $business->serviceSetting?->upi_auto_paid;
        $waiting = $auto ? new Collection : $business->orders()
            ->whereIn('status', Order::TABLE_OPEN)
            ->where('upi_state', Order::UPI_WAITING)
            ->with(['items', 'customer:id,name,phone', 'diningTable:id,label'])
            ->oldest('upi_asked_at')
            ->limit((int) config('orders.upi.list'))
            ->get()
            ->each(fn (Order $o) => $o->setRelation('business', $business));
        [$old, $now] = $waiting->partition(fn (Order $o) => $this->isOld($o));

        $weekAgo = Carbon::now()->subWeek();
        $missing = $business->orders()->where('upi_checked_at', '>=', $weekAgo)->where('upi_state', Order::UPI_MISSING);
        [$dayStart] = $business->businessDayWindow($business->businessDateOf());

        return [
            'waiting' => $now->values(),
            'old' => $old->values(),
            'today' => $business->orders()->where('upi_checked_at', '>=', $dayStart)->count(),
            'week' => [
                'checked' => $business->orders()->where('upi_checked_at', '>=', $weekAgo)->count(),
                'missing' => (clone $missing)->count(),
                'missingAmount' => round((float) (clone $missing)->sum('upi_amount'), 2),
            ],
            'autoPaid' => $auto,
        ];
    }

    /**
     * Save where the money goes. A new UPI ID needs the owner's login PIN, and
     * the owner is told every time it changes.
     *
     * @throws ValidationException
     */
    public function saveId(Business $business, User $owner, ?string $upiId, ?string $name, ?string $pin): void
    {
        $settings = $business->posSettings();
        $upiId = filled($upiId) ? strtolower(trim((string) $upiId)) : null;
        $old = $settings->upi_id;
        if ($upiId !== $old) {
            $this->auth->confirmPin($owner, (string) $pin);
        }

        $settings->update(['upi_id' => $upiId, 'upi_name' => $name] + ($upiId === null ? ['upi_qr_on_bill' => false] : []));
        $business->unsetRelation('posSetting');
        if ($upiId === null) {
            app(ServiceSettingService::class)->for($business)->update(['upi_enabled' => false, 'upi_auto_paid' => false]);
            $business->unsetRelation('serviceSetting');
        }

        if ($upiId !== $old) {
            $this->ownerAlerts->raise(
                $business,
                'upi_changed',
                match (true) {
                    $upiId === null => 'Your UPI ID was removed',
                    $old === null => 'Your UPI ID was added',
                    default => 'Your UPI ID was changed',
                },
                ($upiId === null ? "It was {$old}." : "Customers now pay {$upiId}.").' Not you? Change your login PIN now.',
                'danger',
                actor: $owner,
            );
        }
    }

    /** Asked on an earlier business day of the shop. */
    private function isOld(Order $order): bool
    {
        return $order->upi_asked_at !== null
            && $order->business->businessDateOf($order->upi_asked_at) < $order->business->businessDateOf();
    }

    private function isOpen(Order $order): bool
    {
        return in_array($order->status, [OrderStatus::Placed, OrderStatus::Confirmed], true);
    }

    private function locked(Order $order): Order
    {
        return Order::whereKey($order->id)->lockForUpdate()->with(['business.serviceSetting', 'business.posSetting', 'customer', 'items'])->firstOrFail();
    }

    private function tellCustomer(Order $order, bool $received): void
    {
        if (! $order->customer) {
            return;
        }
        $amount = OwnerAlertService::money((float) $order->upi_amount);
        $this->notifications->notify(
            $order->customer,
            NotificationType::OrderUpdate,
            $received ? 'Payment received ✅' : 'Payment not found',
            $received
                ? "{$order->business->name} received {$amount} for order {$order->token}. Thank you!"
                : "{$order->business->name} could not find {$amount} for order {$order->token}. If it left your account, show the payment at the counter. Do not pay twice.",
            ['link' => $received ? '/orders' : "/pay/{$order->uuid}"],
        );
    }
}
