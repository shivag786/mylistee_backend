<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\WhatsAppTemplateService;
use App\Services\WhatsApp\WhatsAppWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Listee's own greeting: counts, cost before sending, name / no-name templates, nobody twice. */
class WhatsAppBroadcastTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin/whatsapp/broadcasts';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.'.Str::random(12)]]])]);
        app(WhatsAppSettings::class)->update([
            'enabled' => true, 'token' => 'meta-token', 'phoneNumberId' => '1383430401525653', 'wabaId' => '1080452131420166',
            'rates' => ['marketing' => 1], 'gstPercent' => 18, 'minBalance' => 20, 'dailyLimit' => 1,
        ]);
    }

    private function wallet(float $amount): void
    {
        app(WhatsAppWalletService::class)->add($amount, 'topup', null, null);
    }

    private function signIn(?User $user = null): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken(($user ?? User::factory()->admin()->create(['phone' => null]))->createToken('api')->plainTextToken);
    }

    /** A ready-made greeting, approved by Meta. */
    private function approved(string $greeting): string
    {
        $p = collect(WhatsAppTemplateService::PRESETS)->firstWhere('greeting', $greeting);

        return WhatsAppTemplate::create([
            'name' => $p['name'], 'language' => 'en', 'category' => $p['category'], 'body' => $p['body'], 'status' => 'APPROVED',
            'variables' => ['header' => null, 'body' => $p['bodyVars'], 'buttons' => []],
        ])->uuid;
    }

    private function customers(): void
    {
        User::factory()->create(['name' => 'Priya', 'phone' => '9876500001']);
        User::factory()->create(['name' => 'Ravi', 'phone' => '+919876500002']);
        User::factory()->create(['name' => 'Listee User', 'phone' => '9876500003']);
        User::factory()->create(['name' => 'No Mobile', 'phone' => null]);
        User::factory()->create(['name' => 'Stopped', 'phone' => '9876500004']);
        DB::table('whatsapp_opt_outs')->insert(['phone' => '9876500004', 'created_at' => now()]);
        User::factory()->create(['name' => 'Demo', 'phone' => '9876500005'])->forceFill(['is_demo' => true])->save();
    }

    public function test_the_admin_sees_customers_and_shops_apart_and_the_cost_first(): void
    {
        $this->customers();
        $owner = User::factory()->businessOwner()->create(['phone' => '9876500010']);
        Business::factory()->create(['owner_id' => $owner->id, 'name' => 'Chai Point', 'status' => 'active']);
        $this->wallet(500);
        $named = $this->approved('customers');
        $plain = $this->approved('customersPlain');

        $this->signIn()->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.groups.0', ['key' => 'customers', 'label' => 'Customers', 'total' => 5, 'withMobile' => 4, 'withName' => 3, 'withoutName' => 1, 'stopped' => 1])
            ->assertJsonPath('data.groups.1.total', 1)
            ->assertJsonPath('data.groups.1.withMobile', 1)
            ->assertJsonCount(2, 'data.templates');

        // Two with a name + one without = 3 × ₹1.18.
        $this->signIn()->getJson(self::URL."/preview?audience=customers&template={$named}&plainTemplate={$plain}")->assertOk()
            ->assertJsonPath('data.first', 2)->assertJsonPath('data.second', 1)->assertJsonPath('data.recipients', 3)
            ->assertJsonPath('data.cost', 3.54)->assertJsonPath('data.affordable', true)->assertJsonMissingPath('data.people');
        $this->signIn()->getJson(self::URL."/preview?audience=customers&template={$named}")->assertOk()
            ->assertJsonPath('data.recipients', 2)->assertJsonPath('data.skippedNoName', 1);
        Http::assertNothingSent();
    }

    public function test_people_with_a_name_get_it_and_the_others_get_the_plain_one_once(): void
    {
        $this->customers();
        $this->wallet(500);
        $body = ['audience' => 'customers', 'template' => $this->approved('customers'), 'plainTemplate' => $this->approved('customersPlain')];

        // The daily limit here is 1: the admin's own greeting isn't held back by it.
        $this->signIn()->postJson(self::URL, $body)->assertOk()->assertJsonPath('data.recipients', 3);

        $sent = Http::recorded()->map(fn ($pair) => $pair[0]->data())->keyBy('to');
        $this->assertEqualsCanonicalizing(['919876500001', '919876500002', '919876500003'], $sent->keys()->map(fn ($k) => (string) $k)->all());
        $this->assertSame('listee_new_year_customer', $sent['919876500001']['template']['name']);
        $this->assertStringContainsString('Priya', json_encode($sent['919876500001']));
        $this->assertSame('listee_new_year_customer_plain', $sent['919876500003']['template']['name']);
        // …and it doesn't use up the day's limit for order updates.
        $this->assertSame(0, app(WhatsAppWalletService::class)->paidSince(now()->subDay()));

        $this->signIn()->getJson(self::URL)->assertJsonPath('data.recent.0.sent', 3)
            ->assertJsonPath('data.recent.0.cost', 3.54)->assertJsonPath('data.recent.0.status', 'done');

        // Nobody twice; a failed one may be tried again.
        $this->signIn()->postJson(self::URL, $body)->assertStatus(422);
        WhatsAppMessage::query()->where('phone', '9876500001')->update(['status' => 'failed', 'cost' => 0]);
        $this->signIn()->postJson(self::URL, $body)->assertOk()->assertJsonPath('data.recipients', 1);
    }

    public function test_a_shop_is_greeted_by_its_name(): void
    {
        $owner = User::factory()->businessOwner()->create(['phone' => '9876500010']);
        Business::factory()->create(['owner_id' => $owner->id, 'name' => 'Chai Point', 'status' => 'active']);
        $this->wallet(500);

        $this->signIn()->postJson(self::URL, ['audience' => 'shops', 'template' => $this->approved('shops')])
            ->assertOk()->assertJsonPath('data.recipients', 1);
        $this->assertStringContainsString('Chai Point', WhatsAppMessage::query()->sole()->body);
    }

    public function test_one_shop_gets_its_real_greeting_first_and_is_left_out_later(): void
    {
        foreach (['9876500010' => 'Chai Point', '9876500011' => 'Momo Corner'] as $phone => $name) {
            Business::factory()->create(['owner_id' => User::factory()->businessOwner()->create(['phone' => (string) $phone])->id, 'name' => $name, 'status' => 'active']);
        }
        DB::table('whatsapp_opt_outs')->insert(['phone' => '9876500099', 'created_at' => now()]);
        $this->wallet(500);
        $body = ['audience' => 'shops', 'template' => $this->approved('shops')];

        $this->signIn()->postJson(self::URL.'/one', $body + ['phone' => '+91 98765 00010'])->assertOk()
            ->assertJsonPath('data', ['name' => 'Chai Point', 'inGroup' => true]);
        $this->assertStringContainsString('Chai Point', WhatsAppMessage::query()->sole()->body);
        $this->signIn()->postJson(self::URL.'/one', $body + ['phone' => '9876500077'])->assertOk()->assertJsonPath('data.inGroup', false);
        $this->assertStringContainsString('Sharma Sweets', WhatsAppMessage::query()->where('phone', '9876500077')->sole()->body);
        $this->signIn()->postJson(self::URL.'/one', $body + ['phone' => '9876500099'])->assertStatus(422);
        $this->signIn()->postJson(self::URL.'/one', $body + ['phone' => '123'])->assertStatus(422);
        $this->signIn(User::factory()->create())->postJson(self::URL.'/one', $body + ['phone' => '9876500010'])->assertForbidden();

        $this->signIn()->postJson(self::URL, $body)->assertOk()->assertJsonPath('data.recipients', 1);
        $this->assertSame(1, WhatsAppMessage::query()->where('phone', '9876500010')->count());
    }

    public function test_nothing_goes_without_money_or_to_a_non_admin_or_with_a_wrong_template(): void
    {
        $this->customers();
        $named = $this->approved('customers');
        $order = WhatsAppTemplate::create(['name' => 'order', 'language' => 'en', 'category' => 'UTILITY', 'body' => 'Order {{1}} ready.', 'status' => 'APPROVED',
            'variables' => ['header' => null, 'body' => [['source' => 'order_token']], 'buttons' => []]])->uuid;
        $this->wallet(21);

        $this->signIn()->postJson(self::URL, ['audience' => 'customers', 'template' => $named])->assertStatus(422);
        $this->wallet(500);
        $this->signIn()->postJson(self::URL, ['audience' => 'customers', 'template' => $order])->assertStatus(422);
        $this->signIn()->postJson(self::URL, ['audience' => 'customers', 'template' => $named, 'plainTemplate' => $named])->assertStatus(422);
        $this->signIn(User::factory()->create())->postJson(self::URL, ['audience' => 'customers', 'template' => $named])->assertForbidden();
        Http::assertNothingSent();
    }
}
