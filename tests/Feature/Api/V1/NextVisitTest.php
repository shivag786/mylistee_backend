<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\Coupon;
use App\Models\Product;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppPack;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\WhatsAppShopWalletService;
use App\Services\WhatsApp\WhatsAppWalletService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Next-visit offer on WhatsApp after a POS bill, paid from utility credits
 * the admin sells in packs (or the ₹ balance), with the shop's report.
 */
class NextVisitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        Carbon::setTestNow(Carbon::parse('2026-12-16 14:00:00', 'Asia/Kolkata'));
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.'.Str::random(8)]]])]);
        app(WhatsAppSettings::class)->update([
            'enabled' => true,
            'token' => 'meta-token',
            'phoneNumberId' => '1383430401525653',
            'wabaId' => '1080452131420166',
            'shopBilling' => true,
            'shopPrices' => ['utility' => 0.38, 'marketing' => 1.8],
        ]);
        app(WhatsAppWalletService::class)->add(500, 'topup', null, null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    /** @return array{0: User, 1: Business, 2: Product} */
    private function shop(): array
    {
        $owner = User::factory()->businessOwner()->create(['name' => 'Owner']);
        $business = Business::factory()->create(['owner_id' => $owner->id, 'name' => 'Chai Point']);
        $product = Product::factory()->create(['business_id' => $business->id, 'name' => 'Masala Chai', 'selling_price' => 100, 'stock_qty' => null]);
        $this->as($owner)->putJson('/api/v1/business/service-settings', ['modes' => ['pickup'], 'defaultMode' => 'pickup'])->assertOk();

        return [$owner, $business->fresh(), $product];
    }

    private function template(): void
    {
        $template = WhatsAppTemplate::create([
            'name' => 'listee_bill_next_visit', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED',
            'body' => 'Hi {{1}}, thank you for visiting {{2}}. Bill *{{3}}* of {{4}} is paid. Next visit: *{{5}}* Code: *{{6}}*, valid till {{7}}. See you.',
            'variables' => [
                'header' => null,
                'body' => [['source' => 'customer_name'], ['source' => 'shop_name'], ['source' => 'order_token'], ['source' => 'order_total'],
                    ['source' => 'next_offer'], ['source' => 'next_code'], ['source' => 'next_valid_till']],
                'buttons' => [['source' => 'order_pay_id']],
            ],
        ]);
        $events = app(WhatsAppSettings::class)->all()['events'];
        app(WhatsAppSettings::class)->update(['events' => $events + ['next_visit_offer' => $template->uuid]]);
    }

    private function bill(User $owner, Product $product, array $extra = [])
    {
        return $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 2]],
            'paid' => 'cod',
        ] + $extra)->assertCreated();
    }

    public function test_a_paid_pos_bill_sends_the_next_visit_code_from_a_credit(): void
    {
        [$owner, $business, $product] = $this->shop();
        $this->template();
        $business->forceFill(['whatsapp_credits' => 2])->save();

        // Off: nothing goes.
        $this->as($owner)->getJson('/api/v1/business/whatsapp/next-visit')->assertOk()
            ->assertJsonPath('data.offer.active', false)->assertJsonPath('data.ready', true)
            ->assertJsonPath('data.credits', 2)->assertJsonPath('data.messagesLeft', 2);
        $this->bill($owner, $product, ['customerPhone' => '9876543210']);
        $this->assertSame(0, WhatsAppMessage::query()->where('purpose', 'next_visit')->count());

        $this->as($owner)->putJson('/api/v1/business/whatsapp/next-visit', [
            'active' => true, 'type' => 'percent', 'value' => 10, 'maxOff' => 50, 'validDays' => 15, 'minOrder' => 150,
        ])->assertOk()->assertJsonPath('data.offer.active', true)->assertJsonPath('data.offer.label', '10% off up to ₹50');

        // Under the minimum bill, or no mobile: no message.
        $this->as($owner)->postJson('/api/v1/business/orders', ['items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 1]], 'paid' => 'cod', 'customerPhone' => '9876543211'])->assertCreated();
        $this->bill($owner, $product);
        $this->assertSame(0, WhatsAppMessage::query()->where('purpose', 'next_visit')->count());

        $order = $this->bill($owner, $product, ['customerPhone' => '9876543212', 'customerName' => 'Ravi'])->json('data');
        $message = WhatsAppMessage::query()->where('purpose', 'next_visit')->sole();
        $this->assertSame('sent', $message->status);
        $this->assertSame(1, (int) $message->shop_credits);
        $this->assertSame(0.0, (float) $message->shop_charge);
        $this->assertSame(1, $business->fresh()->whatsapp_credits);
        $coupon = Coupon::query()->where('code', 'like', 'NEXT%')->sole();
        $this->assertSame('31 Dec 2026', $coupon->expires_at->timezone('Asia/Kolkata')->format('j M Y'));
        $this->assertStringContainsString($coupon->code, (string) $message->body);
        $this->assertStringContainsString('10% off up to ₹50', (string) $message->body);
        // One message per bill: the plain paid bill is not sent as well.
        $this->assertSame(1, WhatsAppMessage::query()->where('order_id', $message->order_id)->count());

        // The customer comes back with the code.
        $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 2]], 'paid' => 'cod', 'couponCode' => $coupon->code,
        ])->assertCreated()->assertJsonPath('data.couponDiscount', 20);
        $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 2]], 'couponCode' => $coupon->code,
        ])->assertStatus(422);

        $this->as($owner)->getJson('/api/v1/business/whatsapp/next-visit')->assertOk()
            ->assertJsonPath('data.totals.sent', 1)
            ->assertJsonPath('data.totals.cameBack', 1)
            ->assertJsonPath('data.messages.0.used', true)
            ->assertJsonPath('data.messages.0.orderToken', $order['token'])
            ->assertJsonPath('data.messages.0.paidWith', '1 credit');
        $this->assertSame(1, $business->fresh()->whatsapp_credits);
    }

    public function test_the_shop_sends_its_own_coupon_as_the_next_visit_offer(): void
    {
        [$owner, $business, $product] = $this->shop();
        $this->template();
        $business->forceFill(['whatsapp_credits' => 5])->save();

        $couponId = $this->as($owner)->postJson('/api/v1/business/coupons', [
            'code' => 'COMEBACK50', 'discountType' => 'flat', 'value' => 50, 'minBill' => 100,
        ])->assertSuccessful()->json('data.id');

        $this->as($owner)->putJson('/api/v1/business/whatsapp/next-visit', ['active' => true, 'couponId' => $couponId])->assertOk()
            ->assertJsonPath('data.offer.coupon.code', 'COMEBACK50')
            ->assertJsonPath('data.offer.label', '₹50 off')
            ->assertJsonPath('data.coupons.0.code', 'COMEBACK50');
        $this->as($owner)->getJson('/api/v1/business/rewards')->assertOk()
            ->assertJsonPath('data.coupons.0.nextVisit', true);

        $this->bill($owner, $product, ['customerPhone' => '9876543212']);
        $message = WhatsAppMessage::query()->where('purpose', 'next_visit')->sole();
        $code = Coupon::query()->where('code', 'like', 'NEXT%')->sole();
        // A one-time code with the coupon's terms, not the shared code itself.
        $this->assertSame('flat', $code->discount_type);
        $this->assertSame(50.0, (float) $code->value);
        $this->assertSame(100.0, (float) $code->min_bill);
        $this->assertSame(1, $code->usage_limit);
        $this->assertStringContainsString('₹50 off', (string) $message->body);
        $this->assertStringContainsString($code->code, (string) $message->body);

        // The one-time codes stay off the shop's own coupon list.
        $this->assertCount(1, $this->as($owner)->getJson('/api/v1/business/rewards')->json('data.coupons'));

        // Back to its own offer.
        $this->as($owner)->putJson('/api/v1/business/whatsapp/next-visit', ['couponId' => null])->assertOk()
            ->assertJsonPath('data.offer.coupon', null);
    }

    public function test_no_credits_and_no_balance_means_no_message_and_the_shop_sees_why(): void
    {
        [$owner, $business, $product] = $this->shop();
        $this->template();
        $this->as($owner)->putJson('/api/v1/business/whatsapp/next-visit', ['active' => true, 'type' => 'flat', 'value' => 30, 'validDays' => 7])->assertOk();

        $this->as($owner)->getJson('/api/v1/business/whatsapp/next-visit')
            ->assertJsonPath('data.messagesLeft', 0)
            ->assertJsonPath('data.blockedReason', fn ($r) => str_contains((string) $r, 'no credits left'));
        $this->bill($owner, $product, ['customerPhone' => '9876543212']);
        $message = WhatsAppMessage::query()->where('purpose', 'next_visit')->first();
        $this->assertSame('failed', $message->status);
        $this->assertStringContainsString('no credits left', (string) $message->error);
        $this->as($owner)->getJson('/api/v1/business/whatsapp/next-visit?status=failed')
            ->assertJsonPath('data.messages.0.status', 'failed');

        // With ₹ balance and no credits, the utility price comes from the balance.
        $business->forceFill(['whatsapp_balance' => 1])->save();
        $this->bill($owner, $product, ['customerPhone' => '9876543213']);
        $paid = WhatsAppMessage::query()->where('purpose', 'next_visit')->where('phone', '9876543213')->sole();
        $this->assertSame(0.38, (float) $paid->shop_charge);
        $this->assertSame('sent', $paid->status);
    }

    public function test_admin_sells_a_utility_credit_pack_and_gives_credits(): void
    {
        $admin = User::factory()->admin()->create();
        $this->as($admin)->postJson('/api/v1/admin/whatsapp/packs', ['kind' => 'utility', 'name' => 'Utility 800', 'price' => 375, 'credits' => 800])
            ->assertCreated()->assertJsonPath('data.kind', 'utility')->assertJsonPath('data.credits', 800)
            ->assertJsonPath('data.billMessages', 800)->assertJsonPath('data.perMessage', 0.469);
        $this->as($admin)->postJson('/api/v1/admin/whatsapp/packs', ['kind' => 'utility', 'name' => 'Bad', 'price' => 100])->assertStatus(422);

        [$owner, $business] = $this->shop();
        $this->as($admin)->postJson("/api/v1/admin/whatsapp/shops/{$business->uuid}/credit", ['unit' => 'credit', 'amount' => 50, 'note' => 'Starter'])
            ->assertOk()->assertJsonPath('data.credits', 50);
        $this->as($owner)->getJson('/api/v1/business/whatsapp/wallet')->assertOk()
            ->assertJsonPath('data.credits', 50)->assertJsonPath('data.messagesLeft.utility', 50)
            ->assertJsonPath('data.packs.0.kind', 'utility')
            ->assertJsonPath('data.entries.0.unit', 'credit');

        // The credits arrive when the pack is paid.
        $pack = WhatsAppPack::query()->sole();
        $payment = \App\Models\Payment::create([
            'business_id' => $business->id, 'purpose' => WhatsAppShopWalletService::PURPOSE, 'gateway' => 'razorpay',
            'gateway_order_id' => 'order_X', 'receipt' => 'r', 'status' => \App\Enums\PaymentStatus::Created,
            'amount' => 375, 'amount_paise' => 37500, 'currency' => 'INR',
            'meta' => ['packId' => $pack->uuid, 'pack' => $pack->name, 'credit' => 0.0, 'credits' => 800],
        ]);
        $result = app(WhatsAppShopWalletService::class)->handleWebhook(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_X', 'order_id' => 'order_X', 'amount' => 37500]]]]);
        $this->assertSame('captured', $result);
        $this->assertSame(850, $business->fresh()->whatsapp_credits);
        $this->assertSame(0.0, (float) $business->fresh()->whatsapp_balance);
        $this->assertNotNull($payment->fresh()->paid_at);
    }
}
