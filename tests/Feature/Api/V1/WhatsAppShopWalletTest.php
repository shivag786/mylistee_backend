<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\BusinessStaff;
use App\Models\Payment;
use App\Models\User;
use App\Models\WhatsAppPack;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The shop's WhatsApp balance: admin prices and recharge packs, buying a pack
 * with Razorpay (web, the app's browser page, and the webhook), and the
 * admin's view of every shop's balance and what WhatsApp earns.
 */
class WhatsAppShopWalletTest extends TestCase
{
    use RefreshDatabase;

    private const KEY_SECRET = 'rzp_secret_test';

    private const ORDER_ID = 'order_WA123';

    private const PAYMENT_ID = 'pay_WA123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        config(['razorpay.key_id' => 'rzp_test_key', 'razorpay.key_secret' => self::KEY_SECRET, 'razorpay.webhook_secret' => 'whsec_test']);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    /** @return array{0: User, 1: Business} */
    private function shop(): array
    {
        $owner = User::factory()->businessOwner()->create();

        return [$owner, Business::factory()->create(['owner_id' => $owner->id, 'name' => 'Chai Point'])];
    }

    private function fakeRazorpay(int $amountPaise): void
    {
        Http::fake([
            'api.razorpay.com/v1/orders' => Http::response(['id' => self::ORDER_ID, 'amount' => $amountPaise, 'currency' => 'INR', 'status' => 'created']),
            'api.razorpay.com/v1/payments/*' => Http::response([
                'id' => self::PAYMENT_ID, 'order_id' => self::ORDER_ID, 'amount' => $amountPaise, 'currency' => 'INR', 'status' => 'captured', 'method' => 'upi',
            ]),
        ]);
    }

    private function signature(): string
    {
        return hash_hmac('sha256', self::ORDER_ID.'|'.self::PAYMENT_ID, self::KEY_SECRET);
    }

    public function test_admin_sets_prices_and_packs_and_the_shop_sees_what_they_buy(): void
    {
        $admin = User::factory()->admin()->create();
        $this->as($admin)->putJson('/api/v1/admin/whatsapp/shop-billing', ['shopPrices' => ['utility' => 0.2, 'marketing' => 1.25]])
            ->assertOk()->assertJsonPath('data.prices.utility', 0.2)->assertJsonPath('data.prices.marketing', 1.25)
            ->assertJsonPath('data.shopBilling', true);

        $pack = $this->as($admin)->postJson('/api/v1/admin/whatsapp/packs', ['name' => 'Starter', 'price' => 100, 'credit' => 110, 'tag' => 'Popular'])
            ->assertCreated()->assertJsonPath('data.bonus', 10)->assertJsonPath('data.billMessages', 550)->assertJsonPath('data.offerMessages', 88)
            ->json('data.id');
        $this->as($admin)->postJson('/api/v1/admin/whatsapp/packs', ['name' => 'Hidden', 'price' => 50, 'credit' => 50, 'isActive' => false])->assertCreated();
        $this->as($admin)->postJson('/api/v1/admin/whatsapp/packs', ['name' => 'Bad', 'price' => 0, 'credit' => 50])->assertStatus(422);
        $this->as($admin)->patchJson("/api/v1/admin/whatsapp/packs/{$pack}", ['credit' => 120])->assertOk()->assertJsonPath('data.bonus', 20);

        [$owner] = $this->shop();
        $this->as($owner)->getJson('/api/v1/business/whatsapp/wallet')->assertOk()
            ->assertJsonPath('data.balance', 0)
            ->assertJsonPath('data.prices.utility', 0.2)
            ->assertJsonCount(1, 'data.packs')
            ->assertJsonPath('data.packs.0.name', 'Starter')
            ->assertJsonPath('data.packs.0.billMessages', 600);

        $this->as($admin)->deleteJson("/api/v1/admin/whatsapp/packs/{$pack}")->assertOk();
        $this->assertSame(1, WhatsAppPack::count());
    }

    public function test_the_owner_recharges_on_the_web_once(): void
    {
        $this->fakeRazorpay(9900);
        [$owner, $business] = $this->shop();
        $pack = WhatsAppPack::create(['name' => 'Starter', 'price' => 99, 'credit' => 105]);

        $this->as($owner)->postJson('/api/v1/business/whatsapp/wallet/checkout', ['packId' => $pack->uuid])->assertOk()
            ->assertJsonPath('data.orderId', self::ORDER_ID)->assertJsonPath('data.amount', 9900)->assertJsonPath('data.credit', 105);

        $verify = fn () => $this->as($owner)->postJson('/api/v1/business/whatsapp/wallet/verify', [
            'razorpayOrderId' => self::ORDER_ID, 'razorpayPaymentId' => self::PAYMENT_ID, 'razorpaySignature' => $this->signature(),
        ]);
        $verify()->assertOk()->assertJsonPath('data.credited', 105)->assertJsonPath('data.balance', 105);
        $verify()->assertOk()->assertJsonPath('data.credited', 0)->assertJsonPath('data.balance', 105);

        $this->as($owner)->postJson('/api/v1/business/whatsapp/wallet/verify', [
            'razorpayOrderId' => self::ORDER_ID, 'razorpayPaymentId' => self::PAYMENT_ID, 'razorpaySignature' => 'forged',
        ])->assertStatus(422);

        $this->assertEquals(105.0, (float) $business->fresh()->whatsapp_balance);
        $this->as($owner)->getJson('/api/v1/business/whatsapp/wallet')
            ->assertJsonPath('data.entries.0.kind', 'recharge')->assertJsonPath('data.entries.0.amount', 105);
    }

    public function test_the_app_recharges_through_the_browser_page_or_the_webhook(): void
    {
        $this->fakeRazorpay(19900);
        [$owner, $business] = $this->shop();
        $pack = WhatsAppPack::create(['name' => 'Value', 'price' => 199, 'credit' => 220]);

        $payUrl = $this->as($owner)->postJson('/api/v1/business/whatsapp/wallet/checkout', ['packId' => $pack->uuid])->assertOk()->json('data.payUrl');
        $paymentId = Payment::sole()->uuid;
        $this->assertStringEndsWith("/recharge/{$paymentId}", $payUrl);

        // The page needs no sign-in and shows nothing private.
        $this->app['auth']->forgetGuards();
        $this->withoutToken()->getJson("/api/v1/recharge/{$paymentId}")->assertOk()
            ->assertJsonPath('data.orderId', self::ORDER_ID)->assertJsonPath('data.shop', 'Chai Point')
            ->assertJsonPath('data.prefill.contact', '');

        // The tab closed before verify: the webhook adds it, once.
        $body = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
            'id' => self::PAYMENT_ID, 'order_id' => self::ORDER_ID, 'amount' => 19900, 'status' => 'captured', 'method' => 'upi',
        ]]]]);
        foreach (['captured', 'duplicate'] as $expected) {
            $this->call('POST', '/api/v1/webhooks/razorpay', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'whsec_test'),
            ], $body)->assertOk()->assertJsonPath('data.result', $expected);
        }

        // The page's own verify afterwards adds nothing more.
        $this->postJson("/api/v1/recharge/{$paymentId}/verify", [
            'razorpayOrderId' => self::ORDER_ID, 'razorpayPaymentId' => self::PAYMENT_ID, 'razorpaySignature' => $this->signature(),
        ])->assertOk()->assertJsonPath('data.credited', 0);

        $this->assertEquals(220.0, (float) $business->fresh()->whatsapp_balance);
    }

    public function test_admin_gives_balance_and_sees_every_shop_and_the_earnings(): void
    {
        $admin = User::factory()->admin()->create();
        [, $business] = $this->shop();
        [, $other] = $this->shop();

        $this->as($admin)->postJson("/api/v1/admin/whatsapp/shops/{$business->uuid}/credit", ['amount' => 25, 'note' => 'Free start'])
            ->assertOk()->assertJsonPath('data.balance', 25);
        $this->as($admin)->postJson("/api/v1/admin/whatsapp/shops/{$business->uuid}/credit", ['amount' => -40])
            ->assertOk()->assertJsonPath('data.balance', 0); // never below zero
        $this->as($admin)->postJson("/api/v1/admin/whatsapp/shops/{$business->uuid}/credit", ['amount' => 10])->assertOk();

        $this->as($admin)->getJson('/api/v1/admin/whatsapp/shops?withBalance=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $business->uuid)->assertJsonPath('data.0.balance', 10);
        $this->as($admin)->getJson("/api/v1/admin/whatsapp/shops/{$business->uuid}")->assertOk()
            ->assertJsonPath('data.entries.0.kind', 'credit')->assertJsonPath('data.entries.2.note', 'Free start');
        $this->as($admin)->getJson('/api/v1/admin/whatsapp/shop-billing')->assertOk()
            ->assertJsonPath('data.shopsBalance', 10)->assertJsonPath('data.shopsWithBalance', 1);

        $this->assertSame(3, DB::table('audit_logs')->where('action', 'whatsapp_balance.granted')->count());
        $this->assertEquals(0.0, (float) $other->fresh()->whatsapp_balance);
    }

    public function test_staff_cannot_reach_the_balance(): void
    {
        [$owner] = $this->shop();
        $phone = '98'.random_int(10000000, 99999999);
        $this->as($owner)->postJson('/api/v1/business/staff', ['name' => 'Cashier Ravi', 'phone' => $phone, 'pin' => '4826', 'role' => 'cashier'])->assertCreated();
        $staff = BusinessStaff::where('phone', $phone)->firstOrFail()->user;

        $this->as($staff)->getJson('/api/v1/business/whatsapp/wallet')->assertForbidden();
    }
}
