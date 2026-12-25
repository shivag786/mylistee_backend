<?php

namespace App\Services\WhatsApp;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * The Meta WhatsApp Cloud API connection, which template each automatic
 * message uses, and the money rules (admin → WhatsApp). One settings row; the
 * access token and app secret are stored encrypted and never leave the server
 * — the admin screen only learns whether one is saved. A value left empty here
 * falls back to config/whatsapp.php (.env).
 *
 * Kept out of SettingService on purpose, like VendorAppThemeService.
 */
class WhatsAppSettings
{
    public const KEY = 'whatsapp';

    /**
     * Messages Listee sends by itself, and to whom. Each one goes out only
     * while automatic messages are on and the admin picked an approved
     * template for it.
     */
    public const EVENTS = [
        'otp' => ['label' => 'Login code (forgot PIN)', 'to' => 'customer', 'hint' => 'Authentication template with a one-time code'],
        'order_placed_owner' => ['label' => 'New order — to the shop', 'to' => 'shop', 'hint' => 'Rings the shop on WhatsApp too'],
        'order_placed' => ['label' => 'Order placed — to the customer', 'to' => 'customer', 'hint' => 'Order confirmation'],
        'order_accepted' => ['label' => 'Order accepted', 'to' => 'customer', 'hint' => 'The shop took the order'],
        'order_ready' => ['label' => 'Order ready', 'to' => 'customer', 'hint' => 'Ready to collect / on its way'],
        'order_completed' => ['label' => 'Order completed', 'to' => 'customer', 'hint' => 'Thank-you after the order'],
        'order_cancelled' => ['label' => 'Order cancelled', 'to' => 'customer', 'hint' => 'The order was cancelled'],
        'order_payment' => ['label' => 'Payment request — to the customer', 'to' => 'customer', 'hint' => 'Bill amount with a Pay now button (shop pays from its WhatsApp balance)'],
        'order_receipt' => ['label' => 'Paid bill — to the customer', 'to' => 'customer', 'hint' => 'Thank-you with the paid bill and a View bill button (shop pays from its WhatsApp balance)'],
        'next_visit_offer' => ['label' => 'Paid bill + next-visit offer — to the customer', 'to' => 'customer', 'hint' => 'After a POS bill: the paid bill with a one-time code for the next visit. Only shops that switch it on; shop pays from its WhatsApp credits'],
        'shop_order_alert' => ['label' => 'Order alert — to the shop (shop pays)', 'to' => 'shop', 'hint' => 'New online order and every cake step, with a View order button. Only for categories with "WhatsApp orders" on, and shops that keep it on'],
        'order_update_customer' => ['label' => 'Cake order update — to the customer (shop pays)', 'to' => 'customer', 'hint' => 'Every step of a cake order, with a View details button. Same category and shop switches'],
        'game_won' => ['label' => 'Game won, play again — to the customer (shop pays)', 'to' => 'customer', 'hint' => 'What the customer won in a shop\'s game, with a Play again button to that shop. Only games started with the WhatsApp switch on'],
    ];

    /** What a shop pays per message by default (₹, GST included) until the admin sets prices. */
    public const SHOP_PRICE_DEFAULTS = ['utility' => 0.25, 'marketing' => 1.50];

    /** Meta's billing categories the wallet keeps a rate for. */
    public const CATEGORIES = ['marketing', 'utility', 'authentication'];

    private const SECRETS = ['token', 'appSecret'];

    private const DEFAULTS = [
        'enabled' => false,
        // Order updates and the shop's new-order alert. Off until the admin
        // switches them on; login codes, shop offers and tests don't depend on it.
        'autoMessages' => false,
        'countryCode' => '+91',
        'token' => '',
        'appSecret' => '',
        'verifyToken' => '',
        'phoneNumberId' => '',
        'wabaId' => '',
        'appId' => '',
        'events' => [],
        // Money rules — see WhatsAppWalletService.
        'rates' => [],
        'gstPercent' => null,
        'minBalance' => 20,
        'lowBalanceAlert' => 100,
        'dailyLimit' => 300,
        'shopDailyLimit' => 50,
        'skipAppUsers' => true,
        // Shops pay for their own bill messages and offers from a WhatsApp
        // balance (WhatsAppShopWalletService). Off = Listee pays, as before.
        'shopBilling' => true,
        'shopPrices' => [],
    ];

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    /** Bumped on every save, so each instance in this process sees it at once. */
    private static int $generation = 0;

    private int $cachedAt = -1;

    /** @return array<string, mixed> with secrets decrypted — server use only */
    public function all(): array
    {
        if ($this->cache !== null && $this->cachedAt === self::$generation) {
            return $this->cache;
        }

        $row = Setting::query()->where('key', self::KEY)->value('value');
        $stored = is_array($row) && is_array($row['value'] ?? null) ? $row['value'] : [];
        $out = array_merge(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
        foreach (self::SECRETS as $key) {
            $out[$key] = $this->decrypt($out[$key]);
        }
        $out['events'] = is_array($out['events']) ? $out['events'] : [];
        $out['rates'] = $this->cleanRates(is_array($out['rates']) ? $out['rates'] : []);
        $out['shopPrices'] = $this->cleanShopPrices(is_array($out['shopPrices']) ? $out['shopPrices'] : []);
        $out['gstPercent'] = is_numeric($out['gstPercent']) ? (float) $out['gstPercent'] : (float) config('whatsapp.gst_percent', 18);
        $this->cachedAt = self::$generation;

        return $this->cache = $out;
    }

    /**
     * Safe for the admin screen: secrets replaced by whether one is saved.
     *
     * @return array<string, mixed>
     */
    public function masked(): array
    {
        $all = $this->all();

        return [
            'enabled' => (bool) $all['enabled'],
            'autoMessages' => (bool) $all['autoMessages'],
            'tokenSet' => filled($this->token()),
            'appSecretSet' => filled($this->appSecret()),
            'verifyToken' => $this->verifyToken(),
            'phoneNumberId' => $this->phoneNumberId(),
            'wabaId' => $this->wabaId(),
            'appId' => $this->appId(),
            'countryCode' => $all['countryCode'],
            'events' => (object) $all['events'],
            'rates' => $all['rates'],
            'gstPercent' => $all['gstPercent'],
            'minBalance' => (float) $all['minBalance'],
            'lowBalanceAlert' => (float) $all['lowBalanceAlert'],
            'dailyLimit' => (int) $all['dailyLimit'],
            'shopDailyLimit' => (int) $all['shopDailyLimit'],
            'skipAppUsers' => (bool) $all['skipAppUsers'],
            'shopBilling' => (bool) $all['shopBilling'],
            'shopPrices' => $all['shopPrices'],
        ];
    }

    /** Connected and switched on: messages may go out. */
    public function active(): bool
    {
        return (bool) $this->all()['enabled'] && $this->configured();
    }

    /** A token and a number to send from. */
    public function configured(): bool
    {
        return filled($this->token()) && filled($this->phoneNumberId());
    }

    /** Order updates and the shop alert may go out. */
    public function autoMessages(): bool
    {
        return $this->active() && (bool) $this->all()['autoMessages'];
    }

    public function token(): string
    {
        return $this->value('token', 'whatsapp.token');
    }

    public function appSecret(): string
    {
        return $this->value('appSecret', 'whatsapp.app_secret');
    }

    public function phoneNumberId(): string
    {
        return $this->value('phoneNumberId', 'whatsapp.phone_number_id');
    }

    public function wabaId(): string
    {
        return $this->value('wabaId', 'whatsapp.waba_id');
    }

    public function appId(): string
    {
        return $this->value('appId', 'whatsapp.app_id');
    }

    /**
     * The word Meta sends back when the webhook URL is saved in the Meta app.
     * Made once and kept, so the admin can copy it into Meta.
     */
    public function verifyToken(): string
    {
        $token = $this->value('verifyToken', 'whatsapp.verify_token');
        if ($token === '') {
            $token = 'listee_'.Str::random(32);
            $this->persist(array_merge($this->all(), ['verifyToken' => $token]));
        }

        return $token;
    }

    /** "+91" → "91", the prefix Meta wants on a number. */
    public function countryDigits(): string
    {
        return preg_replace('/\D+/', '', (string) $this->all()['countryCode']) ?: '91';
    }

    /** The template uuid picked for an automatic message, or null. */
    public function eventTemplate(string $event): ?string
    {
        $uuid = $this->all()['events'][$event] ?? null;

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }

    /** @return array<string, float> category => ₹ before GST */
    public function rates(): array
    {
        return $this->all()['rates'];
    }

    public function gstPercent(): float
    {
        return (float) $this->all()['gstPercent'];
    }

    public function minBalance(): float
    {
        return max(0.0, (float) $this->all()['minBalance']);
    }

    public function lowBalanceAlert(): float
    {
        return max(0.0, (float) $this->all()['lowBalanceAlert']);
    }

    /** Paid messages a day across Listee; 0 = no limit. */
    public function dailyLimit(): int
    {
        return max(0, (int) $this->all()['dailyLimit']);
    }

    /** Paid automatic messages a day for one shop; 0 = no limit. */
    public function shopDailyLimit(): int
    {
        return max(0, (int) $this->all()['shopDailyLimit']);
    }

    /** Shops pay for their own messages from their WhatsApp balance. */
    public function shopBilling(): bool
    {
        return (bool) $this->all()['shopBilling'];
    }

    /** @return array{utility: float, marketing: float} what a shop pays per message, ₹ GST included */
    public function shopPrices(): array
    {
        return $this->all()['shopPrices'];
    }

    /** Don't WhatsApp people who get the app's (free) push notifications. */
    public function skipAppUsers(): bool
    {
        return (bool) $this->all()['skipAppUsers'];
    }

    /**
     * Save the given values. A blank secret keeps the stored one, so saving
     * the switch never wipes the token.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function update(array $values): array
    {
        $next = $this->all();
        foreach (['enabled', 'autoMessages', 'skipAppUsers', 'shopBilling'] as $key) {
            if (array_key_exists($key, $values)) {
                $next[$key] = (bool) $values[$key];
            }
        }
        foreach (['countryCode', 'phoneNumberId', 'wabaId', 'appId', 'verifyToken'] as $key) {
            if (array_key_exists($key, $values)) {
                $next[$key] = trim((string) $values[$key]);
            }
        }
        foreach (['minBalance', 'lowBalanceAlert', 'gstPercent'] as $key) {
            if (array_key_exists($key, $values) && is_numeric($values[$key])) {
                $next[$key] = round(max(0, (float) $values[$key]), 2);
            }
        }
        foreach (['dailyLimit', 'shopDailyLimit'] as $key) {
            if (array_key_exists($key, $values) && is_numeric($values[$key])) {
                $next[$key] = max(0, (int) $values[$key]);
            }
        }
        if (array_key_exists('rates', $values) && is_array($values['rates'])) {
            $next['rates'] = $this->cleanRates(array_merge($next['rates'], $values['rates']));
        }
        if (array_key_exists('shopPrices', $values) && is_array($values['shopPrices'])) {
            $next['shopPrices'] = $this->cleanShopPrices(array_merge($next['shopPrices'], $values['shopPrices']));
        }
        if (array_key_exists('events', $values)) {
            $next['events'] = array_filter(
                array_intersect_key((array) $values['events'], self::EVENTS),
                fn ($v) => is_string($v) && $v !== '',
            );
        }
        foreach (self::SECRETS as $key) {
            if (filled($values[$key] ?? null)) {
                $next[$key] = trim((string) $values[$key]);
            }
        }
        if (! empty($values['clearToken'])) {
            $next['token'] = '';
            $next['enabled'] = false;
        }

        $this->persist($next);

        return $this->masked();
    }

    /** @param  array<string, mixed>  $values */
    private function persist(array $values): void
    {
        $store = array_intersect_key($values, self::DEFAULTS);
        foreach (self::SECRETS as $key) {
            $store[$key] = ($values[$key] ?? '') === '' ? '' : Crypt::encryptString((string) $values[$key]);
        }

        Setting::updateOrCreate(['key' => self::KEY], ['value' => ['value' => $store], 'group' => 'integrations']);
        $this->cache = null;
        self::$generation++;
    }

    /**
     * @param  array<string, mixed>  $rates
     * @return array<string, float>
     */
    private function cleanRates(array $rates): array
    {
        $out = [];
        foreach (self::CATEGORIES as $category) {
            $value = $rates[$category] ?? config("whatsapp.rates.{$category}", 0);
            $out[$category] = round(max(0, min(100, (float) $value)), 4);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $prices
     * @return array{utility: float, marketing: float}
     */
    private function cleanShopPrices(array $prices): array
    {
        $out = [];
        foreach (self::SHOP_PRICE_DEFAULTS as $category => $default) {
            $value = $prices[$category] ?? $default;
            $out[$category] = round(max(0, min(100, is_numeric($value) ? (float) $value : $default)), 2);
        }

        return $out;
    }

    private function value(string $key, string $config): string
    {
        $value = trim((string) ($this->all()[$key] ?? ''));

        return $value !== '' ? $value : trim((string) config($config, ''));
    }

    private function decrypt(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return '';
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return '';
        }
    }
}
