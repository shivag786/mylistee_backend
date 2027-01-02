<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\Admin\AdminAccountController;
use App\Http\Controllers\Api\V1\Admin\AiCreditAdminController;
use App\Http\Controllers\Api\V1\Admin\AuditLogController;
use App\Http\Controllers\Api\V1\Admin\BroadcastController;
use App\Http\Controllers\Api\V1\Admin\BusinessController as AdminBusinessController;
use App\Http\Controllers\Api\V1\Admin\BusinessImportController;
use App\Http\Controllers\Api\V1\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\Api\V1\Admin\CategoryRequestController as AdminCategoryRequestController;
use App\Http\Controllers\Api\V1\Admin\CmsController;
use App\Http\Controllers\Api\V1\Admin\CustomerController as AdminCustomerController;
use App\Http\Controllers\Api\V1\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Api\V1\Admin\FeatureFlagController;
use App\Http\Controllers\Api\V1\Admin\InsightsController;
use App\Http\Controllers\Api\V1\Admin\ListeePaySettlementController;
use App\Http\Controllers\Api\V1\Admin\LootController as AdminLootController;
use App\Http\Controllers\Api\V1\Admin\ModuleUsageController;
use App\Http\Controllers\Api\V1\Admin\OfferController as AdminOfferController;
use App\Http\Controllers\Api\V1\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Api\V1\Admin\OwnerMenuLayoutController;
use App\Http\Controllers\Api\V1\Admin\PaymentController as AdminPaymentController;
use App\Http\Controllers\Api\V1\Admin\PayoutController;
use App\Http\Controllers\Api\V1\Admin\PlanController as AdminPlanController;
use App\Http\Controllers\Api\V1\Admin\PlayController as AdminPlayController;
use App\Http\Controllers\Api\V1\Admin\ReportController;
use App\Http\Controllers\Api\V1\Admin\RevenueController;
use App\Http\Controllers\Api\V1\Admin\ReviewController as AdminReviewController;
use App\Http\Controllers\Api\V1\Admin\SettingController;
use App\Http\Controllers\Api\V1\Admin\VendorAppThemeController;
use App\Http\Controllers\Api\V1\Admin\WhatsAppBroadcastController;
use App\Http\Controllers\Api\V1\Admin\WhatsAppController;
use App\Http\Controllers\Api\V1\Admin\WhatsAppInboxController;
use App\Http\Controllers\Api\V1\Admin\WhatsAppShopBillingController;
use App\Http\Controllers\Api\V1\AppBrandingController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BannerController;
use App\Http\Controllers\Api\V1\BillPayController;
use App\Http\Controllers\Api\V1\Business\AiAdvisorController;
use App\Http\Controllers\Api\V1\Business\AiCoachController;
use App\Http\Controllers\Api\V1\Business\AiController;
use App\Http\Controllers\Api\V1\Business\AiCreditController;
use App\Http\Controllers\Api\V1\Business\AlertController;
use App\Http\Controllers\Api\V1\Business\AnalyticsController;
use App\Http\Controllers\Api\V1\Business\AttendanceController;
use App\Http\Controllers\Api\V1\Business\AvailabilityController;
use App\Http\Controllers\Api\V1\Business\BillingController;
use App\Http\Controllers\Api\V1\Business\BusinessController;
use App\Http\Controllers\Api\V1\Business\BusinessGalleryController;
use App\Http\Controllers\Api\V1\Business\CakeAdminController;
use App\Http\Controllers\Api\V1\Business\CategoryRequestController as OwnerCategoryRequestController;
use App\Http\Controllers\Api\V1\Business\ComboController;
use App\Http\Controllers\Api\V1\Business\CustomerController as OwnerCustomerController;
use App\Http\Controllers\Api\V1\Business\DayReportController;
use App\Http\Controllers\Api\V1\Business\FollowerController;
use App\Http\Controllers\Api\V1\Business\GameController as BusinessGameController;
use App\Http\Controllers\Api\V1\Business\GrowController;
use App\Http\Controllers\Api\V1\Business\KhataController;
use App\Http\Controllers\Api\V1\Business\KitchenController;
use App\Http\Controllers\Api\V1\Business\ListeePayController;
use App\Http\Controllers\Api\V1\Business\LoyaltyController;
use App\Http\Controllers\Api\V1\Business\MenuScanController;
use App\Http\Controllers\Api\V1\Business\NextVisitController;
use App\Http\Controllers\Api\V1\Business\OfferController;
use App\Http\Controllers\Api\V1\Business\OrderAlertController;
use App\Http\Controllers\Api\V1\Business\OrderController as OwnerOrderController;
use App\Http\Controllers\Api\V1\Business\PaymentMessageController;
use App\Http\Controllers\Api\V1\Business\PayoutAccountController;
use App\Http\Controllers\Api\V1\Business\PayWaysController;
use App\Http\Controllers\Api\V1\Business\PersonalLinkController;
use App\Http\Controllers\Api\V1\Business\ProductCategoryController;
use App\Http\Controllers\Api\V1\Business\ProductController;
use App\Http\Controllers\Api\V1\Business\ProductSheetController;
use App\Http\Controllers\Api\V1\Business\PromotionController;
use App\Http\Controllers\Api\V1\Business\PushCampaignController;
use App\Http\Controllers\Api\V1\Business\QrController;
use App\Http\Controllers\Api\V1\Business\RawMaterialController;
use App\Http\Controllers\Api\V1\Business\RedemptionController;
use App\Http\Controllers\Api\V1\Business\ReelController;
use App\Http\Controllers\Api\V1\Business\ReportHistoryController;
use App\Http\Controllers\Api\V1\Business\ReportPackController;
use App\Http\Controllers\Api\V1\Business\ReviewController as OwnerReviewController;
use App\Http\Controllers\Api\V1\Business\RewardController;
use App\Http\Controllers\Api\V1\Business\SalesReportController;
use App\Http\Controllers\Api\V1\Business\ServiceSettingController;
use App\Http\Controllers\Api\V1\Business\StaffController;
use App\Http\Controllers\Api\V1\Business\SubscriptionController;
use App\Http\Controllers\Api\V1\Business\SubscriptionPaymentController;
use App\Http\Controllers\Api\V1\Business\TableBookingAdminController;
use App\Http\Controllers\Api\V1\Business\TableController;
use App\Http\Controllers\Api\V1\Business\TokenLookupController;
use App\Http\Controllers\Api\V1\Business\UpsellSetupController;
use App\Http\Controllers\Api\V1\Business\WhatsAppCampaignController;
use App\Http\Controllers\Api\V1\Business\WhatsAppWalletController;
use App\Http\Controllers\Api\V1\CakeOrderController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\ComboFeedController;
use App\Http\Controllers\Api\V1\ConfigController;
use App\Http\Controllers\Api\V1\DealController;
use App\Http\Controllers\Api\V1\DeviceTokenController;
use App\Http\Controllers\Api\V1\EnquiryController;
use App\Http\Controllers\Api\V1\FavoriteController;
use App\Http\Controllers\Api\V1\GameController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\HomeCouponController;
use App\Http\Controllers\Api\V1\HomeCravingController;
use App\Http\Controllers\Api\V1\HomePopularController;
use App\Http\Controllers\Api\V1\HomeSpotlightController;
use App\Http\Controllers\Api\V1\LandingStatsController;
use App\Http\Controllers\Api\V1\LoginOtpController;
use App\Http\Controllers\Api\V1\LootController;
use App\Http\Controllers\Api\V1\LoyaltyController as CustomerLoyaltyController;
use App\Http\Controllers\Api\V1\MyOrderCountsController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\OrderPaymentController;
use App\Http\Controllers\Api\V1\PageController;
use App\Http\Controllers\Api\V1\PinResetController;
use App\Http\Controllers\Api\V1\PlanController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\PublicBusinessController;
use App\Http\Controllers\Api\V1\ReelFeedController;
use App\Http\Controllers\Api\V1\ReviewController;
use App\Http\Controllers\Api\V1\ReviewLinkController;
use App\Http\Controllers\Api\V1\RewardCardController;
use App\Http\Controllers\Api\V1\ShopSeoController;
use App\Http\Controllers\Api\V1\SpinFeedController;
use App\Http\Controllers\Api\V1\SpinnerController;
use App\Http\Controllers\Api\V1\TableBookingController;
use App\Http\Controllers\Api\V1\UpsellController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Controllers\Api\V1\WalletTokenController;
use App\Http\Controllers\Api\V1\Webhooks\RazorpayWebhookController;
use App\Http\Controllers\Api\V1\Webhooks\WhatsAppWebhookController;
use App\Http\Controllers\Api\V1\WhatsAppRechargeController;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes (versioned)
|--------------------------------------------------------------------------
| All endpoints live under /api/v1 so future versions can coexist
| (document/phase/11 §API Base URL). Feature route groups are added in
| their respective milestones.
*/

Route::prefix('v1')->middleware('throttle:api')->group(function (): void {
    // Public
    Route::get('health', [HealthController::class, 'index'])->name('health');
    // Privacy / Terms / Refund / Delete account… written in the admin panel.
    Route::get('pages', [PageController::class, 'index'])->name('pages.index');
    Route::get('pages/{slug}', [PageController::class, 'show'])->name('pages.show');
    Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
    Route::get('plans', [PlanController::class, 'index'])->name('plans.index');
    Route::get('businesses', [PublicBusinessController::class, 'index'])->name('businesses.index');
    Route::get('businesses/{slug}', [PublicBusinessController::class, 'show'])->name('businesses.show');
    // Asked by the website's own server for every visitor, so not counted per address.
    Route::get('businesses/{slug}/seo', [ShopSeoController::class, 'show'])->withoutMiddleware('throttle:api')->middleware('throttle:600,1')->name('businesses.seo');
    // The bill behind the "Pay now" button of a WhatsApp payment message.
    // It looks again by itself while the shop checks its bank, and a whole cafe shares one address.
    Route::get('pay/{uuid}', [BillPayController::class, 'show'])->middleware('throttle:240,1')->name('bill.pay');
    // The customer opens their UPI app for it, or pays later. Never marks it paid.
    Route::post('pay/{uuid}', [BillPayController::class, 'pay'])->middleware('throttle:60,1')->name('bill.pay.when');
    // The bill as a PDF: the document Meta attaches to the WhatsApp bill message.
    Route::get('pay/{uuid}/bill', [BillPayController::class, 'pdf'])->middleware('throttle:120,1')->name('bill.pdf');
    // A shop's report file (PDF / Excel); the sealed link is the key, for 15 minutes.
    Route::get('reports/download', [ReportHistoryController::class, 'download'])->middleware('throttle:30,1')->name('reports.download');
    Route::get('reports/pack-download', [ReportPackController::class, 'download'])->middleware('throttle:30,1')->name('reports.pack.download');
    Route::get('products/download', [ProductSheetController::class, 'download'])->middleware('throttle:30,1')->name('products.download');
    Route::get('listee-pay/download', [ListeePayController::class, 'download'])->middleware('throttle:30,1')->name('listee-pay.download');
    // WhatsApp recharge opened from the vendor app: Razorpay Checkout for one order, no sign-in.
    Route::get('recharge/{uuid}', [WhatsAppRechargeController::class, 'show'])->middleware('throttle:30,1')->name('whatsapp-recharge.show');
    Route::post('recharge/{uuid}/verify', [WhatsAppRechargeController::class, 'verify'])->middleware('throttle:20,1')->name('whatsapp-recharge.verify');
    // Table booking from home: floor plan + rules, and free tables per time.
    Route::get('businesses/{slug}/booking', [TableBookingController::class, 'show'])->name('businesses.booking');
    // Custom cakes: the shop's options, designs and open days.
    Route::get('businesses/{slug}/cakes', [CakeOrderController::class, 'show'])->name('businesses.cakes');
    Route::get('businesses/{slug}/booking/availability', [TableBookingController::class, 'availability'])->middleware('throttle:60,1')->name('businesses.booking.availability');
    // What a cart costs with the shop's rewards and a coupon — guests too.
    Route::post('orders/quote', [OrderController::class, 'quote'])->name('orders.quote');
    // Suggestions in the cart (add-ons, bigger size, goes well with...) — guests too.
    Route::post('orders/suggest', [UpsellController::class, 'cart'])->middleware('throttle:60,1')->name('orders.suggest');
    Route::get('businesses/{slug}/reviews', [ReviewController::class, 'index'])->name('businesses.reviews');

    // A shop's public review link — no account, mobile number only. Submitting
    // is throttled per address here and per mobile in the controller.
    Route::get('review-link/{slug}', [ReviewLinkController::class, 'show'])->name('review-link.show');
    Route::post('review-link/{slug}', [ReviewLinkController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('review-link.store');
    Route::get('deals', [DealController::class, 'index'])->name('deals.index');
    Route::get('combos', [ComboFeedController::class, 'index'])->name('combos.feed');
    // Installable-app branding that follows the admin theme (icons + manifest).
    Route::get('app/icons/{name}.png', [AppBrandingController::class, 'icon'])
        ->where('name', '[a-z0-9-]+')
        ->name('app.icon');
    Route::get('app/manifest.webmanifest', [AppBrandingController::class, 'manifest'])->name('app.manifest');

    Route::get('home/spotlight', [HomeSpotlightController::class, 'index'])->name('home.spotlight');
    Route::get('home/coupons', [HomeCouponController::class, 'index'])->name('home.coupons');
    Route::get('home/cravings', [HomeCravingController::class, 'index'])->name('home.cravings');
    Route::get('home/popular-items', [HomePopularController::class, 'index'])->name('home.popular');
    Route::get('spins', [SpinFeedController::class, 'index'])->name('spins.index');
    // Anyone may turn the wheel; opening the box it stops on needs a sign-in (spinner/open).
    Route::post('spinner/draw', [SpinnerController::class, 'draw'])->middleware('throttle:30,1')->name('spinner.draw');

    // Food Tower: anyone plays; what was won is taken after a sign-in (games/claim).
    // A full shop plays from one Wi-Fi address, so the limit is high.
    Route::post('games/start', [GameController::class, 'start'])->middleware('throttle:240,1')->name('games.start');
    Route::post('games/finish', [GameController::class, 'finish'])->middleware('throttle:240,1')->name('games.finish');
    // Listee Loot, at the shops the admin turned it on for.
    Route::post('loot/plays', [LootController::class, 'store'])->middleware('throttle:60,1')->name('loot.plays.store');

    // Shop Reels
    Route::get('reels', [ReelFeedController::class, 'index'])->name('reels.index');
    Route::get('businesses/{slug}/reels', [ReelFeedController::class, 'forBusiness'])->name('businesses.reels');
    Route::post('reels/{uuid}/view', [ReelFeedController::class, 'view'])
        ->middleware('throttle:60,1')
        ->name('reels.view');
    Route::get('config', [ConfigController::class, 'index'])->name('config.index');
    // Landing page: live shop, city and category counts.
    Route::get('landing/stats', LandingStatsController::class)->name('landing.stats');
    // Website contact form (no account). Throttled; a honeypot drops bots.
    Route::post('enquiries', [EnquiryController::class, 'store'])->middleware('throttle:5,1')->name('enquiries.store');
    Route::get('banners', [BannerController::class, 'index'])->name('banners.index');

    // Razorpay server-to-server webhook. Unauthenticated by necessity — the HMAC
    // over the raw body is the authentication (see RazorpayWebhookController).
    // Opted out of the group's `throttle:api` and given its own higher ceiling:
    // a burst of settlement events must not be 429'd into the retry queue, and
    // the signature check already rejects anything that is not really Razorpay.
    Route::post('webhooks/razorpay', RazorpayWebhookController::class)
        ->withoutMiddleware('throttle:api')
        ->middleware('throttle:300,1')
        ->name('webhooks.razorpay');

    // Meta WhatsApp webhook: delivery status with billing, template approval,
    // replies (free 24-hour window, STOP). GET is Meta's one-time URL check;
    // POST is authenticated by the HMAC signature (see WhatsAppWebhookController).
    Route::get('webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])
        ->name('webhooks.whatsapp.verify');
    Route::post('webhooks/whatsapp', [WhatsAppWebhookController::class, 'handle'])
        ->withoutMiddleware('throttle:api')
        ->middleware('throttle:600,1')
        ->name('webhooks.whatsapp');

    // Auth (document/phase/12 §Firebase Login Flow)
    Route::prefix('auth')->group(function (): void {
        Route::post('google', [AuthController::class, 'google'])
            ->middleware('throttle:10,1')
            ->name('auth.google');

        // Mobile/email + PIN sign-in (owners & admins) — document login change.
        Route::post('pin-login', [AuthController::class, 'pinLogin'])
            ->middleware('throttle:10,1')
            ->name('auth.pin-login');

        // Customer sign-in with a one-time WhatsApp code, then their own PIN.
        Route::post('otp/send', [LoginOtpController::class, 'send'])
            ->middleware('throttle:10,1')
            ->name('auth.otp.send');
        Route::post('otp/verify', [LoginOtpController::class, 'verify'])
            ->middleware('throttle:20,1')
            ->name('auth.otp.verify');
        Route::post('otp/complete', [LoginOtpController::class, 'complete'])
            ->middleware('throttle:10,1')
            ->name('auth.otp.complete');

        // Public business-owner sign-up (mobile + PIN).
        // Customer sign-up with mobile + PIN (only while an admin has it on).
        Route::post('register-customer', [AuthController::class, 'registerCustomer'])
            ->middleware('throttle:5,1')
            ->name('auth.register-customer');
        // Staff sign-in: the shop's code, their mobile and PIN.
        Route::post('staff-login', [AuthController::class, 'staffLogin'])
            ->middleware('throttle:10,1')
            ->name('auth.staff-login');
        // The same person on the web panel: mobile, PIN and the owner's code of the day.
        Route::post('staff-web-login', [AuthController::class, 'staffWebLogin'])
            ->middleware('throttle:10,1')
            ->name('auth.staff-web-login');
        Route::post('register-owner', [AuthController::class, 'registerOwner'])
            ->middleware('throttle:10,1')
            ->name('auth.register-owner');

        // Forgot PIN: a code on WhatsApp, then a new PIN (only while the admin set an OTP template).
        Route::post('pin/forgot', [PinResetController::class, 'send'])
            ->middleware('throttle:5,1')
            ->name('auth.pin.forgot');
        Route::post('pin/reset', [PinResetController::class, 'reset'])
            ->middleware('throttle:10,1')
            ->name('auth.pin.reset');

        // Local-only helper for verifying the app without Firebase creds.
        if (! App::environment('production')) {
            Route::post('dev-login', [AuthController::class, 'devLogin'])
                ->middleware('throttle:20,1')
                ->name('auth.dev-login');
        }

        Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
            Route::get('me', [AuthController::class, 'me'])->name('auth.me');
            Route::post('logout', [AuthController::class, 'logout'])->name('auth.logout');

            // Customer → owner self-upgrade ("list your business").
            Route::post('become-owner', [AuthController::class, 'becomeOwner'])
                ->middleware('throttle:10,1')
                ->name('auth.become-owner');

            // Change your own PIN (owners & admins sign in with one).
            Route::post('change-pin', [AuthController::class, 'changePin'])
                ->middleware('throttle:10,1')
                ->name('auth.change-pin');
        });
    });

    // Customer spin + wallet (document/phase/11 §Spinner / Wallet Endpoints)
    Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
        // Customers: book a table, pay the advance, see and cancel bookings.
        Route::post('businesses/{slug}/bookings', [TableBookingController::class, 'store'])->middleware('throttle:10,1')->name('bookings.store');
        Route::get('bookings', [TableBookingController::class, 'index'])->name('bookings.index');
        Route::get('bookings/{uuid}', [TableBookingController::class, 'showMine'])->name('bookings.show');
        Route::post('bookings/{uuid}/pay', [TableBookingController::class, 'pay'])->middleware('throttle:10,1')->name('bookings.pay');
        Route::post('bookings/{uuid}/verify', [TableBookingController::class, 'verify'])->middleware('throttle:20,1')->name('bookings.verify');
        Route::post('bookings/{uuid}/cancel', [TableBookingController::class, 'cancel'])->name('bookings.cancel');

        // Customers: custom cake orders.
        Route::post('businesses/{slug}/cake-orders', [CakeOrderController::class, 'store'])->middleware('throttle:12,1')->name('cake-orders.store');
        Route::get('cake-orders', [CakeOrderController::class, 'index'])->name('cake-orders.index');
        Route::get('cake-orders/{uuid}', [CakeOrderController::class, 'showMine'])->name('cake-orders.show');
        Route::post('cake-orders/{uuid}/pay', [CakeOrderController::class, 'pay'])->middleware('throttle:10,1')->name('cake-orders.pay');
        Route::post('cake-orders/{uuid}/verify', [CakeOrderController::class, 'verify'])->middleware('throttle:20,1')->name('cake-orders.verify');
        Route::post('cake-orders/{uuid}/confirm', [CakeOrderController::class, 'confirm'])->name('cake-orders.confirm');
        Route::post('cake-orders/{uuid}/edit', [CakeOrderController::class, 'edit'])->middleware('throttle:10,1')->name('cake-orders.edit');
        Route::post('cake-orders/{uuid}/cancel', [CakeOrderController::class, 'cancel'])->name('cake-orders.cancel');
        Route::post('cake-orders/{uuid}/react', [CakeOrderController::class, 'react'])->middleware('throttle:10,1')->name('cake-orders.react');
        // Numbers on the Orders | Cakes | Table bookings tabs.
        Route::get('my/order-counts', MyOrderCountsController::class)->name('my.order-counts');

        Route::post('spinner/spin', [SpinnerController::class, 'spin'])
            ->middleware('throttle:30,1')
            ->name('spinner.spin');
        Route::post('spinner/open', [SpinnerController::class, 'open'])->middleware('throttle:30,1')->name('spinner.open');

        Route::post('games/claim', [GameController::class, 'claim'])->middleware('throttle:30,1')->name('games.claim');

        // Delete my account (Google Play asks for an in-app way).
        Route::delete('account', [AccountController::class, 'destroy'])
            ->middleware('throttle:5,1')->name('account.destroy');

        // Customer profile: mobile, birthday, gender, anniversary + people they celebrate.
        Route::get('profile', [ProfileController::class, 'show'])->name('profile.show');
        Route::put('profile', [ProfileController::class, 'update'])->name('profile.update');
        Route::post('profile/people', [ProfileController::class, 'storePerson'])
            ->middleware('throttle:30,1')->name('profile.people.store');
        Route::put('profile/people/{uuid}', [ProfileController::class, 'updatePerson'])->name('profile.people.update');
        Route::delete('profile/people/{uuid}', [ProfileController::class, 'destroyPerson'])->name('profile.people.destroy');

        Route::get('wallet', [WalletController::class, 'index'])->name('wallet.index');
        Route::get('wallet/rewards', [WalletController::class, 'rewards'])->name('wallet.rewards');

        // Rotating wallet token (Phase 7.3) — literal before any wildcard wallet route.
        Route::get('wallet/token', [WalletTokenController::class, 'show'])->name('wallet.token');
        Route::post('wallet/token/refresh', [WalletTokenController::class, 'refresh'])->name('wallet.token.refresh');

        // Listee Coins — balance, history, and spending on reward tiers (Phase 2)
        Route::get('wallet/coins', [WalletController::class, 'coins'])->name('wallet.coins');
        Route::get('wallet/coins/transactions', [WalletController::class, 'coinTransactions'])->name('wallet.coins.transactions');
        Route::get('businesses/{slug}/loyalty', [CustomerLoyaltyController::class, 'show'])->name('businesses.loyalty');
        Route::post('loyalty/redeem', [CustomerLoyaltyController::class, 'redeem'])
            ->middleware('throttle:30,1')
            ->name('loyalty.redeem');

        // Loyalty step rewards as scratch cards (GPay-style).
        Route::get('rewards/cards', [RewardCardController::class, 'index'])->name('rewards.cards');
        Route::get('rewards/loyalty', [RewardCardController::class, 'loyalty'])->name('rewards.loyalty');
        Route::post('rewards/cards/{uuid}/reveal', [RewardCardController::class, 'reveal'])
            ->middleware('throttle:60,1')
            ->name('rewards.cards.reveal');

        // Orders (Phase 7.5) — customer places + reviews their orders
        Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
        Route::post('orders', [OrderController::class, 'store'])->name('orders.store');
        Route::get('orders/{uuid}', [OrderController::class, 'show'])->name('orders.show');
        // The customer adds more to an order still new or being made.
        Route::post('orders/{uuid}/items', [OrderController::class, 'addItems'])->middleware('throttle:20,1')->name('orders.items');
        Route::get('orders/{uuid}/suggestions', [UpsellController::class, 'waiting'])->name('orders.suggestions');

        // Paying for an order online. Opening Checkout is throttled harder than
        // the rest: each call creates a real order at Razorpay.
        Route::post('orders/{uuid}/payment', [OrderPaymentController::class, 'create'])
            ->middleware('throttle:10,1')
            ->name('orders.payment.create');
        Route::post('orders/{uuid}/payment/verify', [OrderPaymentController::class, 'verify'])
            ->middleware('throttle:20,1')
            ->name('orders.payment.verify');
        Route::post('orders/{uuid}/payment/release', [OrderPaymentController::class, 'release'])
            ->name('orders.payment.release');

        // Favorites + reviews (document/phase/11 §Favorites / Reviews)
        Route::get('favorites', [FavoriteController::class, 'index'])->name('favorites.index');
        Route::post('favorites', [FavoriteController::class, 'store'])->name('favorites.store');
        Route::delete('favorites/{slug}', [FavoriteController::class, 'destroy'])->name('favorites.destroy');

        Route::post('reviews', [ReviewController::class, 'store'])->name('reviews.store');
        Route::post('reviews/{uuid}/report', [ReviewController::class, 'report'])
            ->middleware('throttle:20,1')
            ->name('reviews.report');
        Route::delete('reviews/{uuid}', [ReviewController::class, 'destroy'])->name('reviews.destroy');

        // Notifications (document/phase/11 §Notifications, phase/13 §Push).
        // Literal paths declared before the {uuid} wildcard so they win.
        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('notifications.unread');
        Route::patch('notifications/read', [NotificationController::class, 'markRead'])->name('notifications.read');
        Route::post('notifications/device-token', [DeviceTokenController::class, 'store'])->name('notifications.device.store');
        Route::delete('notifications/device-token', [DeviceTokenController::class, 'destroy'])->name('notifications.device.destroy');
        Route::delete('notifications/{uuid}', [NotificationController::class, 'destroy'])->name('notifications.destroy');
    });

    // Business owner (document/phase/07, phase/11 §Business Owner Endpoints).
    // Staff use the same routes, limited by config/staff_permissions.php.
    Route::middleware(['auth:sanctum', 'active', 'role:business_owner,staff', 'staff.permissions'])
        ->prefix('business')
        ->name('business.')
        ->group(function (): void {
            Route::post('/', [BusinessController::class, 'store'])->name('store');
            Route::get('profile', [BusinessController::class, 'show'])->name('profile.show');
            Route::put('profile', [BusinessController::class, 'update'])->name('profile.update');
            Route::get('dashboard', [BusinessController::class, 'dashboard'])->name('dashboard');
            // Today at a glance for the web panel: money, bills, staff, stock, khata.
            Route::get('dashboard/today', [BusinessController::class, 'today'])->name('dashboard.today');
            Route::post('dashboard/daily-idea/seen', [BusinessController::class, 'dailyIdeaSeen'])->name('dashboard.daily-idea.seen');
            Route::post('setup/complete', [BusinessController::class, 'completeSetup'])->name('setup.complete');

            // Settings → availability: close for a while / reopen / pause orders.
            Route::post('close', [AvailabilityController::class, 'close'])->name('close');
            Route::post('reopen', [AvailabilityController::class, 'reopen'])->name('reopen');
            Route::put('orders-paused', [AvailabilityController::class, 'pauseOrders'])->name('orders-paused');
            Route::put('online-pay', [AvailabilityController::class, 'onlinePay'])->name('online-pay');

            // Analytics (document/phase/07 §Analytics, Milestone 12)
            Route::get('analytics', [AnalyticsController::class, 'index'])->name('analytics');

            // AI assistant (vendor app): ideas and copy, on plans with the module.
            Route::get('ai', [AiController::class, 'show'])->name('ai.show');
            Route::post('ai/generate', [AiController::class, 'generate'])
                ->middleware('throttle:20,1')
                ->name('ai.generate');

            // AI Sales Manager + Customer Growth Advisor (plan module ai_assistant via the `ai` section).
            Route::get('ai/advisor', [AiAdvisorController::class, 'index'])->name('ai.advisor.index');
            Route::post('ai/advisor/refresh', [AiAdvisorController::class, 'refresh'])
                ->middleware('throttle:6,1')
                ->name('ai.advisor.refresh');
            Route::post('ai/advisor/{uuid}/approve', [AiAdvisorController::class, 'approve'])
                ->middleware('throttle:20,1')
                ->name('ai.advisor.approve');
            Route::post('ai/advisor/{uuid}/dismiss', [AiAdvisorController::class, 'dismiss'])->name('ai.advisor.dismiss');

            // AI sales manager bubble: free tips for every shop (no AI call) and
            // rationed nudges. Outside the `ai` section on purpose — shops without
            // the module still see it (with an "unlock" prompt).
            Route::get('coach', [AiCoachController::class, 'show'])
                ->middleware('throttle:30,1')
                ->name('coach.show');
            Route::post('coach/nudge', [AiCoachController::class, 'nudge'])
                ->middleware('throttle:30,1')
                ->name('coach.nudge');

            // AI menu scan: photos / PDF of the menu → dishes to review → products.
            // Every shop gets it (it is how a new shop fills its menu); own monthly cap.
            Route::get('menu-scan', [MenuScanController::class, 'show'])->name('menu-scan.show');
            Route::post('menu-scan', [MenuScanController::class, 'scan'])
                ->middleware('throttle:6,1')
                ->name('menu-scan.scan');
            Route::post('menu-scan/import', [MenuScanController::class, 'import'])
                ->middleware('throttle:10,1')
                ->name('menu-scan.import');

            // Followers — the customers who followed this shop.
            Route::get('followers', [FollowerController::class, 'index'])->name('followers.index');

            // Subscription & billing (document/phase/14, Milestone 13)
            Route::get('subscription', [SubscriptionController::class, 'index'])->name('subscription.show');
            Route::post('subscription', [SubscriptionController::class, 'store'])->name('subscription.store');
            Route::post('subscription/cancel', [SubscriptionController::class, 'cancel'])->name('subscription.cancel');
            Route::get('invoices', [SubscriptionController::class, 'invoices'])->name('invoices');

            // Razorpay checkout for paid plans. Rate-limited harder than the rest
            // of the API: each call creates a real order at the gateway.
            Route::post('subscription/checkout', [SubscriptionPaymentController::class, 'checkout'])
                ->middleware('throttle:10,1')
                ->name('subscription.checkout');
            Route::post('subscription/verify', [SubscriptionPaymentController::class, 'verify'])
                ->middleware('throttle:20,1')
                ->name('subscription.verify');
            Route::post('subscription/payment-failed', [SubscriptionPaymentController::class, 'failed'])
                ->middleware('throttle:20,1')
                ->name('subscription.payment-failed');

            // AI add-on packs (owner only): extra AI answers bought with Razorpay.
            Route::get('ai-credits', [AiCreditController::class, 'show'])->name('ai-credits.show');
            Route::post('ai-credits/checkout', [AiCreditController::class, 'checkout'])
                ->middleware('throttle:10,1')
                ->name('ai-credits.checkout');
            Route::post('ai-credits/verify', [AiCreditController::class, 'verify'])
                ->middleware('throttle:20,1')
                ->name('ai-credits.verify');

            // Personal link — store mode, free and never expiring: just a switch.
            Route::get('personal-link', [PersonalLinkController::class, 'show'])->name('personal-link.show');
            // Bank account for direct payouts (Razorpay Route). Owner only.
            Route::get('payout-account', [PayoutAccountController::class, 'show'])->name('payout-account.show');
            Route::post('payout-account', [PayoutAccountController::class, 'store'])
                ->middleware('throttle:6,1')->name('payout-account.store');
            Route::post('payout-account/refresh', [PayoutAccountController::class, 'refresh'])
                ->middleware('throttle:10,1')->name('payout-account.refresh');
            Route::put('personal-link', [PersonalLinkController::class, 'update'])->name('personal-link.update');

            Route::post('gallery', [BusinessGalleryController::class, 'store'])->name('gallery.store');
            Route::delete('gallery/{uuid}', [BusinessGalleryController::class, 'destroy'])->name('gallery.destroy');

            // Category requests — owner asks admin to add a missing category (Phase 7.1)
            Route::get('category-requests', [OwnerCategoryRequestController::class, 'index'])->name('category-requests.index');
            Route::post('category-requests', [OwnerCategoryRequestController::class, 'store'])->name('category-requests.store');

            // Menu sections (Phase 7.2) — declare literal `reorder` before {uuid}
            Route::get('product-categories', [ProductCategoryController::class, 'index'])->name('product-categories.index');
            Route::post('product-categories', [ProductCategoryController::class, 'store'])->name('product-categories.store');
            Route::patch('product-categories/reorder', [ProductCategoryController::class, 'reorder'])->name('product-categories.reorder');
            Route::put('product-categories/{uuid}', [ProductCategoryController::class, 'update'])->name('product-categories.update');
            Route::delete('product-categories/{uuid}', [ProductCategoryController::class, 'destroy'])->name('product-categories.destroy');

            // Products (Phase 7.2)
            Route::get('products', [ProductController::class, 'index'])->name('products.index');
            Route::post('products', [ProductController::class, 'store'])->name('products.store');
            Route::patch('products/reorder', [ProductController::class, 'reorder'])->name('products.reorder');
            // The menu as Excel / PDF, and the Excel back in (check first, then apply).
            Route::post('products/export', [ProductSheetController::class, 'export'])->middleware('throttle:20,1')->name('products.export');
            Route::post('products/import', [ProductSheetController::class, 'import'])->middleware('throttle:20,1')->name('products.import');
            Route::post('products/{uuid}', [ProductController::class, 'update'])->name('products.update'); // POST + _method for multipart
            Route::put('products/{uuid}', [ProductController::class, 'update']);
            Route::delete('products/{uuid}', [ProductController::class, 'destroy'])->name('products.destroy');
            Route::patch('products/{uuid}/toggle', [ProductController::class, 'toggle'])->name('products.toggle');
            Route::post('products/{uuid}/images', [ProductController::class, 'addImage'])->name('products.images.store');
            Route::delete('products/{uuid}/images/{imageUuid}', [ProductController::class, 'removeImage'])->name('products.images.destroy');

            // Combos (Phase 7.3)
            Route::get('combos', [ComboController::class, 'index'])->name('combos.index');
            Route::post('combos', [ComboController::class, 'store'])->name('combos.store');
            Route::post('combos/{uuid}', [ComboController::class, 'update'])->name('combos.update'); // POST + _method for multipart
            Route::put('combos/{uuid}', [ComboController::class, 'update']);
            Route::delete('combos/{uuid}', [ComboController::class, 'destroy'])->name('combos.destroy');

            // Customer wallet-token lookup at the counter (Phase 7.3)
            Route::post('token/lookup', [TokenLookupController::class, 'lookup'])->name('token.lookup');

            // Order queue (Phase 7.5) — polled by the dashboard; owner drives status
            Route::get('orders', [OwnerOrderController::class, 'index'])->name('orders.index');
            // Walk-in orders taken at the counter (vendor app).
            Route::post('orders', [OwnerOrderController::class, 'store'])->name('orders.store');
            Route::post('orders/quote', [OwnerOrderController::class, 'quote'])->name('orders.quote');
            Route::get('walk-ins', [OwnerOrderController::class, 'walkIns'])->name('walk-ins');
            // Payments to the shop's own UPI: check the bank, then say so.
            Route::get('orders/upi-checks', [OwnerOrderController::class, 'upiChecks'])->name('orders.upi-checks');
            Route::post('orders/upi-checks', [OwnerOrderController::class, 'answerUpi'])->middleware('throttle:60,1')->name('orders.upi-checks.answer');
            // Many paid orders at once, after a rush.
            Route::post('orders/complete', [OwnerOrderController::class, 'completeMany'])->middleware('throttle:20,1')->name('orders.complete');
            Route::patch('orders/{uuid}/status', [OwnerOrderController::class, 'status'])->name('orders.status');
            // POS: move to another table, change quantities, add items.
            Route::patch('orders/{uuid}', [OwnerOrderController::class, 'update'])->name('orders.update');
            // Kitchen screen: queued -> preparing -> ready, and the shop's switch.
            Route::patch('orders/{uuid}/kitchen', [OwnerOrderController::class, 'kitchen'])->name('orders.kitchen');
            Route::post('orders/{uuid}/kitchen/seen', [OwnerOrderController::class, 'kitchenSeen'])->name('orders.kitchen.seen');
            Route::post('orders/{uuid}/cancel-kot', [OwnerOrderController::class, 'cancelKot'])->name('orders.cancel-kot');
            Route::patch('orders/{uuid}/timer', [OwnerOrderController::class, 'timer'])->name('orders.timer');
            // Suggestions the shop sets up once.
            Route::get('upsell', [UpsellSetupController::class, 'show'])->name('upsell.show');
            Route::put('upsell', [UpsellSetupController::class, 'update'])->name('upsell.update');
            // Tables joined: one bill takes another's items. Split: some items to a new bill.
            Route::post('orders/{uuid}/merge', [OwnerOrderController::class, 'merge'])->name('orders.merge');
            Route::post('orders/{uuid}/split', [OwnerOrderController::class, 'split'])->name('orders.split');
            // Payment message on WhatsApp: the shop's choice and the send button.
            Route::get('payment-message', [PaymentMessageController::class, 'show'])->name('payment-message.show');
            Route::put('payment-message', [PaymentMessageController::class, 'update'])->name('payment-message.update');
            Route::post('orders/{uuid}/payment-message', [PaymentMessageController::class, 'send'])->middleware('throttle:20,1')->name('orders.payment-message');
            Route::get('orders/{uuid}/final-bill', [PaymentMessageController::class, 'finalBillPreview'])->name('orders.final-bill.preview');
            Route::post('orders/{uuid}/final-bill', [PaymentMessageController::class, 'finalBill'])->middleware('throttle:30,1')->name('orders.final-bill');
            Route::post('final-bill/customer', [PaymentMessageController::class, 'finalBillCustomer'])->middleware('throttle:60,1')->name('orders.final-bill.customer');
            // Khata (udhaar book) — literal `entries` before {phone}.
            Route::get('khata', [KhataController::class, 'index'])->name('khata.index');
            Route::delete('khata/entries/{uuid}', [KhataController::class, 'destroy'])->name('khata.destroy');
            Route::get('khata/{phone}', [KhataController::class, 'show'])->name('khata.show');
            Route::post('khata/{phone}', [KhataController::class, 'store'])->name('khata.store');
            Route::get('kitchen', [KitchenController::class, 'index'])->name('kitchen.index');
            Route::put('kitchen', [KitchenController::class, 'setting'])->name('kitchen.setting');
            // Ring this phone with a sample new-order alert.
            Route::post('order-alerts/test', [OrderAlertController::class, 'test'])
                ->middleware('throttle:5,1')
                ->name('order-alerts.test');

            // Service modes + delivery fee (Phase 7.6 — table/service layer)
            Route::get('service-settings', [ServiceSettingController::class, 'show'])->name('service-settings.show');
            Route::put('service-settings', [ServiceSettingController::class, 'update'])->name('service-settings.update');
            // Cash, the shop's own UPI, Listee Pay, and the second order on one bill. Owner only.
            Route::get('pay-ways', [PayWaysController::class, 'show'])->name('pay-ways.show');
            Route::put('pay-ways', [PayWaysController::class, 'update'])->name('pay-ways.update');
            Route::put('upi', [PayWaysController::class, 'saveUpi'])->middleware('throttle:10,1')->name('upi.update');

            // Dining tables (Phase 7.6) — literal `reorder` before {uuid}
            Route::get('tables', [TableController::class, 'index'])->name('tables.index');
            Route::get('tables/live', [TableController::class, 'live'])->name('tables.live');
            // The shop's places (Cafe, Rooftop…), added once and picked per table.
            Route::get('tables/areas', [TableController::class, 'areas'])->name('tables.areas');
            Route::post('tables/areas', [TableController::class, 'storeArea'])->name('tables.areas.store');
            Route::delete('tables/areas/{uuid}', [TableController::class, 'destroyArea'])->name('tables.areas.destroy');
            // Table booking: the shop's rules, floor plan and bookings.
            Route::get('booking/settings', [TableBookingAdminController::class, 'settings'])->name('booking.settings');
            Route::put('booking/settings', [TableBookingAdminController::class, 'updateSettings'])->name('booking.settings.update');
            Route::get('booking/floor', [TableBookingAdminController::class, 'floor'])->name('booking.floor');
            Route::put('booking/floor', [TableBookingAdminController::class, 'saveFloor'])->name('booking.floor.update');
            Route::get('bookings', [TableBookingAdminController::class, 'index'])->name('bookings.index');
            Route::post('bookings', [TableBookingAdminController::class, 'store'])->name('bookings.store');
            Route::patch('bookings/{uuid}', [TableBookingAdminController::class, 'update'])->name('bookings.update');
            // Custom cakes: rates and rules, design gallery, cake orders.
            Route::get('cakes/settings', [CakeAdminController::class, 'settings'])->name('cakes.settings');
            Route::put('cakes/settings', [CakeAdminController::class, 'updateSettings'])->name('cakes.settings.update');
            Route::get('cakes/designs', [CakeAdminController::class, 'designs'])->name('cakes.designs');
            Route::post('cakes/designs', [CakeAdminController::class, 'storeDesign'])->name('cakes.designs.store');
            Route::post('cakes/designs/{uuid}', [CakeAdminController::class, 'updateDesign'])->name('cakes.designs.update');
            Route::delete('cakes/designs/{uuid}', [CakeAdminController::class, 'destroyDesign'])->name('cakes.designs.destroy');
            Route::get('cake-orders', [CakeAdminController::class, 'index'])->name('cake-orders.index');
            Route::get('cake-orders/{uuid}', [CakeAdminController::class, 'show'])->name('cake-orders.show');
            Route::patch('cake-orders/{uuid}', [CakeAdminController::class, 'update'])->name('cake-orders.update');
            Route::post('cake-orders/{uuid}/photo', [CakeAdminController::class, 'photo'])->name('cake-orders.photo');
            Route::post('tables', [TableController::class, 'store'])->name('tables.store');
            Route::patch('tables/reorder', [TableController::class, 'reorder'])->name('tables.reorder');
            Route::put('tables/{uuid}', [TableController::class, 'update'])->name('tables.update');
            Route::delete('tables/{uuid}', [TableController::class, 'destroy'])->name('tables.destroy');

            // Promotions — "Grow Sales" engine (Phase 7.2b)
            // Grow page: what is running, use counts, stop (grow_sales module).
            Route::get('grow', [GrowController::class, 'index'])->name('grow.index');
            Route::post('grow/stop', [GrowController::class, 'stop'])->name('grow.stop');
            Route::post('grow/better-luck', [GrowController::class, 'betterLuck'])->name('grow.better-luck');
            Route::post('grow/spin-again', [GrowController::class, 'spinAgain'])->name('grow.spin-again');

            Route::get('promotions', [PromotionController::class, 'index'])->name('promotions.index');
            Route::post('promotions', [PromotionController::class, 'store'])->name('promotions.store');
            Route::put('promotions/{uuid}', [PromotionController::class, 'update'])->name('promotions.update');
            Route::patch('promotions/{uuid}/status', [PromotionController::class, 'status'])->name('promotions.status');
            Route::post('promotions/{uuid}/repeat', [PromotionController::class, 'repeat'])->name('promotions.repeat');
            // The games: spin and Food Tower, their prizes and winners (spin_rewards module).
            Route::get('games', [BusinessGameController::class, 'index'])->name('games.index');
            Route::get('games/{game}', [BusinessGameController::class, 'show'])->name('games.show');
            Route::post('games/{game}/start', [BusinessGameController::class, 'start'])->middleware('throttle:20,1')->name('games.start');
            Route::post('games/{game}/stop', [BusinessGameController::class, 'stop'])->name('games.stop');
            Route::post('games/{game}/keep', [BusinessGameController::class, 'keep'])->name('games.keep');
            Route::post('games/off-day', [BusinessGameController::class, 'offDay'])->name('games.off-day');

            // Rewards & coupons — one setup screen.
            Route::get('rewards', [RewardController::class, 'show'])->name('rewards.show');
            Route::put('rewards', [RewardController::class, 'update'])->name('rewards.update');
            Route::get('rewards/customers', [RewardController::class, 'customers'])->name('rewards.customers');
            Route::post('coupons', [RewardController::class, 'storeCoupon'])->name('coupons.store');
            Route::put('coupons/{uuid}', [RewardController::class, 'updateCoupon'])->name('coupons.update');
            Route::delete('coupons/{uuid}', [RewardController::class, 'destroyCoupon'])->name('coupons.destroy');
            Route::delete('promotions/{uuid}', [PromotionController::class, 'destroy'])->name('promotions.destroy');

            // Notify customers (push to followers / past customers, plan-capped).
            Route::get('push', [PushCampaignController::class, 'show'])->name('push.show');
            Route::get('push/customers', [PushCampaignController::class, 'customers'])->name('push.customers');
            Route::get('push/{uuid}/recipients', [PushCampaignController::class, 'recipients'])->name('push.recipients');
            Route::post('push', [PushCampaignController::class, 'store'])
                ->middleware('throttle:10,1')->name('push.store');

            // WhatsApp offers: admin-approved templates sent to the shop's customers (plan-capped).
            Route::get('whatsapp', [WhatsAppCampaignController::class, 'show'])->name('whatsapp.show');
            Route::get('whatsapp/people', [WhatsAppCampaignController::class, 'people'])->name('whatsapp.people');
            Route::post('whatsapp/drafts', [WhatsAppCampaignController::class, 'saveDraft'])->name('whatsapp.drafts.store');
            Route::put('whatsapp/drafts/{uuid}', [WhatsAppCampaignController::class, 'saveDraft'])->name('whatsapp.drafts.update');
            Route::delete('whatsapp/drafts/{uuid}', [WhatsAppCampaignController::class, 'deleteDraft'])->name('whatsapp.drafts.destroy');
            Route::get('whatsapp/report', [WhatsAppCampaignController::class, 'report'])->name('whatsapp.report');
            Route::get('whatsapp/report/{uuid}', [WhatsAppCampaignController::class, 'detail'])->name('whatsapp.report.show');
            // The shop's WhatsApp balance: recharge packs, test message, message status (owner only).
            Route::prefix('whatsapp')->name('whatsapp-wallet.')->controller(WhatsAppWalletController::class)->group(function (): void {
                Route::get('wallet', 'show')->name('show');
                Route::post('wallet/checkout', 'checkout')->middleware('throttle:10,1')->name('checkout');
                Route::post('wallet/verify', 'verify')->middleware('throttle:20,1')->name('verify');
                Route::post('test', 'test')->middleware('throttle:5,1')->name('test');
                Route::get('messages', 'messages')->name('messages');
            });
            // Next-visit offer: the paid bill + a one-time code on WhatsApp after every POS bill.
            Route::get('whatsapp/next-visit', [NextVisitController::class, 'show'])->name('whatsapp.next-visit.show');
            Route::put('whatsapp/next-visit', [NextVisitController::class, 'update'])->name('whatsapp.next-visit.update');
            Route::post('whatsapp', [WhatsAppCampaignController::class, 'store'])
                ->middleware('throttle:5,1')->name('whatsapp.store');

            Route::get('qr', [QrController::class, 'show'])->name('qr.show');
            Route::post('qr/download', [QrController::class, 'download'])->name('qr.download');

            // Offers (document/phase/11 §Offer Endpoints)
            Route::get('offers/suggestions', [OfferController::class, 'suggestions'])->name('offers.suggestions');
            Route::get('offers', [OfferController::class, 'index'])->name('offers.index');
            Route::post('offers', [OfferController::class, 'store'])->name('offers.store');
            Route::put('offers/{uuid}', [OfferController::class, 'update'])->name('offers.update');
            Route::delete('offers/{uuid}', [OfferController::class, 'destroy'])->name('offers.destroy');
            Route::patch('offers/{uuid}/status', [OfferController::class, 'status'])->name('offers.status');

            // Redemption (document/phase/11 §Redemption)
            Route::post('redeem/verify', [RedemptionController::class, 'verify'])->name('redeem.verify');
            Route::post('redeem', [RedemptionController::class, 'redeem'])->name('redeem');
            // Every offer customers got, ticked off when they take it.
            Route::get('customer-offers', [RedemptionController::class, 'offers'])->name('redeem.offers');
            Route::post('customer-offers/find', [RedemptionController::class, 'find'])->middleware('throttle:30,1')->name('redeem.offers.find');
            Route::post('customer-offers/{uuid}/taken', [RedemptionController::class, 'taken'])->name('redeem.offers.taken');
            Route::get('redemptions', [RedemptionController::class, 'history'])->name('redemptions');

            // Reviews — owner reads & replies (Phase 1)
            Route::get('reviews', [OwnerReviewController::class, 'index'])->name('reviews.index');
            Route::post('reviews/{uuid}/reply', [OwnerReviewController::class, 'reply'])->name('reviews.reply');
            Route::patch('reviews/{uuid}/visibility', [OwnerReviewController::class, 'visibility'])->name('reviews.visibility');

            // Shop Reels — short videos or photo reels shown on the customer home
            Route::get('reels', [ReelController::class, 'index'])->name('reels.index');
            Route::post('reels', [ReelController::class, 'store'])
                ->middleware('throttle:20,1')
                ->name('reels.store');
            Route::patch('reels/{uuid}/visibility', [ReelController::class, 'visibility'])->name('reels.visibility');
            Route::delete('reels/{uuid}', [ReelController::class, 'destroy'])->name('reels.destroy');

            // GST billing settings, day-end report, cash drawer, day close.
            Route::get('billing', [BillingController::class, 'show'])->name('billing.show');
            Route::put('billing', [BillingController::class, 'update'])->name('billing.update');
            Route::get('billing/gst-month', [BillingController::class, 'gstMonth'])->name('billing.gst-month');
            // The printed bill's layout: every plan prints bills, so it is outside "billing".
            Route::put('bill-design', [BillingController::class, 'saveDesign'])->name('bill-design.update');

            // Raw stock: raw materials, recipes, purchases, wastage, counts and usage.
            Route::prefix('raw-materials')->name('raw-materials.')->controller(RawMaterialController::class)->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::get('report', 'report')->name('report');
                Route::post('purchases', 'purchase')->name('purchase');
                Route::get('recipes', 'recipes')->name('recipes');
                Route::get('recipes/{product}', 'recipe')->name('recipe');
                Route::put('recipes/{product}', 'saveRecipe')->name('recipe.update');
                Route::delete('movements/{uuid}', 'undo')->name('movements.undo');
                Route::put('{uuid}', 'update')->name('update');
                Route::delete('{uuid}', 'destroy')->name('destroy');
                Route::get('{uuid}/movements', 'movements')->name('movements');
                Route::post('{uuid}/movements', 'addMovement')->name('movements.store');
            });
            Route::get('day-report', [DayReportController::class, 'show'])->name('day-report');
            Route::get('sales-report', [SalesReportController::class, 'show'])->name('sales-report');
            // Reports & history: every money entry with filters, day by day, PDF / Excel.
            Route::get('reports/history', [ReportHistoryController::class, 'history'])->name('reports.history');
            Route::post('reports/export', [ReportHistoryController::class, 'export'])->middleware('throttle:20,1')->name('reports.export');
            Route::post('reports/pack', [ReportPackController::class, 'export'])->middleware('throttle:40,1')->name('reports.pack');
            Route::post('reports/hide', [ReportHistoryController::class, 'hide'])->middleware('throttle:60,1')->name('reports.hide');
            Route::get('listee-pay', [ListeePayController::class, 'index'])->name('listee-pay.index');
            Route::post('listee-pay/export', [ListeePayController::class, 'export'])->middleware('throttle:20,1')->name('listee-pay.export');
            Route::get('day-close', [DayReportController::class, 'index'])->name('day-close.index');
            Route::post('day-close', [DayReportController::class, 'close'])->name('day-close.store');
            Route::post('cash-movements', [DayReportController::class, 'storeMovement'])->name('cash-movements.store');
            Route::delete('cash-movements/{uuid}', [DayReportController::class, 'destroyMovement'])->name('cash-movements.destroy');

            // Staff & roles.
            Route::get('staff', [StaffController::class, 'index'])->name('staff.index');
            // Today's code for staff signing in on the web: the owner's only.
            Route::get('staff/day-code', [StaffController::class, 'dayCode'])->name('staff.day-code');
            Route::post('staff', [StaffController::class, 'store'])->name('staff.store');
            Route::put('staff/{uuid}', [StaffController::class, 'update'])->name('staff.update');
            Route::delete('staff/{uuid}', [StaffController::class, 'destroy'])->name('staff.destroy');

            // Attendance — literal paths before the {staff}/{date} wildcard.
            Route::post('attendance/punch', [AttendanceController::class, 'punch'])
                ->middleware('throttle:20,1')->name('attendance.punch');
            Route::post('attendance/kiosk', [AttendanceController::class, 'kiosk'])
                ->middleware('throttle:30,1')->name('attendance.kiosk');
            Route::get('attendance', [AttendanceController::class, 'day'])->name('attendance.day');
            Route::get('attendance/month', [AttendanceController::class, 'month'])->name('attendance.month');
            Route::get('attendance/me', [AttendanceController::class, 'me'])->name('attendance.me');
            Route::get('attendance/settings', [AttendanceController::class, 'settings'])->name('attendance.settings');
            Route::put('attendance/settings', [AttendanceController::class, 'updateSettings'])->name('attendance.settings.update');
            Route::get('attendance/photo/{uuid}/{which}', [AttendanceController::class, 'photo'])
                ->where('which', 'in|out')->name('attendance.photo');
            Route::put('attendance/{staff}/{date}', [AttendanceController::class, 'mark'])->name('attendance.mark');

            // Owner alerts.
            Route::get('alerts', [AlertController::class, 'index'])->name('alerts.index');
            Route::post('alerts/read', [AlertController::class, 'read'])->name('alerts.read');
            Route::get('alerts/settings', [AlertController::class, 'settings'])->name('alerts.settings');
            Route::put('alerts/settings', [AlertController::class, 'updateSettings'])->name('alerts.settings.update');

            // Customer book — the shop's own customers, kept by mobile number
            Route::get('customers', [OwnerCustomerController::class, 'index'])->name('customers.index');
            Route::post('customers', [OwnerCustomerController::class, 'store'])->name('customers.store');
            Route::put('customers/{uuid}', [OwnerCustomerController::class, 'update'])->name('customers.update');
            Route::delete('customers/{uuid}', [OwnerCustomerController::class, 'destroy'])->name('customers.destroy');

            // Loyalty (Listee Coins) config — earn rates + reward tiers (Phase 2)
            Route::get('loyalty', [LoyaltyController::class, 'show'])->name('loyalty.show');
            Route::put('loyalty', [LoyaltyController::class, 'update'])->name('loyalty.update');
            Route::post('loyalty/rewards', [LoyaltyController::class, 'storeReward'])->name('loyalty.rewards.store');
            Route::put('loyalty/rewards/{uuid}', [LoyaltyController::class, 'updateReward'])->name('loyalty.rewards.update');
            Route::delete('loyalty/rewards/{uuid}', [LoyaltyController::class, 'destroyReward'])->name('loyalty.rewards.destroy');
        });

    // Super Admin panel (document/phase/14, Milestone 14)
    Route::middleware(['auth:sanctum', 'active', 'role:admin'])
        ->prefix('admin')
        ->name('admin.')
        ->group(function (): void {
            Route::get('dashboard', [AdminDashboardController::class, 'index'])->name('dashboard');
            Route::get('fraud', [AdminDashboardController::class, 'fraud'])->name('fraud');
            // The wheel and the games of all shops, and who won what.
            Route::get('plays', [AdminPlayController::class, 'index'])->name('plays.index');
            Route::get('plays/{uuid}', [AdminPlayController::class, 'show'])->name('plays.show');
            // Listee Loot: on or off per shop, and its language.
            Route::get('loot', [AdminLootController::class, 'index'])->name('loot.index');
            Route::put('loot/shops', [AdminLootController::class, 'shops'])->name('loot.shops');
            Route::put('loot/language', [AdminLootController::class, 'language'])->name('loot.language');

            // The admin's own sign-in mobile and PIN.
            Route::post('account/sign-in', [AdminAccountController::class, 'update'])
                ->middleware('throttle:10,1')
                ->name('account.sign-in');

            // Business management
            Route::get('businesses', [AdminBusinessController::class, 'index'])->name('businesses.index');

            // Business Import Engine (SPEC-011) — literal paths BEFORE the
            // {uuid} wildcard so "import" is never parsed as a business id.
            // Rate-limited to guard the upstream Google Places quota.
            Route::post('businesses/import/preview', [BusinessImportController::class, 'preview'])
                ->middleware('throttle:20,1')->name('businesses.import.preview');
            Route::post('businesses/import', [BusinessImportController::class, 'import'])
                ->middleware('throttle:20,1')->name('businesses.import');
            Route::get('businesses/import/logs', [BusinessImportController::class, 'logs'])->name('businesses.import.logs');

            Route::get('businesses/{uuid}', [AdminBusinessController::class, 'show'])->name('businesses.show');
            Route::put('businesses/{uuid}', [AdminBusinessController::class, 'update'])->name('businesses.update');
            Route::post('businesses/{uuid}/image', [AdminBusinessController::class, 'uploadImage'])->name('businesses.image');
            Route::patch('businesses/{uuid}/status', [AdminBusinessController::class, 'updateStatus'])->name('businesses.status');
            Route::patch('businesses/{uuid}/verify', [AdminBusinessController::class, 'verify'])->name('businesses.verify');
            Route::patch('businesses/{uuid}/feature', [AdminBusinessController::class, 'feature'])->name('businesses.feature');
            Route::post('businesses/{uuid}/reset-owner-pin', [AdminBusinessController::class, 'resetOwnerPin'])->middleware('throttle:10,1')->name('businesses.reset-owner-pin');
            Route::post('businesses/{uuid}/welcome', [AdminBusinessController::class, 'sendWelcome'])->middleware('throttle:20,1')->name('businesses.welcome');

            // Master category management (Phase 7.1)
            Route::get('categories', [AdminCategoryController::class, 'index'])->name('categories.index');
            Route::post('categories', [AdminCategoryController::class, 'store'])->name('categories.store');
            Route::patch('categories/reorder', [AdminCategoryController::class, 'reorder'])->name('categories.reorder');
            Route::post('categories/{uuid}', [AdminCategoryController::class, 'update'])->name('categories.update'); // POST + _method for multipart
            Route::put('categories/{uuid}', [AdminCategoryController::class, 'update']);
            Route::patch('categories/{uuid}/visibility', [AdminCategoryController::class, 'visibility'])->name('categories.visibility');
            Route::delete('categories/{uuid}', [AdminCategoryController::class, 'destroy'])->name('categories.destroy');

            // Owner category requests moderation (Phase 7.1)
            Route::get('category-requests', [AdminCategoryRequestController::class, 'index'])->name('category-requests.index');
            Route::patch('category-requests/{uuid}/approve', [AdminCategoryRequestController::class, 'approve'])->name('category-requests.approve');
            Route::patch('category-requests/{uuid}/reject', [AdminCategoryRequestController::class, 'reject'])->name('category-requests.reject');

            // Customer management
            Route::get('customers', [AdminCustomerController::class, 'index'])->name('customers.index');
            Route::get('customers/{uuid}', [AdminCustomerController::class, 'show'])->name('customers.show');
            Route::patch('customers/{uuid}/status', [AdminCustomerController::class, 'updateStatus'])->name('customers.status');
            Route::patch('customers/{uuid}/demo', [AdminCustomerController::class, 'setDemo'])->name('customers.demo');
            Route::post('customers/{uuid}/reset-pin', [AdminCustomerController::class, 'resetPin'])
                ->middleware('throttle:10,1')
                ->name('customers.reset-pin');

            // Offer oversight + review moderation
            Route::get('offers', [AdminOfferController::class, 'index'])->name('offers.index');
            Route::patch('offers/{uuid}/status', [AdminOfferController::class, 'updateStatus'])->name('offers.status');
            Route::get('reviews', [AdminReviewController::class, 'index'])->name('reviews.index');
            Route::patch('reviews/{uuid}/status', [AdminReviewController::class, 'updateStatus'])->name('reviews.status');

            // Plans & subscriptions
            Route::get('revenue', [RevenueController::class, 'index'])->name('revenue.index');
            // Per-use module charges (GST billing per bill, staff/attendance per staff a month).
            Route::get('module-usage', [ModuleUsageController::class, 'index'])->name('module-usage.index');
            Route::get('plans', [AdminPlanController::class, 'index'])->name('plans.index');
            Route::post('plans', [AdminPlanController::class, 'store'])->name('plans.store');
            Route::patch('plans/{key}', [AdminPlanController::class, 'update'])->name('plans.update');

            // Gateway payments + refunds (refund policy enforcement)
            // Every customer order across shops, with its payment trail.
            Route::get('orders', [AdminOrderController::class, 'index'])->name('orders.index');
            Route::get('payments', [AdminPaymentController::class, 'index'])->name('payments.index');

            // Personal links: which shops have theirs switched on.
            Route::get('personal-links', [\App\Http\Controllers\Api\V1\Admin\PersonalLinkController::class, 'index'])->name('personal-links.index');
            Route::post('payments/{uuid}/refund', [AdminPaymentController::class, 'refund'])->name('payments.refund');

            // Broadcast notifications
            Route::post('broadcast', [BroadcastController::class, 'store'])->name('broadcast');
            Route::get('broadcast', [BroadcastController::class, 'index'])->name('broadcast.index');
            Route::get('broadcast/preview', [BroadcastController::class, 'preview'])->name('broadcast.preview');

            // Insight pages: subscriptions, vendor health, QR scans.
            Route::get('subscriptions', [InsightsController::class, 'subscriptions'])->name('subscriptions.index');
            Route::get('vendor-health', [InsightsController::class, 'vendorHealth'])->name('vendor-health');
            Route::get('qr-scans', [InsightsController::class, 'qrScans'])->name('qr-scans');
            Route::get('enquiries', [EnquiryController::class, 'index'])->name('enquiries.index');
            Route::patch('enquiries/{uuid}', [EnquiryController::class, 'update'])->name('enquiries.update');

            // Homepage advertisement banners
            Route::get('banners', [\App\Http\Controllers\Api\V1\Admin\BannerController::class, 'index'])->name('banners.index');
            Route::post('banners', [\App\Http\Controllers\Api\V1\Admin\BannerController::class, 'store'])->name('banners.store');
            Route::patch('banners/reorder', [\App\Http\Controllers\Api\V1\Admin\BannerController::class, 'reorder'])->name('banners.reorder');
            Route::post('banners/{uuid}', [\App\Http\Controllers\Api\V1\Admin\BannerController::class, 'update'])->name('banners.update'); // POST + _method for multipart
            Route::put('banners/{uuid}', [\App\Http\Controllers\Api\V1\Admin\BannerController::class, 'update']);
            Route::patch('banners/{uuid}/toggle', [\App\Http\Controllers\Api\V1\Admin\BannerController::class, 'toggle'])->name('banners.toggle');
            Route::delete('banners/{uuid}', [\App\Http\Controllers\Api\V1\Admin\BannerController::class, 'destroy'])->name('banners.destroy');

            // Feature flags + platform settings + CMS
            Route::get('feature-flags', [FeatureFlagController::class, 'index'])->name('flags.index');
            Route::patch('feature-flags/{key}', [FeatureFlagController::class, 'update'])->name('flags.update');
            // Menu position: arrange the vendor web sidebar.
            Route::get('owner-menu-layout', [OwnerMenuLayoutController::class, 'show'])->name('owner-menu-layout.show');
            Route::put('owner-menu-layout', [OwnerMenuLayoutController::class, 'update'])->name('owner-menu-layout.update');
            // AI usage (who uses how much), AI add-on packs, ideas per answer.
            Route::prefix('ai')->name('ai.')->controller(AiCreditAdminController::class)->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::put('settings', 'settings')->name('settings');
                Route::post('packs', 'storePack')->name('packs.store');
                Route::patch('packs/{uuid}', 'updatePack')->name('packs.update');
                Route::delete('packs/{uuid}', 'destroyPack')->name('packs.destroy');
                Route::post('credits', 'grant')->name('credits.grant');
            });
            Route::get('settings', [SettingController::class, 'index'])->name('settings.index');
            // The Listee Business phone app's colours + splash time.
            Route::get('vendor-app-theme', [VendorAppThemeController::class, 'show'])->name('vendor-app-theme.show');
            Route::put('vendor-app-theme', [VendorAppThemeController::class, 'update'])->name('vendor-app-theme.update');
            Route::delete('vendor-app-theme', [VendorAppThemeController::class, 'reset'])->name('vendor-app-theme.reset');
            Route::put('settings', [SettingController::class, 'update'])->name('settings.update');

            // WhatsApp through Meta's Cloud API: connection, wallet, templates, automatic messages, message log.
            // Shop payouts (Razorpay Route).
            // Listee Pay settlements: mark shops' online money as sent to their bank.
            Route::get('listee-pay', [ListeePaySettlementController::class, 'index'])->name('listee-pay.index');
            Route::post('listee-pay/settle', [ListeePaySettlementController::class, 'settle'])->name('listee-pay.settle');
            Route::prefix('payouts')->name('payouts.')->controller(PayoutController::class)->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::put('settings', 'settings')->name('settings');
                Route::post('accounts/{business}/refresh', 'refreshAccount')->whereNumber('business')->name('accounts.refresh');
                Route::post('transfers/{uuid}/retry', 'retry')->name('transfers.retry');
                Route::post('transfers/{uuid}/release', 'release')->name('transfers.release');
            });
            Route::prefix('whatsapp')->name('whatsapp.')->controller(WhatsAppController::class)->group(function (): void {
                Route::get('/', 'show')->name('show');
                Route::put('/', 'update')->name('update');
                Route::post('test-connection', 'testConnection')->middleware('throttle:10,1')->name('test-connection');
                Route::post('subscribe', 'subscribe')->middleware('throttle:10,1')->name('subscribe');
                Route::post('wallet', 'wallet')->middleware('throttle:20,1')->name('wallet');
                Route::post('sync', 'sync')->middleware('throttle:10,1')->name('sync');
                // Listee's own greeting to all customers or all shops (e.g. Happy New Year).
                Route::get('broadcasts', [WhatsAppBroadcastController::class, 'index'])->name('broadcasts.index');
                Route::get('broadcasts/preview', [WhatsAppBroadcastController::class, 'preview'])->name('broadcasts.preview');
                Route::post('broadcasts/one', [WhatsAppBroadcastController::class, 'one'])->middleware('throttle:10,1')->name('broadcasts.one');
                Route::post('broadcasts', [WhatsAppBroadcastController::class, 'store'])->middleware('throttle:6,1')->name('broadcasts.store');
                Route::get('messages', 'messages')->name('messages');
                Route::get('shop-billing', [WhatsAppShopBillingController::class, 'show'])->name('shop-billing.show');
                Route::put('shop-billing', [WhatsAppShopBillingController::class, 'update'])->name('shop-billing.update');
                Route::post('packs', [WhatsAppShopBillingController::class, 'storePack'])->name('packs.store');
                Route::patch('packs/{uuid}', [WhatsAppShopBillingController::class, 'updatePack'])->name('packs.update');
                Route::delete('packs/{uuid}', [WhatsAppShopBillingController::class, 'destroyPack'])->name('packs.destroy');
                Route::get('shops', [WhatsAppShopBillingController::class, 'shops'])->name('shops.index');
                Route::get('shops/{uuid}', [WhatsAppShopBillingController::class, 'shop'])->name('shops.show');
                Route::post('shops/{uuid}/credit', [WhatsAppShopBillingController::class, 'credit'])->middleware('throttle:30,1')->name('shops.credit');
                Route::get('inbox', [WhatsAppInboxController::class, 'index'])->name('inbox');
                Route::get('inbox/{phone}', [WhatsAppInboxController::class, 'show'])->name('inbox.show');
                Route::post('inbox/{phone}/reply', [WhatsAppInboxController::class, 'reply'])->middleware('throttle:60,1')->name('inbox.reply');
                Route::get('media/{mediaId}', [WhatsAppInboxController::class, 'media'])->middleware('throttle:60,1')->name('media');
                Route::post('templates', 'storeTemplate')->middleware('throttle:20,1')->name('templates.store');
                Route::patch('templates/{uuid}', 'updateTemplate')->name('templates.update');
                Route::delete('templates/{uuid}', 'destroyTemplate')->name('templates.destroy');
                Route::post('templates/{uuid}/test', 'testTemplate')->middleware('throttle:10,1')->name('templates.test');
            });
            Route::post('settings/test-email', [SettingController::class, 'testEmail'])
                ->middleware('throttle:5,1')
                ->name('settings.test-email');
            Route::get('settings/order-sounds', [SettingController::class, 'orderSounds'])->name('settings.order-sounds');
            Route::put('settings/order-sound', [SettingController::class, 'chooseOrderSound'])->name('settings.order-sound.choose');
            Route::post('settings/order-sound', [SettingController::class, 'uploadOrderSound'])->name('settings.order-sound.upload');
            Route::delete('settings/order-sound', [SettingController::class, 'deleteOrderSound'])->name('settings.order-sound.delete');
            Route::post('settings/customer-sound/{kind}', [SettingController::class, 'uploadCustomerSound'])->name('settings.customer-sound.upload');
            Route::delete('settings/customer-sound/{kind}', [SettingController::class, 'deleteCustomerSound'])->name('settings.customer-sound.delete');
            Route::post('settings/app-icon', [SettingController::class, 'uploadAppIcon'])->name('settings.app-icon.upload');
            Route::delete('settings/app-icon', [SettingController::class, 'deleteAppIcon'])->name('settings.app-icon.delete');
            Route::get('cms', [CmsController::class, 'index'])->name('cms.index');
            Route::get('cms/{slug}', [CmsController::class, 'show'])->name('cms.show');
            Route::put('cms/{slug}', [CmsController::class, 'update'])->name('cms.update');
            Route::delete('cms/{slug}', [CmsController::class, 'destroy'])->name('cms.destroy');

            // Audit logs + report exports
            Route::get('audit-logs', [AuditLogController::class, 'index'])->name('audit');
            Route::get('reports/{type}', [ReportController::class, 'export'])->name('reports.export');
        });
});
