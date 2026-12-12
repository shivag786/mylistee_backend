<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\Order;
use App\Models\Product;
use App\Models\ShopCustomer;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\WhatsAppCampaignService;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\WhatsAppWalletService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Payment message on WhatsApp (the shop's setting, the send button, the
 * automatic send after a counter bill and the public pay page) and the
 * customer book filling itself from counter bills, with the offers consent.
 */
class PaymentMessageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        Carbon::setTestNow(Carbon::parse('2026-12-12 14:00:00', 'Asia/Kolkata'));
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.'.Str::random(8)]]])]);
        app(WhatsAppSettings::class)->update([
            'enabled' => true,
            'autoMessages' => false,
            'token' => 'meta-token',
            'phoneNumberId' => '1383430401525653',
            'wabaId' => '1080452131420166',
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
    private function shop(bool $upi = true): array
    {
        $owner = User::factory()->businessOwner()->create(['name' => 'Owner']);
        $business = Business::factory()->create(['owner_id' => $owner->id, 'name' => 'Chai Point']);
        $product = Product::factory()->create(['business_id' => $business->id, 'name' => 'Masala Chai', 'selling_price' => 50, 'stock_qty' => null]);
        if ($upi) {
            $business->posSettings()->update(['upi_id' => 'chaipoint@okaxis']);
        }

        return [$owner, $business->fresh(), $product];
    }

    private function template(): WhatsAppTemplate
    {
        $template = WhatsAppTemplate::create([
            'name' => 'listee_bill_payment', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED',
            'body' => 'Hi {{1}}, your bill *{{2}}* at {{3}} is {{4}}.',
            'variables' => [
                'header' => null,
                'body' => [['source' => 'customer_name'], ['source' => 'order_token'], ['source' => 'shop_name'], ['source' => 'order_total']],
                'buttons' => [['source' => 'order_pay_id']],
            ],
        ]);
        app(WhatsAppSettings::class)->update(['events' => ['order_payment' => $template->uuid]]);

        return $template;
    }

    private function bill(User $owner, Product $product, array $extra = [])
    {
        return $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 2]],
        ] + $extra)->assertCreated();
    }

    public function test_the_shop_turns_the_payment_message_on_only_with_a_upi_id(): void
    {
        [$owner] = $this->shop(upi: false);

        $this->as($owner)->getJson('/api/v1/business/payment-message')
            ->assertOk()->assertJsonPath('data.mode', 'off')->assertJsonPath('data.upiReady', false)->assertJsonPath('data.ready', false);
        $this->as($owner)->putJson('/api/v1/business/payment-message', ['mode' => 'button'])->assertStatus(422);

        [$owner2] = $this->shop();
        $this->template();
        $this->as($owner2)->putJson('/api/v1/business/payment-message', ['mode' => 'auto'])
            ->assertOk()->assertJsonPath('data.mode', 'auto')->assertJsonPath('data.ready', true);
        $this->as($owner2)->putJson('/api/v1/business/payment-message', ['mode' => 'loud'])->assertStatus(422);
    }

    public function test_the_send_button_sends_the_amount_due_with_a_pay_link(): void
    {
        [$owner, $business, $product] = $this->shop();
        $this->template();
        $order = $this->bill($owner, $product, ['customerPhone' => '9876543210', 'customerName' => 'Ravi']);
        $uuid = $order->json('data.id');
        $this->assertTrue($order->json('data.hasMobile'));

        // Off: the button says why.
        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/payment-message")
            ->assertStatus(422)->assertJsonPath('message', 'Payment message on WhatsApp is off. Turn it on in Order settings.');

        $business->posSettings()->update(['pay_message' => 'button']);
        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/payment-message")->assertOk();
        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/payment-message")->assertOk(); // double tap: one message

        $this->assertSame(1, WhatsAppMessage::where('purpose', 'order_payment')->count());
        $message = WhatsAppMessage::first();
        $this->assertSame('9876543210', $message->phone);
        $this->assertSame($business->id, $message->business_id);
        $this->assertSame('Hi Ravi, your bill *'.Order::first()->token.'* at Chai Point is ₹100.', $message->body);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->body(), $uuid));

        // Paid: nothing more to ask for.
        $this->as($owner)->patchJson("/api/v1/business/orders/{$uuid}/status", ['status' => 'paid', 'paymentMethod' => 'cod'])->assertOk();
        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/payment-message")
            ->assertStatus(422)->assertJsonPath('message', 'This order is already paid or closed.');
    }

    public function test_a_bill_without_a_mobile_cannot_be_sent(): void
    {
        [$owner, $business, $product] = $this->shop();
        $this->template();
        $business->posSettings()->update(['pay_message' => 'button']);
        $uuid = $this->bill($owner, $product)->json('data.id');

        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/payment-message")
            ->assertStatus(422)->assertJsonPath('message', 'This order has no customer mobile number.');
    }

    public function test_auto_sends_after_an_unpaid_counter_bill_but_not_a_paid_one(): void
    {
        [$owner, $business, $product] = $this->shop();
        $this->template();
        $business->posSettings()->update(['pay_message' => 'auto']);

        $this->bill($owner, $product, ['customerPhone' => '9876543210']);
        $this->bill($owner, $product, ['customerPhone' => '9876543211', 'paid' => 'cod']);

        $this->assertSame(['9876543210'], WhatsAppMessage::where('purpose', 'order_payment')->pluck('phone')->all());
    }

    public function test_the_pay_page_shows_the_bill_and_the_shops_upi(): void
    {
        [$owner, , $product] = $this->shop();
        $uuid = $this->bill($owner, $product, ['customerPhone' => '9876543210'])->json('data.id');

        $this->getJson("/api/v1/pay/{$uuid}")->assertOk()
            ->assertJsonPath('data.shop.name', 'Chai Point')
            ->assertJsonPath('data.state', 'due')
            ->assertJsonPath('data.amountDue', 100)
            ->assertJsonPath('data.upi.id', 'chaipoint@okaxis')
            ->assertJsonPath('data.items.0.name', 'Masala Chai')
            ->assertJsonMissingPath('data.customer');

        $this->as($owner)->patchJson("/api/v1/business/orders/{$uuid}/status", ['status' => 'paid', 'paymentMethod' => 'upi'])->assertOk();
        $this->getJson("/api/v1/pay/{$uuid}")->assertOk()->assertJsonPath('data.state', 'paid')->assertJsonPath('data.amountDue', 0);
        $this->getJson('/api/v1/pay/'.Str::uuid())->assertNotFound();
    }

    public function test_counter_bills_fill_the_customer_book_and_offers_need_consent(): void
    {
        [$owner, $business, $product] = $this->shop();

        $this->bill($owner, $product, ['customerPhone' => '9876543210', 'customerName' => 'Ravi']);
        $this->bill($owner, $product, ['customerPhone' => '9876543210']);
        $this->bill($owner, $product);

        $row = ShopCustomer::sole();
        $this->assertSame(['9876543210', 'Ravi', 'pos', false], [$row->phone, $row->name, $row->source, $row->whatsapp_ok]);

        // Offers to the book only reach people who agreed.
        $campaigns = app(WhatsAppCampaignService::class);
        $this->assertCount(0, $campaigns->recipients($business, 'book'));

        $this->as($owner)->putJson("/api/v1/business/customers/{$row->uuid}", ['phone' => '9876543210', 'name' => 'Ravi', 'whatsappOk' => true])
            ->assertOk()->assertJsonPath('data.whatsappOk', true);
        $this->as($owner)->postJson('/api/v1/business/customers', ['phone' => '9123456780', 'whatsappOk' => false])
            ->assertCreated()->assertJsonPath('data.whatsappOk', false);

        $this->assertSame(['9876543210'], $campaigns->recipients($business, 'book')->pluck('phone')->all());
    }
}
