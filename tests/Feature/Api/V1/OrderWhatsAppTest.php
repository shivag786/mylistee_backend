<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\Payouts\CakePaySettings;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\WhatsAppWalletService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Order messages the shop pays for from its WhatsApp balance (new online order
 * and every cake step, to the shop and to the customer), the admin's category
 * switch and the shop's own switches, Listee Pay for cake advances with its
 * fee, and the customer changing a cake order.
 */
class OrderWhatsAppTest extends TestCase
{
    use RefreshDatabase;

    private const KEY_SECRET = 'rzp_secret_test';

    /** The amount of the last Razorpay order the fake made. */
    private int $rzpAmount = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00', 'Asia/Kolkata'));
        config(['razorpay.key_id' => 'rzp_test_key', 'razorpay.key_secret' => self::KEY_SECRET]);
        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $r) {
            if (str_contains($r->url(), 'graph.facebook.com') && str_ends_with($r->url(), '/messages')) {
                return Http::response(['messages' => [['id' => 'wamid.'.Str::random(8)]]]);
            }
            if (str_ends_with($r->url(), '/v1/orders')) {
                $this->rzpAmount = (int) $r['amount'];

                return Http::response(['id' => 'order_C1', 'receipt' => 'r', 'amount' => $r['amount']]);
            }
            if (str_ends_with($r->url(), '/v1/payments/pay_C1')) {
                return Http::response(['id' => 'pay_C1', 'order_id' => 'order_C1', 'amount' => $this->rzpAmount, 'status' => 'captured', 'method' => 'upi']);
            }

            return Http::response([], 404);
        });
        app(WhatsAppSettings::class)->update([
            'enabled' => true,
            'autoMessages' => false,
            'token' => 'meta-token',
            'phoneNumberId' => '1383430401525653',
            'wabaId' => '1080452131420166',
        ]);
        app(WhatsAppWalletService::class)->add(500, 'topup', null, null);
        $this->templates();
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

    private function templates(): void
    {
        $shop = WhatsAppTemplate::create([
            'name' => 'listee_shop_order_alert', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED',
            'body' => 'Hello {{1}}, {{2}} Order: {{3}}',
            'variables' => ['header' => null, 'body' => [['source' => 'shop_name'], ['source' => 'status_line'], ['source' => 'order_token']], 'buttons' => [['source' => 'shop_order_link']]],
        ]);
        $customer = WhatsAppTemplate::create([
            'name' => 'listee_order_status_update', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED',
            'body' => 'Hi {{1}}, {{2}} Amount: {{3}}',
            'variables' => ['header' => null, 'body' => [['source' => 'customer_name'], ['source' => 'status_line'], ['source' => 'order_total']], 'buttons' => [['source' => 'customer_order_link']]],
        ]);
        app(WhatsAppSettings::class)->update(['events' => ['shop_order_alert' => $shop->uuid, 'order_update_customer' => $customer->uuid]]);
    }

    /** @return array{0: User, 1: Business, 2: BusinessCategory} */
    private function shop(bool $whatsappOrders = true, array $cake = []): array
    {
        $owner = User::factory()->businessOwner()->create(['phone' => '9811111111']);
        $category = BusinessCategory::factory()->create(['business_type' => 'bakery', 'whatsapp_orders' => $whatsappOrders]);
        $business = Business::factory()->create([
            'owner_id' => $owner->id, 'status' => 'active', 'category_id' => $category->id,
            'name' => 'Sweet Bakes', 'whatsapp' => '9822222222', 'whatsapp_balance' => 10,
        ]);
        $this->as($owner)->putJson('/api/v1/business/cakes/settings', array_merge([
            // The shop sends each price (quote), so the order waits for it; pay-now orders have their own test.
            'enabled' => true, 'advanceMode' => 'half', 'delivery' => true, 'deliveryFee' => 40, 'priceMode' => 'quote',
        ], $cake))->assertOk();

        return [$owner, $business->fresh(), $category];
    }

    private function order(Business $business, User $customer, array $over = []): string
    {
        return $this->as($customer)->post("/api/v1/businesses/{$business->slug}/cake-orders", array_merge([
            'flavour' => 'Chocolate', 'weight' => 1, 'style' => 'Semi-fondant', 'shape' => 'Round',
            'message' => 'Happy Birthday', 'date' => '2026-12-03', 'slot' => '16:00-18:00', 'fulfilment' => 'pickup',
            'name' => 'Asha', 'phone' => '9876543210',
        ], $over), ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    }

    /** @return list<WhatsAppMessage> */
    private function sent(string $purpose): array
    {
        return WhatsAppMessage::where('purpose', $purpose)->orderBy('id')->get()->all();
    }

    private function last(string $purpose): WhatsAppMessage
    {
        return WhatsAppMessage::where('purpose', $purpose)->orderByDesc('id')->firstOrFail();
    }

    public function test_every_cake_step_goes_on_whatsapp_and_the_shop_pays_from_its_balance(): void
    {
        [$owner, $business] = $this->shop();
        $customer = User::factory()->create(['phone' => '9876543210']);

        $id = $this->order($business, $customer);
        $toShop = $this->sent('shop_order_alert');
        $toCustomer = $this->sent('order_update_customer');
        $this->assertCount(1, $toShop);
        $this->assertCount(1, $toCustomer);
        $this->assertSame('sent', $toShop[0]->status);
        $this->assertSame('9822222222', $toShop[0]->phone, 'the shop gets it on its WhatsApp number');
        $this->assertStringContainsString('new cake order', (string) $toShop[0]->body);
        $this->assertSame('9876543210', $toCustomer[0]->phone);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/messages')
            && str_contains(json_encode($r->data()), 'cake-'.$id));

        // Both came out of the shop's balance (₹0.25 each by default), with history.
        $this->assertEquals(9.5, (float) $business->fresh()->whatsapp_balance);
        $this->assertSame(2, DB::table('whatsapp_shop_entries')->where('business_id', $business->id)->where('kind', 'charge')->count());

        // The shop sends its price: the customer hears it, with the advance.
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'accept', 'price' => 1000])->assertOk();
        $this->assertCount(2, $this->sent('order_update_customer'));
        $this->assertStringContainsString('Pay the ₹500', (string) $this->last('order_update_customer')->body);

        // Ready and handed over: the customer hears each one.
        DB::table('cake_orders')->where('uuid', $id)->update(['status' => 'confirmed', 'advance_status' => 'paid']);
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'ready'])->assertOk();
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'complete', 'method' => 'cash'])->assertOk();
        $this->assertCount(4, $this->sent('order_update_customer'));
    }

    public function test_the_category_switch_and_the_shop_switches_decide_who_gets_whatsapp(): void
    {
        // Category off: nothing on WhatsApp, the order still goes through.
        [, $business] = $this->shop(false);
        $customer = User::factory()->create();
        $this->order($business, $customer);
        $this->assertSame(0, WhatsAppMessage::count());

        // Category on, the shop turned its own alerts off: only the customer hears.
        [$owner, $other] = $this->shop(true);
        $this->as($owner)->getJson('/api/v1/business/payment-message')->assertOk()
            ->assertJsonPath('data.orderWhatsApp.available', true)
            ->assertJsonPath('data.orderWhatsApp.alerts', true)
            ->assertJsonPath('data.orderWhatsApp.alertsReady', true);
        $this->as($owner)->putJson('/api/v1/business/payment-message', ['orderAlerts' => false])->assertOk()
            ->assertJsonPath('data.orderWhatsApp.alerts', false);
        $this->order($other, $customer);
        $this->assertCount(0, $this->sent('shop_order_alert'));
        $this->assertCount(1, $this->sent('order_update_customer'));

        // The admin's switch on the category.
        $admin = User::factory()->admin()->create();
        $category = BusinessCategory::factory()->create();
        $this->as($admin)->patchJson("/api/v1/admin/categories/{$category->uuid}/visibility", ['whatsapp_orders' => true])
            ->assertOk()->assertJsonPath('data.whatsappOrders', true);
    }

    public function test_pay_now_order_skips_the_price_step_and_both_get_whatsapp_once_paid(): void
    {
        // Auto prices + half advance through Listee Pay: the customer pays straight away.
        [$owner, $business] = $this->shop(true, ['priceMode' => 'auto']);
        // Both switches off — a payment still goes to both on WhatsApp.
        $this->as($owner)->putJson('/api/v1/business/payment-message', ['orderAlerts' => false, 'customerUpdates' => false])->assertOk();
        $customer = User::factory()->create(['phone' => '9876543210']);
        $this->getJson("/api/v1/businesses/{$business->slug}/cakes")->assertOk()->assertJsonPath('data.payNow', true);

        $res = $this->as($customer)->post("/api/v1/businesses/{$business->slug}/cake-orders", [
            'flavour' => 'Chocolate', 'weight' => 1, 'style' => 'Semi-fondant', 'shape' => 'Round',
            'date' => '2026-12-03', 'slot' => '16:00-18:00', 'fulfilment' => 'pickup', 'name' => 'Asha', 'phone' => '9876543210',
        ], ['Accept' => 'application/json'])->assertCreated();
        // 600 + semi-fondant 150 = 750 → ₹375 advance due now, no shop price needed.
        $res->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.advanceStatus', 'due')
            ->assertJsonPath('data.advanceAmount', 375)->assertJsonPath('data.payOnline', true);
        $id = $res->json('data.id');
        $this->assertSame(0, WhatsAppMessage::count(), 'nothing on WhatsApp before the money is in');

        $this->as($customer)->postJson("/api/v1/cake-orders/{$id}/pay")->assertOk();
        $this->as($customer)->postJson("/api/v1/cake-orders/{$id}/verify", [
            'razorpayOrderId' => 'order_C1',
            'razorpayPaymentId' => 'pay_C1',
            'razorpaySignature' => hash_hmac('sha256', 'order_C1|pay_C1', self::KEY_SECRET),
        ])->assertOk()->assertJsonPath('data.status', 'confirmed');

        $this->assertCount(1, $this->sent('shop_order_alert'));
        $this->assertCount(1, $this->sent('order_update_customer'));
        $this->assertStringContainsString('advance', (string) $this->last('shop_order_alert')->body);
    }

    public function test_own_photo_cake_still_waits_for_the_shop_price(): void
    {
        [, $business] = $this->shop(true, ['priceMode' => 'auto']);
        $id = $this->as(User::factory()->create())->post("/api/v1/businesses/{$business->slug}/cake-orders", [
            'designId' => '', 'flavour' => 'Chocolate', 'weight' => 1, 'date' => '2026-12-03', 'slot' => '16:00-18:00',
            'fulfilment' => 'pickup', 'name' => 'Asha', 'phone' => '9876543210',
            'photos' => [UploadedFile::fake()->image('mine.jpg', 800, 800)],
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.status', 'requested')->json('data.id');
        $this->assertNotNull($id);
    }

    public function test_no_balance_means_no_whatsapp_and_the_failed_try_is_kept(): void
    {
        [, $business] = $this->shop();
        $business->forceFill(['whatsapp_balance' => 0])->save();
        $this->order($business, User::factory()->create());
        $msg = $this->sent('shop_order_alert')[0];
        $this->assertSame('failed', $msg->status);
        $this->assertStringContainsString('balance is low', (string) $msg->error);
    }

    public function test_listee_pay_advance_shows_the_fee_and_the_customer_can_be_charged_it(): void
    {
        [$owner, $business] = $this->shop();
        $customer = User::factory()->create();
        $id = $this->order($business, $customer);

        // Listee Pay is the default: the shop can't mark the advance as taken by hand.
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'accept', 'price' => 1000])->assertOk()
            ->assertJsonPath('data.pay.via', 'listee')
            ->assertJsonPath('data.pay.feePayer', 'shop')
            ->assertJsonPath('data.pay.advance.amount', 500)
            ->assertJsonPath('data.pay.advance.fee', 15)
            ->assertJsonPath('data.pay.advance.gst', 2.7)
            ->assertJsonPath('data.pay.advance.shopGets', 482.3)
            ->assertJsonPath('data.pay.advance.customerPays', 500);
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'advance', 'method' => 'cash'])
            ->assertStatus(422)->assertJsonValidationErrors('action');

        // The admin puts the fee on the customer: they pay ₹517.70 online.
        $admin = User::factory()->admin()->create();
        $this->as($admin)->putJson('/api/v1/admin/payouts/settings', ['cakePay' => ['payer' => 'customer']])->assertOk()
            ->assertJsonPath('data.cakePay.payer', 'customer');
        $this->as($customer)->getJson("/api/v1/cake-orders/{$id}")->assertOk()
            ->assertJsonPath('data.payOnline', true)
            ->assertJsonPath('data.pay.advance.customerPays', 517.7)
            ->assertJsonPath('data.pay.advance.shopGets', 500);
        $this->as($customer)->postJson("/api/v1/cake-orders/{$id}/pay")->assertOk()->assertJsonPath('data.checkout.amount', 51770);
        $payment = Payment::where('purpose', 'cake_order')->first();
        $this->assertEquals(517.70, (float) $payment->amount);
        $this->assertEquals(17.70, (float) $payment->fee_amount);
        $this->assertSame('customer', app(CakePaySettings::class)->all()['payer']);
    }

    public function test_the_customer_changes_the_order_before_the_advance_and_it_goes_back_to_the_shop(): void
    {
        [$owner, $business] = $this->shop();
        $customer = User::factory()->create();
        $id = $this->order($business, $customer);
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'accept', 'price' => 1000])->assertOk();

        $this->as($customer)->getJson("/api/v1/cake-orders/{$id}")->assertJsonPath('data.canEdit', true);
        $this->as($customer)->post("/api/v1/cake-orders/{$id}/edit", ['weight' => 2, 'note' => 'Add a gold topper', 'message' => 'Happy 7th'], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.status', 'requested')
            ->assertJsonPath('data.weight', 2)
            ->assertJsonPath('data.note', 'Add a gold topper')
            ->assertJsonPath('data.advanceStatus', 'none');
        $this->assertStringContainsString('changed their cake order', (string) $this->last('shop_order_alert')->body);

        // Once the advance is paid the order is booked: no more changes here.
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'accept', 'price' => 1500])->assertOk();
        DB::table('cake_orders')->where('uuid', $id)->update(['status' => 'confirmed', 'advance_status' => 'paid']);
        $this->as($customer)->post("/api/v1/cake-orders/{$id}/edit", ['note' => 'One more'], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_a_customer_order_from_the_app_rings_the_shop_but_a_counter_bill_does_not(): void
    {
        [$owner, $business] = $this->shop();
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 120, 'stock_qty' => null]);
        $this->as($owner)->putJson('/api/v1/business/service-settings', ['modes' => ['pickup'], 'defaultMode' => 'pickup'])->assertOk();

        $this->as($owner)->postJson('/api/v1/business/orders', ['items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 1]]])->assertCreated();
        $this->assertCount(0, $this->sent('shop_order_alert'));

        $customer = User::factory()->create();
        $this->as($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug, 'paymentChoice' => 'cod',
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 2]],
        ])->assertCreated();
        $alerts = $this->sent('shop_order_alert');
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('new order', (string) $alerts[0]->body);
    }
}
