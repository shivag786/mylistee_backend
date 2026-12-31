<?php

namespace App\Services\Payouts;

use App\Models\Payment;

/**
 * Where the fee on a customer's online payment goes. The shop gives one
 * percent (the payment aggregator fee, 3% by default) and gets all the rest.
 * Out of that fee come Razorpay's charge on the payment and Razorpay's charge
 * for sending the shop its money; what is left is Listee's. For the admin
 * only: shops see the one fee and their own amount.
 *
 * Razorpay's own figures are used once it reports them; until then the
 * admin's rates (plus GST) stand in.
 */
class PaymentCosts
{
    public const GST = 18.0;

    public function __construct(private readonly RouteSettings $settings) {}

    /** @return array{gateway: float, settlement: float, listee: float, estimated: bool} */
    public function of(Payment $p, float $shopGets): array
    {
        $paid = (float) $p->amount;
        $reported = $p->gateway_charge ?? $this->reportedInMeta($p);
        $gateway = $reported !== null ? (float) $reported : $this->gatewayEstimate($paid);

        // Money sent by hand has no transfer charge.
        $sent = $p->transfer_amount !== null && ! in_array($p->transfer_status, ['cancelled', 'skipped'], true);
        $settlement = $sent ? (float) ($p->transfer_charge ?? $this->transferEstimate((float) $p->transfer_amount)) : 0.0;

        return [
            'gateway' => round($gateway, 2),
            'settlement' => round($settlement, 2),
            // Below zero when a payment was refunded: Razorpay keeps its charge.
            'listee' => round($paid - min($paid, (float) $p->refunded_amount) - $shopGets - $gateway - $settlement, 2),
            'estimated' => $reported === null || ($sent && $p->transfer_charge === null),
        ];
    }

    public function gatewayEstimate(float $paid): float
    {
        return round($paid * $this->settings->gatewayRate() / 100 * (1 + self::GST / 100), 2);
    }

    public function transferEstimate(float $sent): float
    {
        return round($sent * $this->settings->transferRate() / 100 * (1 + self::GST / 100), 2);
    }

    private function reportedInMeta(Payment $p): ?float
    {
        $fee = $p->meta['payment']['fee'] ?? null;

        return $fee !== null ? round((int) $fee / 100, 2) : null;
    }
}
