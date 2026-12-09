<?php

namespace App\Services\Payouts;

use App\Models\Setting;

/**
 * Admin → Shop payouts: whether customers' online payments go straight to each
 * shop's bank through Razorpay Route, and how much of each payment Listee keeps.
 * One settings row, kept out of SettingService like WhatsAppSettings.
 */
class RouteSettings
{
    public const KEY = 'route_payouts';

    private const DEFAULTS = [
        // Off until Route is switched on for Listee's Razorpay account. While
        // off, online payments work as before (all of it lands with Listee).
        'enabled' => false,
        // Of every online payment, what stays with Listee: Razorpay's fees
        // (about 2% + 0.25% per transfer, plus GST) and Listee's share.
        'keepPercent' => 3.0,
        // Cake money waits until the cake is handed over.
        'holdCakes' => true,
    ];

    /** Bumped on every save so other instances drop their copy. */
    private static int $generation = 0;

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    private int $cachedAt = -1;

    /** @return array{enabled: bool, keepPercent: float, holdCakes: bool} */
    public function all(): array
    {
        if ($this->cache !== null && $this->cachedAt === self::$generation) {
            return $this->cache;
        }
        $row = Setting::query()->where('key', self::KEY)->value('value');
        $stored = is_array($row) && is_array($row['value'] ?? null) ? $row['value'] : [];
        $out = array_merge(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
        $this->cachedAt = self::$generation;

        return $this->cache = [
            'enabled' => (bool) $out['enabled'],
            'keepPercent' => max(0.0, min(20.0, (float) $out['keepPercent'])),
            'holdCakes' => (bool) $out['holdCakes'],
        ];
    }

    public function enabled(): bool
    {
        return $this->all()['enabled'];
    }

    public function keepPercent(): float
    {
        return $this->all()['keepPercent'];
    }

    public function holdCakes(): bool
    {
        return $this->all()['holdCakes'];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{enabled: bool, keepPercent: float, holdCakes: bool}
     */
    public function update(array $values): array
    {
        $next = array_merge($this->all(), array_intersect_key($values, self::DEFAULTS));
        Setting::updateOrCreate(['key' => self::KEY], ['value' => ['value' => $next], 'group' => 'integrations']);
        $this->cache = null;
        self::$generation++;

        return $this->all();
    }
}
