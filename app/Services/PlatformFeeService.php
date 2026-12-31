<?php

namespace App\Services;

use App\Services\Payouts\RouteSettings;

/**
 * What comes out of a shop's order, borne by the shop — the customer pays the
 * same price online or in cash. Shops pay Listee by subscription, so there is
 * no per-order platform fee; only the payment gateway's fee (admin-set,
 * default 2%) on the part paid online. Cash orders cost the shop nothing.
 * While Razorpay Route sends shops their money, it is Listee's percent set
 * there instead. Razorpay's own charges come out of that fee, never on top.
 * Recorded on each order, so it can be settled.
 */
class PlatformFeeService
{
    public function __construct(
        private readonly SettingService $settings,
        private readonly RouteSettings $route,
    ) {}

    /** Always 0 — the subscription replaces a cut of each order. */
    public function platformPercent(): float
    {
        return 0.0;
    }

    public function gatewayPercent(): float
    {
        return max(0.0, (float) $this->settings->get('razorpayFeePercent', 2.0));
    }

    /** All that comes off an online payment, in percent. */
    public function onlinePercent(): float
    {
        return $this->route->enabled() ? $this->route->keepPercent() : $this->gatewayPercent();
    }

    /**
     * @return array{platform: float, gateway: float, vendor: float}
     */
    public function split(float $total, float $onlineAmount): array
    {
        $platform = round($total * $this->platformPercent() / 100, 2);
        $gateway = round($onlineAmount * $this->onlinePercent() / 100, 2);

        return [
            'platform' => $platform,
            'gateway' => $gateway,
            'vendor' => round(max(0.0, $total - $platform - $gateway), 2),
        ];
    }
}
