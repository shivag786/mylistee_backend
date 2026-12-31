<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Admin\OwnerMenuLayoutController;
use App\Http\Controllers\Controller;
use App\Models\FeatureFlag;
use App\Services\Auth\LoginOtpService;
use App\Services\LoyaltyService;
use App\Services\OrderSoundService;
use App\Services\RazorpayService;
use App\Services\SettingService;
use App\Services\VendorAppThemeService;
use App\Services\WhatsApp\WhatsAppOtpService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * Public app config for the customer PWA — the customer-facing feature toggles
 * the Super Admin controls from the feature-flags panel. Kept to an explicit
 * allowlist so admin-only flags are never exposed.
 */
class ConfigController extends Controller
{
    public function __construct(
        private readonly SettingService $settings,
        private readonly RazorpayService $razorpay,
        private readonly OrderSoundService $orderSounds,
    ) {}

    /** GET /config */
    public function index(): JsonResponse
    {
        // Which owner-menu modules are enabled (admin-controlled). Default ON so a
        // missing flag never hides a module. Keys mirror config/owner_modules.php.
        $ownerModules = [];
        foreach (array_keys((array) config('owner_modules', [])) as $id) {
            $ownerModules[$id] = FeatureFlag::isEnabled("owner_{$id}", true);
        }

        $orderSound = $this->orderSounds->current();

        return ApiResponse::success([
            'flags' => [
                'homeCategoryFilter' => FeatureFlag::isEnabled('home_category_filter', true),
                // Drives the install banner AND the service worker. Off means the
                // client unregisters the worker and drops the manifest, so the
                // app stops behaving as an installable PWA everywhere at once.
                'pwa' => FeatureFlag::isEnabled('pwa', true),
            ],
            // Admin-picked new-order alert sound for owners (null = built-in ding).
            'orderSoundUrl' => $orderSound['url'],
            // Its key, for an app that carries the same file, and its name.
            'orderSound' => ['key' => $orderSound['key'], 'name' => $orderSound['name']],
            'ownerModules' => $ownerModules,
            // How the public reaches the Listee team (website contact page, footer).
            'support' => [
                'email' => (string) $this->settings->get('supportEmail', 'info@listee.org'),
                'phone' => (string) $this->settings->get('supportPhone', ''),
                'whatsapp' => (string) ($this->settings->get('supportWhatsapp') ?: $this->settings->get('supportPhone', '')),
            ],
            // Coins a new customer gets on sign-up (shown on the "get the app" prompt).
            'welcomeCoins' => (int) config('loyalty.earn.welcome', 50) * max(1, (int) config('loyalty.coin_value', 1)),
            // Play Store pages of the customer and vendor apps ('' = not set).
            'apps' => [
                'customerPlayStore' => (string) $this->settings->get('playStoreCustomerUrl', ''),
                'vendorPlayStore' => (string) $this->settings->get('playStoreVendorUrl', ''),
                // Version gates for the phone apps ('' = no gate).
                'customer' => [
                    'minVersion' => (string) $this->settings->get('customerAppMinVersion', ''),
                    'latestVersion' => (string) $this->settings->get('customerAppLatestVersion', ''),
                ],
                'vendor' => [
                    'minVersion' => (string) $this->settings->get('vendorAppMinVersion', ''),
                    'latestVersion' => (string) $this->settings->get('vendorAppLatestVersion', ''),
                ],
                'updateMessage' => (string) $this->settings->get('appUpdateMessage', ''),
            ],
            // Shop rewards (bill discount, come-back, loyalty steps, coupon codes).
            'rewardsEnabled' => FeatureFlag::isEnabled('owner_rewards', true),
            // Admin-set colours and fonts, applied app-wide on every device, plus
            // whether shop menu cards are tinted with each dish's colours.
            'theme' => $this->settings->theme(),
            // The Listee Business phone app's own look (admin → Settings → Business app).
            'vendorApp' => app(VendorAppThemeService::class)->get(),
            // Admin-arranged home page sections; null = the built-in order.
            'homeLayout' => $this->settings->get('homeLayout'),
            // Menu position for the vendor web sidebar (null = built-in order).
            'ownerMenu' => OwnerMenuLayoutController::current(),
            // What `/` shows signed-out visitors ('shops' | 'landing'), the
            // landing page's admin-edited content (null = built-in) and the SEO tags.
            'homePage' => (string) $this->settings->get('homePage', 'shops'),
            'landingPage' => $this->settings->get('landingPage'),
            'seo' => $this->settings->get('seo'),
            // Whether a live payment gateway is wired up. Only a boolean — no key
            // is exposed here; the publishable key comes back from the checkout
            // call itself. The owner UI uses this to decide between the paid
            // checkout flow and the pre-gateway simulated upgrade (local/demo).
            'payments' => [
                'razorpay' => $this->razorpay->isConfigured(),
                // Fee added to the customer's online share, in percent (0 by default).
                'convenienceFeePercent' => $this->razorpay->isConfigured() ? (float) $this->settings->get('customerFeePercent', 0) : 0,
                // What comes out of a shop's order: shops are on a subscription,
                // so no platform fee — only the gateway's on the online part.
                // Shown to shops per product. platformFeePercent stays (0) for
                // older app builds that still read it.
                'platformFeePercent' => 0,
                'gatewayFeePercent' => $this->razorpay->feePercent(),
            ],
            // Which ways in the customer login page offers. SettingService keeps
            // at least one on, so the page is never left with nothing.
            // Spin & win: whether play/win counts are shown to customers.
            'spin' => [
                'showCounts' => (bool) $this->settings->get('spinShowCounts', true),
            ],
            // Customer app: tones for "order placed" and "order accepted".
            'customerSounds' => [
                'enabled' => (bool) $this->settings->get('customerSoundsEnabled', true),
                'placed' => $this->settings->get('customerSoundPlacedUrl'),
                'accepted' => $this->settings->get('customerSoundAcceptedUrl'),
            ],
            'auth' => [
                'google' => (bool) $this->settings->get('loginGoogle', true),
                'mobile' => (bool) $this->settings->get('loginMobile', false),
                // "Forgot PIN?" by a WhatsApp code — only when an OTP template is set.
                'whatsappOtp' => app(WhatsAppOtpService::class)->available(),
                // Customers can sign in with a one-time WhatsApp code too.
                'otp' => app(LoginOtpService::class)->available(),
            ],
            // So the home page can say what coins are worth in rupees.
            'coins' => [
                // Customers see coins only while the admin's "Loyalty coins" switch is on.
                'enabled' => app(LoyaltyService::class)->isEnabled(),
                'value' => (int) config('loyalty.coin_value', 1),
                'welcome' => (int) config('loyalty.earn.welcome', 0),
            ],
        ], 'App config.');
    }
}
