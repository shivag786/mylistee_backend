<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ShopCustomer;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\WhatsAppCampaignService;
use App\Services\WhatsApp\WhatsAppEventService;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\WhatsAppTemplateService;
use App\Services\WhatsApp\WhatsAppWalletService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
        // Bills on WhatsApp are paid from the shop's own balance.
        $business = Business::factory()->create(['owner_id' => $owner->id, 'name' => 'Chai Point', 'whatsapp_balance' => 50]);
        $product = Product::factory()->create(['business_id' => $business->id, 'name' => 'Masala Chai', 'selling_price' => 50, 'stock_qty' => null]);
        if ($upi) {
            $business->posSettings()->update(['upi_id' => 'chaipoint@okaxis']);
        }
        $this->as($owner)->putJson('/api/v1/business/service-settings', ['modes' => ['pickup', 'dine_in'], 'defaultMode' => 'pickup'])->assertOk();

        return [$owner, $business->fresh(), $product];
    }

    private function receiptTemplate(): WhatsAppTemplate
    {
        $template = WhatsAppTemplate::create([
            'name' => 'listee_bill_receipt', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED',
            'body' => 'Hi {{1}}, your bill *{{2}}* of {{4}} at {{3}} is paid.',
            'variables' => [
                'header' => null,
                'body' => [['source' => 'customer_name'], ['source' => 'order_token'], ['source' => 'shop_name'], ['source' => 'order_total']],
                'buttons' => [['source' => 'order_pay_id']],
            ],
        ]);
        $events = app(WhatsAppSettings::class)->all()['events'];
        app(WhatsAppSettings::class)->update(['events' => $events + ['order_receipt' => $template->uuid]]);

        return $template;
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
        $events = app(WhatsAppSettings::class)->all()['events'];
        app(WhatsAppSettings::class)->update(['events' => ['order_payment' => $template->uuid] + $events]);

        return $template;
    }

    private function bill(User $owner, Product $product, array $extra = [])
    {
        return $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 2]],
        ] + $extra)->assertCreated();
    }

    public function test_the_shop_picks_print_and_whatsapp_for_the_final_bill(): void
    {
        [$owner] = $this->shop(upi: false);

        $this->as($owner)->getJson('/api/v1/business/payment-message')
            ->assertOk()->assertJsonPath('data.mode', 'off')->assertJsonPath('data.billPrint', true)
            ->assertJsonPath('data.upiReady', false)->assertJsonPath('data.ready', false)
            ->assertJsonPath('data.balance', 50)->assertJsonPath('data.price', 0.25);

        // Without a UPI ID the paid bill can still go; only Pay now needs it.
        $this->template();
        $this->as($owner)->putJson('/api/v1/business/payment-message', ['mode' => 'auto', 'billPrint' => false])
            ->assertOk()->assertJsonPath('data.mode', 'auto')->assertJsonPath('data.billPrint', false)->assertJsonPath('data.ready', true);
        $this->as($owner)->putJson('/api/v1/business/payment-message', ['mode' => 'loud'])->assertStatus(422);
    }

    public function test_the_shop_picks_a_kot_for_dine_in_and_for_pickup(): void
    {
        [$owner] = $this->shop(upi: false);

        // Not chosen yet: every device keeps its own KOT switch.
        $this->as($owner)->getJson('/api/v1/business/payment-message')
            ->assertOk()->assertJsonPath('data.kotDineIn', null)->assertJsonPath('data.kotPickup', null);

        $this->as($owner)->putJson('/api/v1/business/payment-message', ['kotDineIn' => true, 'kotPickup' => false])
            ->assertOk()->assertJsonPath('data.kotDineIn', true)->assertJsonPath('data.kotPickup', false)
            ->assertJsonPath('data.billPrint', true);

        // One switch at a time leaves the other alone.
        $this->as($owner)->putJson('/api/v1/business/payment-message', ['kotPickup' => true])
            ->assertOk()->assertJsonPath('data.kotDineIn', true)->assertJsonPath('data.kotPickup', true);

        $this->as($owner)->putJson('/api/v1/business/payment-message', ['kotDineIn' => 'often'])->assertStatus(422);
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
            ->assertStatus(422)->assertJsonPath('message', 'WhatsApp bill is off. Turn it on in Settings → Orders & payment.');

        $business->posSettings()->update(['pay_message' => 'button']);
        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/payment-message")->assertOk();
        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/payment-message")->assertOk(); // double tap: one message

        $this->assertSame(1, WhatsAppMessage::where('purpose', 'order_payment')->count());
        $message = WhatsAppMessage::first();
        $this->assertSame('9876543210', $message->phone);
        $this->assertSame($business->id, $message->business_id);
        $this->assertSame('Hi Ravi, your bill *'.Order::first()->token.'* at Chai Point is ₹100.', $message->body);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->body(), $uuid));
        // ₹0.25 came out of the shop's balance, and the order shows the message.
        $this->assertSame([0.25, Order::first()->id], [$message->shop_charge, $message->order_id]);
        $this->assertEquals(49.75, (float) $business->fresh()->whatsapp_balance);
        $this->as($owner)->getJson('/api/v1/business/orders')->assertJsonPath('data.0.whatsapp.kind', 'payment')
            ->assertJsonPath('data.0.whatsapp.status', 'sent');

        // Paid: the button now sends the paid bill instead.
        $this->as($owner)->patchJson("/api/v1/business/orders/{$uuid}/status", ['status' => 'paid', 'paymentMethod' => 'cod'])->assertOk();
        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/payment-message")
            ->assertStatus(422)->assertJsonPath('message', 'Paid bill message is not ready yet. Listee will switch it on soon.');
        $this->receiptTemplate();
        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/payment-message")->assertOk()->assertJsonPath('data.kind', 'receipt');
        $this->assertSame('Hi Ravi, your bill *'.Order::first()->token.'* of ₹100 at Chai Point is paid.', WhatsAppMessage::where('purpose', 'order_receipt')->sole()->body);
    }

    public function test_no_balance_no_message_and_a_failed_delivery_is_refunded(): void
    {
        [$owner, $business, $product] = $this->shop();
        $this->template();
        $business->forceFill(['whatsapp_balance' => 0.1])->save();
        $business->posSettings()->update(['pay_message' => 'button']);
        $uuid = $this->bill($owner, $product, ['customerPhone' => '9876543210'])->json('data.id');

        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/payment-message")
            ->assertStatus(422)->assertJsonPath('message', 'Your WhatsApp balance is ₹0.1 and you have no credits left. Recharge or buy a credit pack to send (₹0.25 or 1 credit a message).');

        $business->forceFill(['whatsapp_balance' => 1])->save();
        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/payment-message")->assertOk();
        $message = WhatsAppMessage::sole();
        $this->assertEquals(0.75, (float) $business->fresh()->whatsapp_balance);

        // Meta could not deliver it: the shop gets its money back, once.
        app(WhatsAppSettings::class)->update(['appSecret' => 'app-secret']);
        $body = json_encode(['entry' => [['changes' => [['field' => 'messages', 'value' => ['statuses' => [
            ['id' => $message->wamid, 'status' => 'failed', 'errors' => [['code' => 131026, 'title' => 'Message undeliverable']]],
        ]]]]]]]);
        foreach ([1, 2] as $_) {
            $this->call('POST', '/api/v1/webhooks/whatsapp', [], [], [], [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'app-secret'),
            ], $body)->assertOk();
        }
        $this->assertEquals(1.0, (float) $business->fresh()->whatsapp_balance);
        $this->assertSame(['charge', 'refund'], DB::table('whatsapp_shop_entries')->orderBy('id')->pluck('kind')->all());
        $this->as($owner)->getJson('/api/v1/business/whatsapp/messages')->assertOk()
            ->assertJsonPath('data.0.status', 'failed')->assertJsonPath('data.0.charge', 0)->assertJsonPath('data.0.label', 'Payment request');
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

    public function test_auto_sends_the_right_bill_at_the_right_time(): void
    {
        [$owner, $business, $product] = $this->shop();
        $this->template();
        $this->receiptTemplate();
        $business->posSettings()->update(['pay_message' => 'auto']);

        // Pickup "pay later": a payment request. Paid at the counter: the paid bill.
        $this->bill($owner, $product, ['customerPhone' => '9876543210', 'serviceType' => 'pickup']);
        $this->bill($owner, $product, ['customerPhone' => '9876543211', 'paid' => 'cod']);
        // A dine-in table still eating gets nothing yet…
        $dineIn = $this->bill($owner, $product, ['customerPhone' => '9876543212', 'serviceType' => 'dine_in'])->json('data.id');

        $this->assertSame(['9876543210'], WhatsAppMessage::where('purpose', 'order_payment')->pluck('phone')->all());
        $this->assertSame(['9876543211'], WhatsAppMessage::where('purpose', 'order_receipt')->pluck('phone')->all());

        // …its final bill sends the payment request and says to print…
        $this->as($owner)->postJson("/api/v1/business/orders/{$dineIn}/final-bill")->assertOk()
            ->assertJsonPath('data.print', true)->assertJsonPath('data.whatsapp.sent', true)
            ->assertJsonPath('data.order.whatsapp.kind', 'payment');
        // …and paying after that sends no second message.
        $this->as($owner)->patchJson("/api/v1/business/orders/{$dineIn}/status", ['status' => 'paid', 'paymentMethod' => 'upi'])->assertOk();
        $this->assertSame(1, WhatsAppMessage::where('phone', '9876543212')->count());
        $this->assertEquals(49.25, (float) $business->fresh()->whatsapp_balance);
    }

    public function test_final_bill_with_the_button_choice_offers_the_button(): void
    {
        [$owner, $business, $product] = $this->shop();
        $this->template();
        $business->posSettings()->update(['pay_message' => 'button', 'bill_print' => false]);
        $uuid = $this->bill($owner, $product, ['customerPhone' => '9876543210', 'serviceType' => 'dine_in'])->json('data.id');

        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/final-bill")->assertOk()
            ->assertJsonPath('data.print', false)->assertJsonPath('data.whatsapp', null)->assertJsonPath('data.canSend', true);
        $this->assertSame(0, WhatsAppMessage::count());
    }

    public function test_the_final_bill_knows_an_old_customer_by_mobile(): void
    {
        [$owner, $business, $product] = $this->shop();
        $name = fn (string $phone) => $this->as($owner)->postJson('/api/v1/business/final-bill/customer', ['phone' => $phone])->assertOk()->json('data.name');

        $this->assertNull($name('9876500001'));
        // On their Listee account; from a bill here; and as the shop itself wrote it.
        User::factory()->create(['phone' => '9876500001', 'name' => 'Asha Account']);
        $this->assertSame('Asha Account', $name('9876500001'));
        $this->bill($owner, $product, ['customerPhone' => '9876500003', 'customerName' => 'Ravi ji']);
        $this->assertSame('Ravi ji', $name('+91 98765 00003'));
        $business->shopCustomers()->where('phone', '9876500003')->update(['name' => 'Ravi Sharma']);
        $this->assertSame('Ravi Sharma', $name('9876500003'));
        $this->assertNull($name('12345'));

        // Another shop's book stays private.
        $business->shopCustomers()->create(['phone' => '9876500002', 'name' => 'Only here', 'source' => 'manual']);
        [$other] = $this->shop();
        $this->as($other)->postJson('/api/v1/business/final-bill/customer', ['phone' => '9876500002'])->assertOk()->assertJsonPath('data.name', null);
    }

    public function test_the_final_bill_box_shows_what_will_happen_and_follows_its_switches(): void
    {
        [$owner, $business, $product] = $this->shop();
        $this->template();
        $business->posSettings()->update(['pay_message' => 'button', 'bill_print' => true]);
        $noMobile = $this->bill($owner, $product, ['serviceType' => 'dine_in'])->json('data.id');
        $uuid = $this->bill($owner, $product, ['customerPhone' => '9876543210', 'serviceType' => 'dine_in'])->json('data.id');

        // Before sending: print is on, WhatsApp can go, and why not when it can't.
        $this->as($owner)->getJson("/api/v1/business/orders/{$uuid}/final-bill")->assertOk()
            ->assertJsonPath('data.print', true)->assertJsonPath('data.mode', 'button')
            ->assertJsonPath('data.whatsappBlocked', null)->assertJsonPath('data.balance', 50);
        $this->as($owner)->getJson("/api/v1/business/orders/{$noMobile}/final-bill")->assertOk()
            ->assertJsonPath('data.whatsappBlocked', 'This order has no customer mobile number.');

        // Too little balance: the bill is still made, WhatsApp is skipped and says why.
        $business->forceFill(['whatsapp_balance' => 0.1])->save();
        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/final-bill", ['print' => true, 'whatsapp' => true])->assertOk()
            ->assertJsonPath('data.print', true)->assertJsonPath('data.whatsapp.sent', false)
            ->assertJsonPath('data.whatsapp.skipped', true)->assertJsonPath('data.canSend', false);
        $this->assertSame(0, WhatsAppMessage::count());

        // With balance, the switches decide (even on "by a button").
        $business->forceFill(['whatsapp_balance' => 50])->save();
        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/final-bill", ['print' => false, 'whatsapp' => true])->assertOk()
            ->assertJsonPath('data.print', false)->assertJsonPath('data.whatsapp.sent', true);
        $this->assertSame(1, WhatsAppMessage::count());

        // WhatsApp off in Settings: the switch can't turn it on.
        $business->posSettings()->update(['pay_message' => 'off']);
        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/final-bill", ['whatsapp' => true])->assertOk()
            ->assertJsonPath('data.whatsapp', null);
        $this->assertSame(1, WhatsAppMessage::count());
    }

    public function test_the_owner_tests_on_their_own_mobile_with_a_sample_bill(): void
    {
        [$owner, $business] = $this->shop();
        $owner->forceFill(['phone' => '9000000001'])->save();
        $this->template();

        $this->as($owner)->postJson('/api/v1/business/whatsapp/test')->assertOk()->assertJsonPath('data.balance', 49.75);
        $message = WhatsAppMessage::sole();
        $this->assertSame(['9000000001', 'shop_test', 0.25], [$message->phone, $message->purpose, $message->shop_charge]);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->body(), 'demo-'.$business->uuid));

        // The button opens a ₹1 sample bill with the shop's real UPI.
        $this->getJson('/api/v1/pay/demo-'.$business->uuid)->assertOk()
            ->assertJsonPath('data.demo', true)->assertJsonPath('data.amountDue', 1)->assertJsonPath('data.upi.id', 'chaipoint@okaxis');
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

    public function test_the_pay_now_bill_lists_the_items_and_what_is_left_to_pay(): void
    {
        [$owner, $business, $product] = $this->shop();
        $preset = collect(WhatsAppTemplateService::PRESETS)->firstWhere('key', 'order_payment');
        $template = WhatsAppTemplate::create([
            'name' => $preset['name'], 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED',
            'body' => $preset['body'],
            'variables' => ['header' => null, 'body' => $preset['bodyVars'], 'buttons' => [$preset['buttons'][0]['var']]],
        ]);
        app(WhatsAppSettings::class)->update(['events' => ['order_payment' => $template->uuid]]);
        $business->posSettings()->update(['pay_message' => 'button']);
        $samosa = Product::factory()->create(['business_id' => $business->id, 'name' => 'Samosa
(2 pcs)', 'selling_price' => 20, 'stock_qty' => null]);
        $uuid = $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 2], ['type' => 'product', 'id' => $samosa->uuid, 'quantity' => 1]],
            'customerPhone' => '9876543210', 'customerName' => 'Ravi',
        ])->assertCreated()->json('data.id');

        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/payment-message")->assertOk();

        $token = Order::first()->token;
        $this->assertSame(
            str_replace('
', '
', "Hi Ravi, thank you for your order at Chai Point.

Bill no.: {$token}
Items: 2 x Masala Chai, 1 x Samosa (2 pcs)
Total: ₹120
To pay: *₹120*

Tap Pay now to pay by UPI. Please ignore this if you have already paid."),
            str_replace('
', '
', WhatsAppMessage::sole()->body),
        );
        // No file goes with it; the Pay now button opens this bill.
        Http::assertSent(fn (HttpRequest $r) => collect($r->data()['template']['components'] ?? [])->firstWhere('type', 'header') === null
            && str_contains($r->body(), $uuid));
    }

    public function test_a_long_item_list_is_cut_short_on_one_line(): void
    {
        $order = new Order;
        $order->setRelation('items', collect(range(1, 40))->map(fn ($n) => new OrderItem(['name' => "Dish number {$n}", 'quantity' => 1])));
        $list = WhatsAppEventService::itemList($order, 120);

        $this->assertLessThanOrEqual(120, mb_strlen($list));
        $this->assertStringStartsWith('1 x Dish number 1, 1 x Dish number 2', $list);
        $this->assertMatchesRegularExpression('/ \+\d+ more$/', $list);
    }

    public function test_a_bill_template_with_a_document_attaches_the_bill_pdf(): void
    {
        [$owner, $business, $product] = $this->shop();
        // Made in Meta's WhatsApp Manager: a PDF header and "Rs. {{4}}" in the text.
        $template = WhatsAppTemplate::create([
            'name' => 'listee_bill_payment', 'language' => 'en', 'category' => 'UTILITY', 'status' => 'APPROVED',
            'header_format' => 'DOCUMENT',
            'header_media_url' => 'https://scontent.whatsapp.net/expired.pdf',
            'body' => 'Hi {{1}}, thank you for visiting {{2}}! Your bill no. {{3}} for Rs. {{4}} is attached.',
            'variables' => [
                'header' => ['source' => 'bill_pdf'],
                'body' => [['source' => 'customer_name'], ['source' => 'shop_name'], ['source' => 'order_token'], ['source' => 'order_amount']],
                'buttons' => [['source' => 'order_pay_id']],
            ],
        ]);
        app(WhatsAppSettings::class)->update(['events' => ['order_payment' => $template->uuid]]);
        $business->posSettings()->update(['pay_message' => 'button']);
        $uuid = $this->bill($owner, $product, ['customerPhone' => '9876543210', 'customerName' => 'Ravi'])->json('data.id');

        $this->as($owner)->postJson("/api/v1/business/orders/{$uuid}/payment-message")->assertOk();

        $token = Order::first()->token;
        $this->assertSame("Hi Ravi, thank you for visiting Chai Point! Your bill no. {$token} for Rs. 100 is attached.", WhatsAppMessage::sole()->body);
        Http::assertSent(function (HttpRequest $r) use ($uuid) {
            $header = collect($r->data()['template']['components'] ?? [])->firstWhere('type', 'header');

            return ($header['parameters'][0]['document']['link'] ?? null) === route('bill.pdf', ['uuid' => $uuid])
                && ! str_contains($r->body(), 'scontent.whatsapp.net');
        });

        // The link Meta downloads is a real PDF of the bill, open to anyone with it.
        $pdf = $this->get("/api/v1/pay/{$uuid}/bill")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $body = $pdf->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $body);
        $this->assertStringContainsString('Chai Point', $body);
        $this->assertStringContainsString('2 x Masala Chai', $body);
        $this->assertStringContainsString('Pay by UPI to chaipoint@okaxis', $body);
        $this->assertStringEndsWith('%%EOF
', $body);
        $this->get('/api/v1/pay/demo-'.$business->uuid.'/bill')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/api/v1/pay/'.Str::uuid().'/bill')->assertNotFound();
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
