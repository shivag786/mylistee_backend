<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Business;
use App\Models\DeviceToken;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShopCustomer;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\WhatsAppSender;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\WhatsAppWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * WhatsApp straight through Meta's Cloud API: the admin connects the number,
 * keeps the message wallet and its money rules, makes and syncs templates and
 * maps automatic messages; orders and forgot-PIN send through it; shops send
 * ready-made offers within their plan and the wallet; Meta's webhook keeps
 * statuses and real costs.
 */
class WhatsAppTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'meta-app-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.business_timezone' => 'Asia/Kolkata']);
        Carbon::setTestNow(Carbon::parse('2026-10-28 11:00:00', 'Asia/Kolkata')->utc());
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function token(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    /** Connected, switched on, automatic messages on, ₹500 in the wallet. */
    private function connect(array $events = [], array $extra = []): void
    {
        app(WhatsAppSettings::class)->update($extra + [
            'enabled' => true,
            'autoMessages' => true,
            'token' => 'meta-token',
            'appSecret' => self::SECRET,
            'phoneNumberId' => '1383430401525653',
            'wabaId' => '1080452131420166',
            'appId' => '1660845965369167',
            'events' => $events,
        ]);
        app(WhatsAppWalletService::class)->add(500, 'topup', null, null);
    }

    private function template(array $attrs = []): WhatsAppTemplate
    {
        return WhatsAppTemplate::create($attrs + [
            'name' => 'listee_order_accepted',
            'language' => 'en',
            'category' => 'UTILITY',
            'body' => 'Hi {{1}}, {{2}} accepted your order *{{3}}*.',
            'variables' => ['header' => null, 'body' => [['source' => 'customer_name'], ['source' => 'shop_name'], ['source' => 'order_token']], 'buttons' => []],
            'status' => 'APPROVED',
        ]);
    }

    private function fakeSend(): void
    {
        Http::fake(['graph.facebook.com/*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.'.Str::random(12)]]])]);
    }

    /** @return list<array<string, mixed>> bodies of the send calls */
    private function sends(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/messages'))
            ->map(fn ($pair) => $pair[0]->data())->values()->all();
    }

    /** @return list<string> the body values of one sent template */
    private function bodyValues(array $send): array
    {
        $body = collect($send['template']['components'] ?? [])->firstWhere('type', 'body');

        return array_column($body['parameters'] ?? [], 'text');
    }

    private function webhook(array $value, string $field = 'messages', ?string $secret = self::SECRET): TestResponse
    {
        $raw = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1080452131420166', 'changes' => [['field' => $field, 'value' => $value]]]]]);

        return $this->call('POST', '/api/v1/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, (string) $secret),
        ], $raw);
    }

    public function test_the_token_is_stored_encrypted_and_never_returned(): void
    {
        $admin = $this->admin();

        $this->token($admin)->putJson('/api/v1/admin/whatsapp', ['enabled' => true])
            ->assertStatus(422);

        $this->token($admin)->putJson('/api/v1/admin/whatsapp', [
            'token' => 'meta-token', 'appSecret' => self::SECRET, 'phoneNumberId' => '1383430401525653', 'enabled' => true,
        ])->assertOk()
            ->assertJsonPath('data.settings.tokenSet', true)
            ->assertJsonPath('data.settings.appSecretSet', true)
            ->assertJsonPath('data.settings.enabled', true)
            ->assertJsonPath('data.settings.autoMessages', false)
            ->assertJsonPath('data.webhookUrl', url('/api/v1/webhooks/whatsapp'))
            ->assertJsonMissing(['token' => 'meta-token']);

        $stored = json_encode(Setting::where('key', 'whatsapp')->value('value'));
        $this->assertStringNotContainsString('meta-token', $stored);
        $this->assertStringNotContainsString(self::SECRET, $stored);

        // Saving a switch alone keeps the token.
        $this->token($admin)->putJson('/api/v1/admin/whatsapp', ['enabled' => false])->assertOk();
        $this->assertSame('meta-token', app(WhatsAppSettings::class)->token());
    }

    public function test_test_connection_reads_the_number_from_meta(): void
    {
        $this->connect();
        Http::fake(['graph.facebook.com/*' => Http::response([
            'display_phone_number' => '+91 79997 86319', 'verified_name' => 'Listee', 'quality_rating' => 'GREEN', 'messaging_limit_tier' => 'TIER_1K',
        ])]);

        $this->token($this->admin())->postJson('/api/v1/admin/whatsapp/test-connection')
            ->assertOk()
            ->assertJsonPath('data.name', 'Listee')
            ->assertJsonPath('data.quality', 'GREEN');

        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Bearer meta-token')
            && str_contains($r->url(), '/v25.0/1383430401525653'));
    }

    public function test_a_preset_is_submitted_to_meta_for_approval(): void
    {
        $this->connect();
        Http::fake(['graph.facebook.com/*/message_templates' => Http::response(['id' => '999', 'status' => 'PENDING', 'category' => 'MARKETING'])]);

        $this->token($this->admin())->postJson('/api/v1/admin/whatsapp/templates', [
            'name' => 'listee_shop_discount',
            'category' => 'MARKETING',
            'body' => "Hi {{1}} 👋\n\nGet *{{2}}* at {{3}}.",
            'bodyVars' => [
                ['source' => 'customer_name'],
                ['source' => 'custom', 'label' => 'Discount', 'sample' => '15% off'],
                ['source' => 'shop_name'],
            ],
            'footer' => 'Reply STOP to stop offers',
            'buttons' => [['type' => 'URL', 'text' => 'Order now', 'url' => 'https://listee.org/b/{{1}}', 'var' => ['source' => 'shop_slug']]],
            'forShops' => true,
        ])->assertCreated()
            ->assertJsonPath('data.status', 'PENDING')
            ->assertJsonPath('data.forShops', true);

        Http::assertSent(function (HttpRequest $r) {
            $parts = collect($r['components'])->keyBy('type');

            return str_ends_with($r->url(), '/1080452131420166/message_templates')
                && $r['category'] === 'MARKETING'
                && $r['language'] === 'en'
                && $parts['BODY']['example']['body_text'] === [['Priya', '15% off', 'Sharma Sweets']]
                && $parts['FOOTER']['text'] === 'Reply STOP to stop offers'
                && $parts['BUTTONS']['buttons'][0]['example'] === ['https://listee.org/b/sharma-sweets'];
        });
        $this->assertSame('999', WhatsAppTemplate::first()->wa_template_id);
    }

    public function test_a_login_code_template_lets_meta_write_the_words(): void
    {
        $this->connect();
        Http::fake(['graph.facebook.com/*/message_templates' => Http::response(['id' => '321', 'status' => 'APPROVED', 'category' => 'AUTHENTICATION'])]);

        $this->token($this->admin())->postJson('/api/v1/admin/whatsapp/templates', [
            'name' => 'listee_login_code',
            'category' => 'AUTHENTICATION',
            'body' => 'ignored',
            'buttons' => [['type' => 'OTP', 'text' => 'Copy code']],
        ])->assertCreated();

        Http::assertSent(fn (HttpRequest $r) => $r['category'] === 'AUTHENTICATION'
            && $r['components'][0] === ['type' => 'BODY', 'add_security_recommendation' => true]
            && $r['components'][2]['buttons'][0]['otp_type'] === 'COPY_CODE');
        $template = WhatsAppTemplate::firstOrFail();
        $this->assertSame([['source' => 'otp_code']], $template->variables['body']);
        $this->assertSame(['source' => 'otp_code'], $template->variables['buttons']['0']);
    }

    public function test_placeholders_must_be_numbered_and_each_given_a_value(): void
    {
        $this->connect();
        Http::fake();

        $this->token($this->admin())->postJson('/api/v1/admin/whatsapp/templates', [
            'name' => 'bad',
            'category' => 'UTILITY',
            'body' => 'Hello {{1}} and {{3}}.',
            'bodyVars' => [['source' => 'customer_name'], ['source' => 'shop_name']],
        ])->assertStatus(422)->assertJsonValidationErrors('body');

        Http::assertNothingSent();
    }

    public function test_sync_brings_in_templates_made_at_meta(): void
    {
        $this->connect();
        Http::fake(['graph.facebook.com/*' => Http::response([
            'data' => [[
                'id' => '555',
                'name' => 'otp_login',
                'language' => 'en',
                'category' => 'AUTHENTICATION',
                'status' => 'APPROVED',
                'components' => [
                    ['type' => 'BODY', 'text' => '*{{1}}* is your verification code.'],
                    ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Copy code', 'url' => 'https://www.whatsapp.com/otp/code/?otp_type=COPY_CODE&code=otp{{1}}']]],
                ],
            ]],
        ])]);

        $this->token($this->admin())->postJson('/api/v1/admin/whatsapp/sync')
            ->assertOk()
            ->assertJsonPath('data.sync.added', 1);

        $template = WhatsAppTemplate::where('name', 'otp_login')->firstOrFail();
        $this->assertSame('APPROVED', $template->status);
        $this->assertSame('555', $template->wa_template_id);
        $this->assertSame([['source' => 'otp_code']], $template->variables['body']);
        $this->assertSame(['source' => 'otp_code'], $template->variables['buttons']['0']);
    }

    public function test_forgot_pin_sends_a_code_on_whatsapp_and_resets_the_pin(): void
    {
        $otp = $this->template([
            'name' => 'listee_login_code',
            'category' => 'AUTHENTICATION',
            'body' => '{{1}} is your verification code.',
            'variables' => ['header' => null, 'body' => [['source' => 'otp_code']], 'buttons' => ['0' => ['source' => 'otp_code']]],
        ]);
        $user = User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active, 'phone' => '9876543210', 'pin' => '2580']);
        $this->getJson('/api/v1/config')->assertJsonPath('data.auth.whatsappOtp', false);
        // The login code works even with automatic order messages off.
        $this->connect(['otp' => $otp->uuid], ['autoMessages' => false]);
        $this->fakeSend();

        $this->getJson('/api/v1/config')->assertJsonPath('data.auth.whatsappOtp', true);
        $this->postJson('/api/v1/auth/pin/forgot', ['mobile' => '98765 43210'])->assertOk();

        $sent = $this->sends();
        $this->assertCount(1, $sent);
        $this->assertSame('919876543210', $sent[0]['to']);
        $code = $this->bodyValues($sent[0])[0];
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $button = collect($sent[0]['template']['components'])->firstWhere('type', 'button');
        $this->assertSame(['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $code]]], $button);
        // ₹0.145 + 18% GST
        $this->assertEqualsWithDelta(0.1711, WhatsAppMessage::first()->cost, 0.0001);

        $this->postJson('/api/v1/auth/pin/reset', ['mobile' => '9876543210', 'code' => '000000', 'pin' => '7391'])
            ->assertStatus(422);
        $this->postJson('/api/v1/auth/pin/reset', ['mobile' => '9876543210', 'code' => $code, 'pin' => '7391'])
            ->assertOk();
        $this->postJson('/api/v1/auth/pin-login', ['identifier' => $user->phone, 'pin' => '7391'])->assertOk();

        // The code works once.
        $this->postJson('/api/v1/auth/pin/reset', ['mobile' => '9876543210', 'code' => $code, 'pin' => '1593'])
            ->assertStatus(422);
    }

    public function test_an_unknown_number_gets_the_same_answer_and_no_message(): void
    {
        $otp = $this->template(['name' => 'otp', 'category' => 'AUTHENTICATION', 'body' => 'Code {{1}}.', 'variables' => ['body' => [['source' => 'otp_code']]]]);
        $this->connect(['otp' => $otp->uuid]);
        $this->fakeSend();

        $this->postJson('/api/v1/auth/pin/forgot', ['mobile' => '9123456789'])->assertOk();
        $this->assertSame([], $this->sends());
    }

    /** @return array{0: User, 1: Business, 2: Product, 3: User} */
    private function shopAndCustomer(): array
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id, 'name' => 'Sharma Sweets', 'whatsapp' => '9000000001']);
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 120]);
        $customer = User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active, 'name' => 'Priya', 'phone' => '9000000002']);

        return [$owner, $business, $product, $customer];
    }

    private function placeOrder(User $customer, Business $business, Product $product): array
    {
        return $this->token($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 2]],
        ])->assertCreated()->json('data');
    }

    public function test_orders_message_both_the_shop_and_the_customer_once(): void
    {
        [$owner, $business, $product, $customer] = $this->shopAndCustomer();
        $toShop = $this->template([
            'name' => 'listee_new_order_shop',
            'body' => 'New order {{1}}: {{2}} · {{3}} from {{4}}.',
            'variables' => ['body' => [['source' => 'order_token'], ['source' => 'order_total'], ['source' => 'order_items'], ['source' => 'customer_name']]],
        ]);
        $accepted = $this->template();
        $this->connect(['order_placed_owner' => $toShop->uuid, 'order_accepted' => $accepted->uuid]);
        $this->fakeSend();

        $order = $this->placeOrder($customer, $business, $product);

        $sent = $this->sends();
        $this->assertCount(1, $sent);
        $this->assertSame('919000000001', $sent[0]['to']);
        $this->assertSame([$order['token'], '₹240', '2 items', 'Priya'], $this->bodyValues($sent[0]));

        $this->token($owner)->patchJson("/api/v1/business/orders/{$order['id']}/status", ['status' => 'confirmed'])->assertOk();

        $toCustomer = collect($this->sends())->where('to', '919000000002')->values();
        // After-response jobs of earlier requests run again on later ones in
        // tests; the order ref still lets each message out only once.
        $this->assertCount(1, $toCustomer);
        $this->assertSame('listee_order_accepted', $toCustomer[0]['template']['name']);
        $this->assertSame(['Priya', 'Sharma Sweets', $order['token']], $this->bodyValues($toCustomer[0]));
        $this->assertSame(0, WhatsAppMessage::where('status', 'failed')->count());
        $this->assertSame(2, WhatsAppMessage::count());
    }

    public function test_people_with_the_app_get_a_free_push_instead(): void
    {
        [$owner, $business, $product, $customer] = $this->shopAndCustomer();
        DeviceToken::create(['user_id' => $owner->id, 'token' => 'fcm-owner', 'platform' => 'android', 'last_used_at' => now()]);
        $toShop = $this->template(['name' => 'listee_new_order_shop']);
        $this->connect(['order_placed_owner' => $toShop->uuid]);
        $this->fakeSend();

        $this->placeOrder($customer, $business, $product);
        $this->assertSame([], $this->sends());

        // With the saving off, they get WhatsApp too.
        app(WhatsAppSettings::class)->update(['skipAppUsers' => false]);
        $this->placeOrder($customer, $business, $product);
        $this->assertCount(1, $this->sends());
    }

    public function test_nothing_is_sent_while_automatic_messages_are_off(): void
    {
        [, $business, $product, $customer] = $this->shopAndCustomer();
        $toShop = $this->template(['name' => 'listee_new_order_shop']);
        $this->connect(['order_placed_owner' => $toShop->uuid], ['autoMessages' => false]);
        Http::fake();

        $this->placeOrder($customer, $business, $product);

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::count());
    }

    public function test_nothing_is_sent_while_whatsapp_is_off_or_no_template_is_set(): void
    {
        [, $business, $product, $customer] = $this->shopAndCustomer();
        Http::fake();

        $this->placeOrder($customer, $business, $product);

        Http::assertNothingSent();
        $this->assertSame(0, WhatsAppMessage::count());
    }

    public function test_the_wallet_tracks_top_ups_and_costs(): void
    {
        $admin = $this->admin();
        $this->connect(); // ₹500

        $this->token($admin)->postJson('/api/v1/admin/whatsapp/wallet', ['action' => 'add', 'amount' => 250, 'note' => 'UPI to Meta'])
            ->assertOk()
            ->assertJsonPath('data.wallet.balance', 750)
            ->assertJsonPath('data.wallet.entries.0.note', 'UPI to Meta');

        WhatsAppMessage::create(['purpose' => 'test', 'phone' => '9111111111', 'status' => 'delivered', 'category' => 'marketing', 'cost' => 1.2862]);

        $state = $this->token($admin)->getJson('/api/v1/admin/whatsapp')->assertOk()->json('data.wallet');
        $this->assertSame(748.71, $state['balance']);
        // (₹748.71 − ₹20 kept back) ÷ ₹1.2862 a marketing message
        $this->assertSame(566, $state['messagesLeft']['marketing']);
        $this->assertSame(4258, $state['messagesLeft']['utility']);
        $this->assertSame(1, $state['today']['paid']);

        // Set to what Meta's Billing shows.
        $this->token($admin)->postJson('/api/v1/admin/whatsapp/wallet', ['action' => 'set', 'amount' => 100])
            ->assertOk()
            ->assertJsonPath('data.wallet.balance', 100);
    }

    public function test_a_paid_message_waits_when_the_wallet_is_low_but_a_free_one_goes(): void
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id]);
        $template = $this->template();
        $this->connect();
        app(WhatsAppWalletService::class)->setBalance(20.10, null); // minimum ₹20
        $this->fakeSend();
        $sender = app(WhatsAppSender::class);

        $message = $sender->send($template, '9111111111', 'order_accepted', businessId: $business->id);
        $this->assertSame('failed', $message->status);
        $this->assertStringContainsString('wallet is low', $message->error);

        // They wrote to us an hour ago: utility messages are free for 24 hours.
        DB::table('whatsapp_contacts')->insert(['phone' => '9111111111', 'last_inbound_at' => now()->subHour(), 'created_at' => now(), 'updated_at' => now()]);
        $message = $sender->send($template, '9111111111', 'order_accepted', businessId: $business->id);
        $this->assertSame('sent', $message->status);
        $this->assertSame(0.0, $message->cost);
    }

    public function test_daily_limits_hold_back_paid_messages(): void
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id]);
        $template = $this->template();
        $this->connect([], ['shopDailyLimit' => 2]);
        $this->fakeSend();
        $sender = app(WhatsAppSender::class);

        foreach (['9111111111', '9222222222', '9333333333'] as $phone) {
            $last = $sender->send($template, $phone, 'order_accepted', businessId: $business->id);
        }

        $this->assertCount(2, $this->sends());
        $this->assertSame('failed', $last->status);
        $this->assertStringContainsString("shop's WhatsApp limit", $last->error);
    }

    private function offerShop(?int $perMonth): array
    {
        Plan::factory()->create(['is_default' => true, 'modules' => ['whatsapp' => ['on' => true]], 'whatsapp_per_month' => $perMonth]);
        $owner = User::factory()->businessOwner()->create();
        // The shop pays for its offers from its WhatsApp balance.
        $business = Business::factory()->create(['owner_id' => $owner->id, 'name' => 'Sharma Sweets', 'whatsapp_balance' => 100]);
        $offer = $this->template([
            'name' => 'listee_shop_discount',
            'category' => 'MARKETING',
            'body' => 'Hi {{1}}, get {{2}} at {{3}}.',
            'buttons' => [['type' => 'URL', 'text' => 'Order now', 'url' => 'https://listee.org/b/{{1}}']],
            'variables' => [
                'body' => [['source' => 'customer_name'], ['source' => 'custom', 'label' => 'Discount'], ['source' => 'shop_name']],
                'buttons' => ['0' => ['source' => 'shop_slug']],
            ],
            'for_shops' => true,
        ]);

        return [$owner, $business, $offer];
    }

    public function test_a_shop_sends_an_offer_to_its_customer_book_from_its_balance(): void
    {
        [$owner, $business, $offer] = $this->offerShop(2);
        $this->connect();
        $this->fakeSend();
        foreach (['9111111111', '9222222222', '9333333333'] as $i => $phone) {
            ShopCustomer::create(['business_id' => $business->id, 'phone' => $phone, 'name' => "C{$i}", 'source' => 'manual', 'whatsapp_ok' => true]);
        }

        $this->token($owner)->getJson('/api/v1/business/whatsapp')
            ->assertOk()
            ->assertJsonPath('data.blockedReason', null)
            // No plan limit: the balance decides (₹100 / ₹1.50).
            ->assertJsonPath('data.quota.limit', null)
            ->assertJsonPath('data.affordable', 66)
            ->assertJsonPath('data.templates.0.fields.0.label', 'Discount');

        $this->token($owner)->postJson('/api/v1/business/whatsapp', ['template' => $offer->uuid, 'audience' => 'book'])
            ->assertStatus(422)->assertJsonValidationErrors('values.body.1');

        $this->token($owner)->postJson('/api/v1/business/whatsapp', [
            'template' => $offer->uuid,
            'audience' => 'book',
            'values' => ['body.1' => '20% off'],
        ])->assertCreated()->assertJsonPath('data.recipients', 3);

        $sent = $this->sends();
        $this->assertCount(3, $sent);
        $this->assertSame(['C2', '20% off', 'Sharma Sweets'], $this->bodyValues($sent[0]));
        $button = collect($sent[0]['template']['components'])->firstWhere('type', 'button');
        $this->assertSame($business->slug, $button['parameters'][0]['text']);
        // Three offers at ₹1.50 each came out of the shop's balance.
        $this->assertEquals(95.5, (float) $business->fresh()->whatsapp_balance);

        // Only one send a day.
        $this->token($owner)->getJson('/api/v1/business/whatsapp')
            ->assertJsonPath('data.blockedReason', 'One WhatsApp offer a day keeps customers from blocking you. Send again tomorrow.');
    }

    public function test_offers_pause_when_the_wallet_cannot_pay(): void
    {
        [$owner] = $this->offerShop(null);
        $this->connect();
        app(WhatsAppWalletService::class)->setBalance(20, null);

        $this->token($owner)->getJson('/api/v1/business/whatsapp')
            ->assertJsonPath('data.blockedReason', 'WhatsApp offers are paused for now. Please try again later.');
    }

    public function test_any_plan_can_send_but_the_balance_must_pay(): void
    {
        Plan::factory()->create(['is_default' => true, 'modules' => ['ordering' => ['on' => true]]]);
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id, 'whatsapp_balance' => 0]);
        $this->connect();
        $this->template(['name' => 'listee_shop_offer_t', 'category' => 'MARKETING', 'body' => 'Hi {{1}}', 'variables' => ['body' => [['source' => 'customer_name']]], 'for_shops' => true]);

        $this->token($owner)->getJson('/api/v1/business/whatsapp')
            ->assertJsonPath('data.blockedReason', 'Recharge your WhatsApp balance to send offers (₹1.5 a message). Balance now ₹0.');

        $business->forceFill(['whatsapp_balance' => 10])->save();
        $this->token($owner)->getJson('/api/v1/business/whatsapp')->assertJsonPath('data.blockedReason', null);
    }

    public function test_numbers_that_replied_stop_get_no_offers(): void
    {
        [$owner, $business, $offer] = $this->offerShop(null);
        $this->connect();
        $this->fakeSend();
        ShopCustomer::create(['business_id' => $business->id, 'phone' => '9111111111', 'name' => 'A', 'source' => 'manual', 'whatsapp_ok' => true]);
        ShopCustomer::create(['business_id' => $business->id, 'phone' => '9222222222', 'name' => 'B', 'source' => 'manual', 'whatsapp_ok' => true]);

        $this->webhook([
            'contacts' => [['wa_id' => '919111111111', 'profile' => ['name' => 'A']]],
            'messages' => [['from' => '919111111111', 'id' => 'wamid.in1', 'type' => 'text', 'text' => ['body' => 'Stop']]],
        ])->assertOk();

        // Writing to us also opens their free 24-hour window.
        $this->assertTrue(app(WhatsAppSender::class)->windowOpen('9111111111'));

        $this->token($owner)->postJson('/api/v1/business/whatsapp', [
            'template' => $offer->uuid, 'audience' => 'book', 'values' => ['body.1' => '10% off'],
        ])->assertCreated()->assertJsonPath('data.recipients', 1);
        $this->assertSame('919222222222', $this->sends()[0]['to']);
    }

    public function test_a_shop_sends_to_chosen_customers_and_sees_the_report(): void
    {
        [$owner, $business, $offer] = $this->offerShop(null);
        $this->connect();
        $this->fakeSend();
        foreach (['9111111111', '9222222222', '9333333333'] as $i => $phone) {
            ShopCustomer::create(['business_id' => $business->id, 'phone' => $phone, 'name' => "C{$i}", 'source' => 'manual', 'whatsapp_ok' => true]);
        }

        $this->token($owner)->getJson('/api/v1/business/whatsapp/people')
            ->assertOk()->assertJsonCount(3, 'data.people')
            ->assertJsonPath('data.people.0.groups', ['book']);

        // Only the shop's own people: a stranger's number is dropped.
        $this->token($owner)->postJson('/api/v1/business/whatsapp', [
            'template' => $offer->uuid, 'audience' => 'picked', 'values' => ['body.1' => '10% off'],
            'phones' => ['9222222222', '9999999999'],
        ])->assertCreated()->assertJsonPath('data.recipients', 1);
        $this->assertSame('919222222222', $this->sends()[0]['to']);

        $report = $this->token($owner)->getJson('/api/v1/business/whatsapp/report')
            ->assertOk()
            ->assertJsonPath('data.totals.campaigns', 1)
            ->assertJsonPath('data.totals.sent', 1)
            ->assertJsonPath('data.campaigns.0.audience', 'Chosen customers')
            ->assertJsonPath('data.campaigns.0.values', ['10% off']);

        $this->token($owner)->getJson('/api/v1/business/whatsapp/report/'.$report->json('data.campaigns.0.id'))
            ->assertOk()->assertJsonCount(1, 'data.messages')->assertJsonPath('data.messages.0.name', 'C1');
        $this->token($owner)->getJson('/api/v1/business/whatsapp/report/'.$report->json('data.campaigns.0.id').'?status=failed')
            ->assertOk()->assertJsonCount(0, 'data.messages');
    }

    public function test_a_shop_keeps_offers_before_and_after_approval(): void
    {
        [$owner, $business, $offer] = $this->offerShop(null);
        $this->connect();
        $this->fakeSend();
        ShopCustomer::create(['business_id' => $business->id, 'phone' => '9111111111', 'name' => 'A', 'source' => 'manual', 'whatsapp_ok' => true]);

        $kinds = collect($this->token($owner)->getJson('/api/v1/business/whatsapp')->assertOk()->json('data.kinds'))->keyBy('key');
        // Approved: ready to send. Not sent to WhatsApp yet: can still be filled in and kept.
        $this->assertSame('ready', $kinds['listee_shop_discount']['status']);
        $this->assertSame('soon', $kinds['listee_new_arrival']['status']);
        $this->assertSame(['body.2', 'body.3'], array_column($kinds['listee_new_arrival']['fields'], 'key'));

        $this->token($owner)->postJson('/api/v1/business/whatsapp/drafts', [
            'kind' => 'listee_new_arrival', 'values' => ['body.2' => 'Kaju roll', 'body.3' => 'Fresh today'], 'audience' => 'book',
        ])->assertCreated();
        $this->assertSame('Kaju roll', $this->token($owner)->getJson('/api/v1/business/whatsapp')->json('data.drafts.0.values')['body.2']);
        $this->token($owner)->postJson('/api/v1/business/whatsapp/drafts', ['kind' => 'not_a_message', 'audience' => 'book'])
            ->assertStatus(422);

        $draft = $this->token($owner)->postJson('/api/v1/business/whatsapp/drafts', [
            'kind' => 'listee_shop_discount', 'values' => ['body.1' => '20% off'], 'audience' => 'book',
        ])->json('data.drafts.0.id');
        $this->token($owner)->postJson('/api/v1/business/whatsapp', [
            'template' => $offer->uuid, 'audience' => 'book', 'values' => ['body.1' => '20% off'], 'draft' => $draft,
        ])->assertCreated();
        $this->token($owner)->getJson('/api/v1/business/whatsapp')->assertJsonPath('data.drafts.0.timesSent', 1);

        $this->token($owner)->deleteJson("/api/v1/business/whatsapp/drafts/{$draft}")->assertOk()->assertJsonCount(1, 'data.drafts');
    }

    public function test_meta_checks_the_webhook_url_with_the_verify_token(): void
    {
        $this->connect([], ['verifyToken' => 'listee_verify_123']);

        $this->get('/api/v1/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=42')->assertForbidden();
        $this->get('/api/v1/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=listee_verify_123&hub.challenge=42')
            ->assertOk()
            ->assertSeeText('42');
    }

    public function test_the_webhook_needs_a_valid_signature_and_keeps_statuses_and_costs(): void
    {
        $this->connect();
        $template = $this->template(['status' => 'PENDING', 'wa_template_id' => '777']);
        $read = WhatsAppMessage::create(['template_id' => $template->id, 'purpose' => 'test', 'phone' => '9111111111', 'status' => 'sent', 'wamid' => 'wamid.1', 'category' => 'utility', 'cost' => 0.1711]);
        $free = WhatsAppMessage::create(['template_id' => $template->id, 'purpose' => 'test', 'phone' => '9222222222', 'status' => 'sent', 'wamid' => 'wamid.2', 'category' => 'utility', 'cost' => 0.1711]);
        $failed = WhatsAppMessage::create(['template_id' => $template->id, 'purpose' => 'test', 'phone' => '9333333333', 'status' => 'sent', 'wamid' => 'wamid.3', 'category' => 'marketing', 'cost' => 1.2862]);

        $status = fn (string $id, string $state, array $extra = []) => ['statuses' => [['id' => $id, 'status' => $state, 'recipient_id' => '91'] + $extra]];

        $this->webhook($status('wamid.1', 'read'), secret: 'wrong')->assertStatus(401);

        $this->webhook($status('wamid.1', 'read', ['pricing' => ['billable' => true, 'category' => 'marketing', 'pricing_model' => 'PMP']]))->assertOk();
        // A late "delivered" never moves it back.
        $this->webhook($status('wamid.1', 'delivered'))->assertOk();
        $this->assertSame('read', $read->fresh()->status);
        // Meta billed it as marketing: the cost follows Meta.
        $this->assertEqualsWithDelta(1.2862, $read->fresh()->cost, 0.0001);
        $this->assertSame('marketing', $read->fresh()->category);

        // Inside the customer service window Meta doesn't bill it.
        $this->webhook($status('wamid.2', 'delivered', ['pricing' => ['billable' => false, 'category' => 'service', 'type' => 'free_customer_service']]))->assertOk();
        $this->assertSame(0.0, $free->fresh()->cost);

        // Not delivered: no charge.
        $this->webhook($status('wamid.3', 'failed', ['errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]))->assertOk();
        $this->assertSame('failed', $failed->fresh()->status);
        $this->assertSame(0.0, $failed->fresh()->cost);

        $this->webhook(['event' => 'REJECTED', 'message_template_id' => 777, 'message_template_name' => 'listee_order_accepted', 'message_template_language' => 'en', 'reason' => 'INVALID_FORMAT'], 'message_template_status_update')->assertOk();
        $this->assertSame('REJECTED', $template->fresh()->status);
        $this->assertSame('INVALID_FORMAT', $template->fresh()->rejection_reason);
    }
}
