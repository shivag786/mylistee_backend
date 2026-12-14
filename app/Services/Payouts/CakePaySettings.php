<?php

namespace App\Services\Payouts;

use App\Models\Setting;

/**
 * Admin → Listee Pay fee for cake payments (advance and balance paid online):
 * a percent of what is paid, plus GST on that fee, and who bears it — the shop
 * (the customer pays the price, the shop gets the price minus the fee) or the
 * customer (the fee is added on top, the shop gets the full price).
 * One settings row, kept out of SettingService like RouteSettings.
 */
class CakePaySettings
{
    public const KEY = 'cake_pay';

    public const PAYERS = ['shop', 'customer'];

    private const DEFAULTS = [
        'payer' => 'shop',
        'percent' => 3.0,
        'gstPercent' => 18.0,
    ];

    /** @return array{payer: string, percent: float, gstPercent: float} */
    public function all(): array
    {
        $row = Setting::query()->where('key', self::KEY)->value('value');
        $stored = is_array($row) && is_array($row['value'] ?? null) ? $row['value'] : [];
        $out = array_merge(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));

        return [
            'payer' => in_array($out['payer'], self::PAYERS, true) ? $out['payer'] : 'shop',
            'percent' => max(0.0, min(10.0, (float) $out['percent'])),
            'gstPercent' => max(0.0, min(28.0, (float) $out['gstPercent'])),
        ];
    }

    /** @param  array<string, mixed>  $data */
    public function save(array $data): array
    {
        $value = array_merge($this->all(), array_intersect_key($data, self::DEFAULTS));
        Setting::updateOrCreate(['key' => self::KEY], ['value' => ['value' => $value], 'group' => 'integrations']);

        return $this->all();
    }

    /**
     * What happens to an online payment of $amount (the shop's part):
     * the fee, its GST, what the customer pays and what the shop gets.
     *
     * @return array{amount: float, fee: float, gst: float, feeTotal: float, customerPays: float, shopGets: float, payer: string, percent: float, gstPercent: float}
     */
    public function split(float $amount): array
    {
        $s = $this->all();
        $amount = round(max(0, $amount), 2);
        $fee = round($amount * $s['percent'] / 100, 2);
        $gst = round($fee * $s['gstPercent'] / 100, 2);
        $total = round($fee + $gst, 2);
        $customer = $s['payer'] === 'customer';

        return [
            'amount' => $amount,
            'fee' => $fee,
            'gst' => $gst,
            'feeTotal' => $total,
            'customerPays' => $customer ? round($amount + $total, 2) : $amount,
            'shopGets' => $customer ? $amount : round($amount - $total, 2),
            'payer' => $s['payer'],
            'percent' => $s['percent'],
            'gstPercent' => $s['gstPercent'],
        ];
    }
}
