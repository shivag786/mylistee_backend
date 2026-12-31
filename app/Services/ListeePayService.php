<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Models\Business;
use App\Models\CakeOrder;
use App\Models\Order;
use App\Models\Payment;
use App\Models\TableBooking;
use App\Models\User;
use App\Services\Payouts\PaymentCosts;
use App\Services\Payouts\RouteService;
use App\Support\SimpleXlsx;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Listee Pay: what customers paid a shop online (orders, cake advances and
 * balances, table-booking advances), the fee, what the shop gets, refunds
 * and whether it has reached the shop's bank (settlement).
 *
 * A payment sent with Razorpay Route turns settled on its own when Razorpay
 * settles the shop's account ({@see RouteService::settle()}). Only payments
 * that did not go through Route are marked by the admin.
 */
class ListeePayService
{
    public const STATUSES = ['all', 'pending', 'settled', 'refunded'];

    public function __construct(private readonly PaymentCosts $costs) {}

    /** Customer payments of a shop (not the shop's own plan / AI / WhatsApp payments). @return Builder<Payment> */
    public function query(?Business $business = null): Builder
    {
        return Payment::query()
            ->when($business, fn ($q) => $q->where('business_id', $business->id))
            ->whereIn('status', [PaymentStatus::Captured->value, PaymentStatus::Refunded->value])
            ->where(fn ($q) => $q->whereNotNull('order_id')->orWhereNotNull('cake_order_id')->orWhereNotNull('table_booking_id'));
    }

    /** @param Builder<Payment> $q */
    public function filter(Builder $q, ?string $from, ?string $to, string $status): Builder
    {
        $zone = (string) config('app.business_timezone', 'Asia/Kolkata');
        if ($from) {
            $q->whereRaw('COALESCE(paid_at, created_at) >= ?', [Carbon::parse($from, $zone)->startOfDay()->utc()]);
        }
        if ($to) {
            $q->whereRaw('COALESCE(paid_at, created_at) < ?', [Carbon::parse($to, $zone)->addDay()->startOfDay()->utc()]);
        }

        return match ($status) {
            'pending' => $q->where('status', PaymentStatus::Captured->value)->whereNull('settlement_status'),
            'settled' => $q->where('settlement_status', 'settled'),
            'refunded' => $q->where(fn ($w) => $w->where('status', PaymentStatus::Refunded->value)->orWhere('refunded_amount', '>', 0)),
            default => $q,
        };
    }

    /**
     * One payment as a line. The shop sees one fee and its own amount; only the
     * admin's line ($withShop) says what Razorpay and Listee got out of the fee.
     *
     * @return array<string, mixed>
     */
    public function row(Payment $p, bool $withShop = false): array
    {
        $paid = round((float) $p->amount, 2);
        $refunded = round((float) $p->refunded_amount, 2);
        $order = $p->order_id ? $p->getRelationValue('order') : null;

        if ($order instanceof Order) {
            // The shop's share of the bill paid online, after Listee's and the gateway's cut.
            $gets = max(0.0, (float) $order->online_amount - (float) $order->platform_fee - (float) $order->gateway_fee);
            $what = 'Order #'.$order->token;
            $customer = $order->customer_label ?: $order->customer?->name;
        } else {
            $gets = max(0.0, $paid - (float) $p->fee_amount);
            $cake = $p->cake_order_id ? CakeOrder::find($p->cake_order_id, ['id', 'number', 'name']) : null;
            $booking = $p->table_booking_id ? TableBooking::find($p->table_booking_id, ['id', 'name']) : null;
            $what = $cake ? 'Cake order'.($cake->number ? ' #'.$cake->number : '') : 'Table booking advance';
            $customer = $cake?->name ?? $booking?->name;
        }
        // Sent with Route: exactly what was sent.
        $gets = round($p->transfer_amount !== null ? (float) $p->transfer_amount : $gets, 2);
        // A convenience fee the customer paid on top is not the shop's business.
        $onTop = ! $withShop && $order instanceof Order ? (float) $order->convenience_fee : 0.0;
        $fee = round(max(0.0, $paid - $onTop - $gets), 2);
        $refundedFull = $p->status === PaymentStatus::Refunded || ($refunded > 0 && $refunded >= $paid - 0.01);
        $net = round(max(0.0, $gets - min($refunded, $gets)), 2);
        $zone = (string) config('app.business_timezone', 'Asia/Kolkata');
        $at = $p->paid_at ?? $p->created_at;

        return [
            'id' => (string) $p->uuid,
            'at' => $at?->toIso8601String(),
            'time' => $at?->copy()->timezone($zone)->format('d M, h:i A'),
            'what' => $what,
            'customer' => $customer,
            'method' => $p->method ? ucfirst((string) $p->method) : null,
            'paymentRef' => $p->gateway_payment_id,
            'paid' => round($paid - $onTop, 2),
            'fee' => $fee,
            'youGet' => $net,
            'refunded' => $refunded,
            'status' => $refundedFull ? 'refunded' : ($p->settlement_status === 'settled' ? 'settled' : 'pending'),
            'settledAt' => $p->settled_at?->toIso8601String(),
            'settlementRef' => $p->settlement_ref,
            'payout' => $p->payout(),
            // Settled by Razorpay, not by hand.
            'auto' => $p->transfer_id !== null,
        ] + ($withShop ? ['shop' => $p->business?->name, 'shopId' => $p->business?->uuid, 'costs' => $this->costs->of($p, $net)] : []);
    }

    /** @return Collection<int, Payment> */
    public function load(Builder $q): Collection
    {
        return $q->with(['order:id,token,customer_id,customer_label,online_amount,convenience_fee,platform_fee,gateway_fee', 'order.customer:id,name'])
            ->orderByRaw('COALESCE(paid_at, created_at) DESC')->get();
    }

    /**
     * The four boxes: today, this week, this month (paid and what the shop
     * gets), and what is still to reach the bank vs already there.
     *
     * @return array<string, mixed>
     */
    public function summary(Business $business): array
    {
        $zone = (string) config('app.business_timezone', 'Asia/Kolkata');
        $now = now()->timezone($zone);
        $rows = $this->load($this->query($business)->whereRaw('COALESCE(paid_at, created_at) >= ?', [$now->copy()->startOfMonth()->subWeek()->utc()]))
            ->map(fn (Payment $p) => $this->row($p));
        $since = fn (Carbon $start) => $rows->filter(fn ($r) => $r['at'] && Carbon::parse($r['at'])->gte($start));
        $box = fn (Collection $c) => ['paid' => round((float) $c->sum('paid'), 2), 'youGet' => round((float) $c->sum('youGet'), 2), 'count' => $c->count()];

        // Pending is over all time: anything captured and not yet settled.
        $pending = $this->load($this->query($business)->where('status', PaymentStatus::Captured->value)->whereNull('settlement_status'))
            ->map(fn (Payment $p) => $this->row($p))->where('status', 'pending');

        return [
            'today' => $box($since($now->copy()->startOfDay())),
            'week' => $box($since($now->copy()->startOfWeek())),
            'month' => $box($since($now->copy()->startOfMonth())),
            'pending' => ['amount' => round((float) $pending->sum('youGet'), 2), 'count' => $pending->count()],
            'settledMonth' => $box($since($now->copy()->startOfMonth())->where('status', 'settled')),
        ];
    }

    /**
     * Admin: mark payments settled (in the shop's bank) or back to pending.
     * Not those sent with Route: Razorpay says when they settle.
     *
     * @param  list<string>  $uuids
     */
    public function settle(array $uuids, bool $settled, ?string $reference, User $admin): int
    {
        $q = $this->query()->whereIn('uuid', $uuids)->where('status', PaymentStatus::Captured->value)->whereNull('transfer_id');

        return $settled
            ? $q->update(['settlement_status' => 'settled', 'settled_at' => now(), 'settlement_ref' => $reference ?: null, 'settled_by' => $admin->id])
            : $q->update(['settlement_status' => null, 'settled_at' => null, 'settlement_ref' => null, 'settled_by' => null]);
    }

    /** @param list<array<string, mixed>> $rows */
    public function xlsx(Business $business, array $rows, string $period): string
    {
        $labels = ['pending' => 'Coming to bank', 'settled' => 'In bank', 'refunded' => 'Refunded'];
        $sheet = [['Date & time', 'For', 'Customer', 'Method', 'Customer paid', 'Payment aggregator fee', 'You get', 'Refunded', 'Status', 'Settled on', 'Bank ref (UTR)', 'Payment ID']];
        foreach ($rows as $r) {
            $sheet[] = [
                $r['time'], $r['what'], $r['customer'], $r['method'], (float) $r['paid'], (float) $r['fee'], (float) $r['youGet'], (float) $r['refunded'],
                $labels[$r['status']] ?? $r['status'], $r['settledAt'] ? Carbon::parse($r['settledAt'])->format('d M Y') : '', $r['settlementRef'], $r['paymentRef'],
            ];
        }
        $sheet[] = ['=Total', count($rows).' payments', '', '', (float) array_sum(array_column($rows, 'paid')), (float) array_sum(array_column($rows, 'fee')), (float) array_sum(array_column($rows, 'youGet')), (float) array_sum(array_column($rows, 'refunded')), '', '', '', ''];

        $xlsx = new SimpleXlsx;
        $xlsx->sheet('Listee Pay', [['Listee Pay', $business->name], ['Period', $period], ['', '']], [22, 30]);
        $xlsx->sheet('Payments', $sheet, [16, 22, 20, 10, 13, 22, 12, 11, 15, 12, 20, 22]);

        return $xlsx->render();
    }
}
