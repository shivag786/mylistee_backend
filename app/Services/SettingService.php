<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Platform settings (document/phase/14 §Platform Settings). A known set of keys
 * with typed defaults; the scalar value is stored wrapped as {"value": …} so one
 * JSON column holds any type. Unknown keys are ignored on write.
 */
class SettingService
{
    /** @var array<string, mixed> */
    private const DEFAULTS = [
        'brandName' => 'Listee',
        'supportEmail' => 'info@listee.org',
        'supportPhone' => '',
        // The WhatsApp number people write to from the website ('' = supportPhone).
        'supportWhatsapp' => '',
        // Store pages of the two phone apps (customer: Listee, vendor: Listee
        // Business). Shown on shop posters, the website and in the apps.
        'playStoreCustomerUrl' => '',
        'playStoreVendorUrl' => '',
        // App updates: below the minimum version the app must update (blocking
        // screen); below the latest it may show a "new version" nudge. '' = off.
        'customerAppMinVersion' => '',
        'customerAppLatestVersion' => '',
        'vendorAppMinVersion' => '',
        'vendorAppLatestVersion' => '',
        'appUpdateMessage' => 'A new version of the app is available with fixes and new features. Please update to continue.',
        'currency' => 'INR',
        'timezone' => 'Asia/Kolkata',
        'defaultLanguage' => 'en',
        'maintenanceMode' => false,
        'maintenanceMessage' => "We'll be back shortly.",
        // Custom new-order alert sound (uploaded by an admin). URL is public; the
        // disk path is kept so the old file can be replaced/removed. Null = the
        // built-in synthesized "ding".
        'orderSoundUrl' => null,
        'orderSoundPath' => null,
        // One of config/order_sounds.php, picked by an admin. Wins over the
        // uploaded file, which is kept so it can be picked again.
        'orderSoundKey' => null,

        // Razorpay, set from the admin panel instead of the server's .env so the
        // gateway can be connected (or its keys rotated) without a deploy. Empty
        // means "fall back to .env" -- see RazorpayService.
        'razorpayKeyId' => '',
        'razorpayKeySecret' => '',
        'razorpayWebhookSecret' => '',
        // Convenience fee, as a percentage of the amount a customer pays online.
        // Added to their bill, never taken out of the shop's price.
        'razorpayFeePercent' => 2.0,
        // Listee's own share of every order, taken from the shop's earning
        // (with razorpayFeePercent on the online part). Shown to shops per product.
        'platformFeePercent' => 2.0,
        // An optional fee added to a customer's online payment. 0 = the
        // customer pays the same price online or in cash.
        'customerFeePercent' => 0.0,

        // Personal link (store mode by the day — PersonalLinkService). A free
        // trial once per shop, then the packs below. Prices in rupees.
        'personalLinkTrialDays' => 7,
        'personalLinkPrice30' => 150,
        'personalLinkPrice90' => 399,
        'personalLinkPrice365' => 1499,

        // Expiry reminders to the shop owner, once a day from N days before
        // the link runs out. Off until an admin switches them on. {shop},
        // {days} and {date} are filled in per shop.
        'personalLinkReminderEnabled' => false,
        'personalLinkReminderDays' => 2,
        'personalLinkReminderTitle' => 'Your personal link expires in {days}',
        'personalLinkReminderBody' => 'Hi {shop}, your personal shop link stops on {date}. Renew now so customers who scan your QR keep seeing only your shop.',
        // Also email the reminder (to the shop's email), sent through a Gmail
        // account with an App Password. In-app + push go out regardless.
        'personalLinkReminderEmail' => false,
        'gmailAddress' => '',
        'gmailAppPassword' => '',

        // Which sign-in methods the customer login page offers. At least one
        // stays on -- see set().
        'loginGoogle' => true,
        'loginMobile' => false,

        // Spin & win: show customers how many people played and won at each
        // shop ("1,240 played · 860 won"). Social proof; switch off to hide.
        'spinShowCounts' => true,

        // Listee Loot: the language its words open in (hi | en). Voices stay Hindi.
        'lootLanguage' => 'hi',

        // Customer app sounds: one when an order is placed, one when the shop
        // accepts it. Empty URL = the app's built-in tone.
        'customerSoundsEnabled' => true,
        'customerSoundPlacedPath' => null,
        'customerSoundPlacedUrl' => null,
        'customerSoundAcceptedPath' => null,
        'customerSoundAcceptedUrl' => null,

        // Vendor app AI assistant. Off until a key for the chosen provider is
        // saved and it is switched on; the plan decides which shops get it
        // (module ai_assistant). Gemini (Google AI Studio) has a free tier.
        'aiEnabled' => false,
        'aiProvider' => 'gemini', // gemini | openai
        'geminiApiKey' => '',
        'geminiModel' => 'gemini-3.1-flash-lite',
        'openaiApiKey' => '',
        'openaiModel' => 'gpt-4o-mini',
        'aiMonthlyLimit' => 100,
        // Ideas in one AI answer (offer ideas, combos, messages…).
        'aiIdeasPerAnswer' => 3,
        // AI menu scans (photo/PDF → dishes) per shop per month; every plan.
        'aiMenuScanLimit' => 30,

        // App theme, applied on every device through GET /config. Defaults are
        // the stock palette in the frontend's tokens.css; hover and soft shades
        // are derived from these on the client.
        'themePrimary' => '#e23744',
        'themeSecondary' => '#2d3436',
        'themeAccent' => '#fbbf24',
        'themeSuccess' => '#22c55e',
        'themeInfo' => '#3b82f6',
        'themeWarning' => '#f59e0b',
        'themeDanger' => '#ef4444',
        'themeBackground' => '#f8f9fa',
        'themeSurface' => '#ffffff',
        'themeText' => '#212121',
        'themeFont' => 'Metropolis',
        'themeHeadingFont' => 'Metropolis',

        // Optional colours: '' = follow the main palette (see THEME_EXTRA_COLORS).
        'themeHeader' => '',
        'themeNav' => '',
        'themeNavActive' => '',
        'themeGradientFrom' => '',
        'themeGradientTo' => '',
        'themeStar' => '',
        'themeOffer' => '',

        // light | dark | system (follow the phone), with dark mode's own colours.
        'themeMode' => 'light',
        'themeDarkBackground' => '#1e1e1e',
        'themeDarkSurface' => '#262626',
        'themeDarkText' => '#f3f4f6',

        'themeRadius' => 'rounded',   // sharp | rounded | pill
        'themeTextSize' => 'normal',  // small | normal | large

        // App icon (favicon, home-screen and PWA icons): drawn from the theme
        // colours ('auto') or made from an uploaded image ('upload'). Only one
        // is active. The version changes on every regeneration, so browsers
        // fetch the new icons instead of serving cached ones.
        'appIconMode' => 'auto',
        'appIconUploadPath' => null,
        'appIconVersion' => null,

        // Tint shop-page menu cards with each dish's own colours (glow under the
        // photo, faint wash across the card). The full-screen dish viewer keeps
        // its colours either way.
        'menuCardColors' => true,

        // Customer home page sections in the admin's order — a list of
        // {id, enabled, title, slot}. Null = the built-in order (see frontend
        // homeSections.ts). Sections missing from a saved list still show, at
        // their default place, so a new section never silently disappears.
        'homeLayout' => null,

        // What `/` shows a signed-out visitor: the shop feed ('shops') or the
        // landing page that explains Listee to customers and shop owners
        // ('landing'). Signed-in users always get the shop feed.
        'homePage' => 'shops',
        // Landing page copy and section order. Null = the built-in content
        // (frontend landingContent.ts); a saved object overrides it field by field.
        'landingPage' => null,
        // Search and social tags: site title, description, share image,
        // verification codes and per-page titles. Null = the built-in defaults.
        'seo' => null,
    ];

    /** Landing page section ids. Mirrors the frontend registry (landingContent.ts). */
    public const LANDING_SECTIONS = [
        'hero', 'stats', 'banners', 'vendorTools', 'aiAssistant', 'whyListee', 'cities', 'categories', 'offers',
        'nearby', 'customerBenefits', 'howItWorks', 'vendorBenefits', 'personalLink', 'pricing', 'faqs', 'finalCta',
    ];

    /** Pages that can carry their own SEO title and description. */
    public const SEO_PAGES = ['landing', 'explore', 'nearby', 'deals', 'search', 'ownerSignup', 'login'];

    /** Home page section ids the layout may list. Mirrors the frontend registry. */
    public const HOME_SECTIONS = [
        'hero', 'stories', 'banners_top', 'search', 'rewards', 'categories', 'deals', 'reels',
        'combos', 'banners_after_combos', 'festival', 'recommended', 'new', 'nearby',
    ];

    /** When a section shows: always, or only in one part of the day. */
    public const HOME_SLOTS = ['all', 'morning', 'afternoon', 'evening', 'night'];

    /** Colour settings, all "#rrggbb". */
    public const THEME_COLORS = [
        'themePrimary', 'themeSecondary', 'themeAccent', 'themeSuccess', 'themeInfo',
        'themeWarning', 'themeDanger', 'themeBackground', 'themeSurface', 'themeText',
    ];

    /** Optional colours: "#rrggbb", or '' to follow the main palette. */
    public const THEME_EXTRA_COLORS = [
        'themeHeader', 'themeNav', 'themeNavActive', 'themeGradientFrom', 'themeGradientTo', 'themeStar', 'themeOffer',
    ];

    /** Dark-mode colours, all "#rrggbb". */
    public const THEME_DARK_COLORS = ['themeDarkBackground', 'themeDarkSurface', 'themeDarkText'];

    /** Fonts an admin can choose — Metropolis ships with the client; the rest load from Google Fonts. */
    public const THEME_FONTS = [
        'Metropolis', 'Poppins', 'Inter', 'Nunito', 'Montserrat', 'Roboto', 'Lato', 'Open Sans',
        'Rubik', 'DM Sans', 'Outfit', 'Playfair Display', 'Mukta', 'Hind', 'Baloo 2',
    ];

    /**
     * Settings that must never leave the server. Reads hand back an empty string
     * and a `<key>Set` flag instead, and a blank write keeps the stored value --
     * so the admin form can show "a secret is saved" without the API ever
     * returning it, and saving an unrelated field cannot wipe it.
     *
     * They are also encrypted in the table (with APP_KEY), so a copy of the
     * database alone does not hand over the payment gateway.
     *
     * @var list<string>
     */
    private const SECRETS = ['razorpayKeySecret', 'razorpayWebhookSecret', 'gmailAppPassword', 'openaiApiKey', 'geminiApiKey'];

    /** Marks a stored secret as encrypted; one saved before encryption has no mark. */
    private const ENCRYPTED = 'enc:';

    /**
     * All settings merged over their defaults.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $stored = Setting::query()->pluck('value', 'key');

        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $row = $stored->get($key);
            $out[$key] = $this->open($key, is_array($row) ? Arr::get($row, 'value', $default) : $default);
        }

        return $out;
    }

    /**
     * All settings, safe to send to a browser: secrets are blanked and replaced
     * by whether one is stored. Use this for anything that leaves the server.
     *
     * @return array<string, mixed>
     */
    public function masked(): array
    {
        $all = $this->all();

        foreach (self::SECRETS as $key) {
            $all[$key.'Set'] = filled($all[$key]);
            $all[$key] = '';
        }

        return $all;
    }

    /**
     * The public theme block for GET /config.
     *
     * @return array<string, mixed>
     */
    public function theme(): array
    {
        $all = $this->all();

        $colors = [];
        foreach (self::THEME_COLORS as $key) {
            // "themePrimary" → "primary"
            $colors[lcfirst(substr($key, 5))] = (string) $all[$key];
        }

        $extras = [];
        foreach (self::THEME_EXTRA_COLORS as $key) {
            // "themeNavActive" → "navActive"; '' → null (follow the palette).
            $extras[lcfirst(substr($key, 5))] = filled($all[$key]) ? (string) $all[$key] : null;
        }

        return [
            'colors' => $colors,
            'extras' => $extras,
            'mode' => (string) $all['themeMode'],
            'dark' => [
                'background' => (string) $all['themeDarkBackground'],
                'surface' => (string) $all['themeDarkSurface'],
                'text' => (string) $all['themeDarkText'],
            ],
            'radius' => (string) $all['themeRadius'],
            'textSize' => (string) $all['themeTextSize'],
            'font' => (string) $all['themeFont'],
            'headingFont' => (string) $all['themeHeadingFont'],
            'menuCardColors' => (bool) $all['menuCardColors'],
            'icon' => [
                'mode' => (string) $all['appIconMode'],
                'version' => $all['appIconVersion'],
            ],
        ];
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $row = Setting::query()->where('key', $key)->value('value');

        return is_array($row)
            ? $this->open($key, Arr::get($row, 'value', $default))
            : ($default ?? (self::DEFAULTS[$key] ?? null));
    }

    /** A stored value as the server uses it: secrets decrypted, the rest as is. */
    private function open(string $key, mixed $value): mixed
    {
        if (! in_array($key, self::SECRETS, true) || ! is_string($value) || ! str_starts_with($value, self::ENCRYPTED)) {
            return $value;
        }

        try {
            return Crypt::decryptString(substr($value, strlen(self::ENCRYPTED)));
        } catch (DecryptException) {
            // APP_KEY changed. Read as "not set" (payments off, or .env's key)
            // rather than sending scrambled text to the gateway.
            Log::critical("Setting {$key} cannot be decrypted. Was APP_KEY changed? Save it again in Admin > Settings.");

            return '';
        }
    }

    /** A value as it is stored: secrets encrypted, the rest as is. */
    private function seal(string $key, mixed $value): mixed
    {
        return in_array($key, self::SECRETS, true) ? self::ENCRYPTED.Crypt::encryptString((string) $value) : $value;
    }

    /**
     * Persist a set of settings (only known keys).
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed> the full settings map after the update
     */
    public function set(array $values): array
    {
        // Never let an admin switch off every way in. With both off, no customer
        // could sign in at all -- and nothing on the login page would say why.
        // Checked against what is stored, not just this request: turning off
        // Google while mobile is already off must be caught too.
        if (array_key_exists('loginGoogle', $values) || array_key_exists('loginMobile', $values)) {
            $current = $this->all();
            $google = (bool) ($values['loginGoogle'] ?? $current['loginGoogle']);
            $mobile = (bool) ($values['loginMobile'] ?? $current['loginMobile']);
            if (! $google && ! $mobile) {
                $values['loginGoogle'] = true;
            }
        }

        foreach ($values as $key => $value) {
            if (! array_key_exists($key, self::DEFAULTS)) {
                continue;
            }
            // A blank secret means "leave it as it is" -- the form never has the
            // stored value to send back, so blank cannot mean "clear it".
            if (in_array($key, self::SECRETS, true) && blank($value)) {
                continue;
            }
            Setting::updateOrCreate(
                ['key' => $key],
                ['value' => ['value' => $this->seal($key, $value)], 'group' => 'general'],
            );
        }

        return $this->all();
    }
}
