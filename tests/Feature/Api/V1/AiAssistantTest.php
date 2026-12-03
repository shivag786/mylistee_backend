<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\User;
use App\Services\SettingService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The vendor app's AI assistant: admin switch, plan module, monthly limit. */
class AiAssistantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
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

    private function aiInFreePlan(bool $on = true): void
    {
        $modules = collect(array_keys(config('plan_modules')))
            ->mapWithKeys(fn ($id) => [$id => ['on' => $id === 'ai_assistant' ? $on : true, 'days' => null]])
            ->all();
        $this->as(User::factory()->admin()->create())
            ->patchJson('/api/v1/admin/plans/free', ['modules' => $modules])
            ->assertOk();
    }

    private function fakeOpenAi(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response([
                'choices' => [['message' => ['content' => json_encode(['suggestions' => [
                    ['title' => 'Chai happy hour', 'body' => '20% off 4–6 pm'],
                    ['title' => 'Free biscuit', 'body' => 'With every 2 chais'],
                ]])]]],
            ]),
        ]);
    }

    private function geminiReply(array $suggestions): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => json_encode(['suggestions' => $suggestions])]]]]]];
    }

    public function test_gemini_is_the_default_provider(): void
    {
        app(SettingService::class)->set(['aiEnabled' => true, 'geminiApiKey' => 'AQ.test', 'geminiModel' => 'gemini-3.1-flash-lite']);
        $this->aiInFreePlan();
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiReply([['text' => 'Pune runs on our chai.']])),
        ]);
        [$owner] = $this->shop();

        $this->as($owner)->getJson('/api/v1/business/ai')->assertOk()->assertJsonPath('data.available', true);
        $this->as($owner)->postJson('/api/v1/business/ai/generate', ['kind' => 'product_description', 'input' => ['name' => 'Masala chai']])
            ->assertOk()
            ->assertJsonPath('data.suggestions.0.text', 'Pune runs on our chai.')
            ->assertJsonPath('data.used', 1);

        Http::assertSent(fn ($r) => str_contains($r->url(), 'models/gemini-3.1-flash-lite:generateContent')
            && $r->hasHeader('x-goog-api-key', 'AQ.test')
            && str_contains(json_encode($r->data()), 'Masala chai'));
    }

    public function test_ready_offers_fit_the_offer_form(): void
    {
        app(SettingService::class)->set(['aiEnabled' => true, 'geminiApiKey' => 'AQ.test']);
        $this->aiInFreePlan();
        [$owner, $shop] = $this->shop();
        $chai = \App\Models\Product::factory()->create(['business_id' => $shop->id, 'name' => 'Masala Chai']);
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->geminiReply([
                ['name' => 'Chai hour', 'type' => 'happy_hour', 'discountType' => 'percentage', 'value' => 15,
                    'dailyStart' => '4:00', 'dailyEnd' => '18:00', 'days' => 99, 'item' => 'masala chai', 'why' => 'Slow afternoons'],
                ['name' => 'Two for one', 'type' => 'bogo', 'value' => 0, 'buyQty' => 1, 'getQty' => 1, 'days' => 3, 'item' => 'Unknown dish'],
                ['name' => 'Free spin', 'type' => 'spin', 'value' => 10],
                ['name' => 'Too big', 'type' => 'percentage', 'value' => 95],
            ])),
        ]);

        $this->as($owner)->postJson('/api/v1/business/ai/generate', ['kind' => 'promotion_ideas'])
            ->assertOk()
            ->assertJsonCount(2, 'data.suggestions')
            ->assertJsonPath('data.suggestions.0.type', 'happy_hour')
            ->assertJsonPath('data.suggestions.0.dailyStart', '04:00')
            ->assertJsonPath('data.suggestions.0.days', 30)
            ->assertJsonPath('data.suggestions.0.productId', $chai->uuid)
            ->assertJsonPath('data.suggestions.0.productName', 'Masala Chai')
            ->assertJsonPath('data.suggestions.1.type', 'bogo')
            ->assertJsonPath('data.suggestions.1.productId', null)
            ->assertJsonPath('data.suggestions.1.value', null)
            ->assertJsonPath('data.used', 1);
    }

    public function test_gemini_falls_back_when_model_is_overloaded(): void
    {
        app(SettingService::class)->set(['aiEnabled' => true, 'geminiApiKey' => 'AQ.test', 'geminiModel' => 'gemini-3.8-flash']);
        $this->aiInFreePlan();
        Http::fake([
            '*/models/gemini-3.8-flash:*' => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503),
            '*/models/gemini-3.1-flash-lite:*' => Http::response($this->geminiReply([['title' => 'Tip', 'body' => 'Put the QR on the counter.']])),
        ]);
        [$owner] = $this->shop();

        $this->as($owner)->postJson('/api/v1/business/ai/generate', ['kind' => 'sales_tips'])
            ->assertOk()
            ->assertJsonPath('data.suggestions.0.title', 'Tip');
    }

    public function test_bad_gemini_key_gives_a_clear_error(): void
    {
        app(SettingService::class)->set(['aiEnabled' => true, 'geminiApiKey' => 'bad']);
        $this->aiInFreePlan();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'API key not valid', 'details' => [['reason' => 'API_KEY_INVALID']]]], 400)]);
        [$owner] = $this->shop();

        $this->as($owner)->postJson('/api/v1/business/ai/generate', ['kind' => 'sales_tips'])
            ->assertStatus(502)
            ->assertJsonPath('message', 'The AI key set by Listee is not working. Please tell Listee support.');
        $this->as($owner)->getJson('/api/v1/business/ai')->assertJsonPath('data.used', 0);
    }

    public function test_owner_gets_suggestions_when_on_and_in_plan(): void
    {
        app(SettingService::class)->set(['aiEnabled' => true, 'aiProvider' => 'openai', 'openaiApiKey' => 'sk-test', 'aiMonthlyLimit' => 5]);
        $this->aiInFreePlan();
        $this->fakeOpenAi();
        [$owner] = $this->shop();

        $this->as($owner)->getJson('/api/v1/business/ai')
            ->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.inPlan', true)
            ->assertJsonPath('data.used', 0);

        $this->as($owner)->postJson('/api/v1/business/ai/generate', ['kind' => 'sales_tips'])
            ->assertOk()
            ->assertJsonCount(2, 'data.suggestions')
            ->assertJsonPath('data.suggestions.0.title', 'Chai happy hour')
            ->assertJsonPath('data.used', 1);

        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer sk-test')
            && str_contains(json_encode($r->data()), 'Chai Point'));
    }

    public function test_refused_when_not_in_plan_or_switched_off(): void
    {
        $this->fakeOpenAi();
        [$owner] = $this->shop();

        // On, but the plan has no AI module (unset plans never include it).
        app(SettingService::class)->set(['aiEnabled' => true, 'aiProvider' => 'openai', 'openaiApiKey' => 'sk-test']);
        $this->as($owner)->getJson('/api/v1/business/ai')->assertOk()->assertJsonPath('data.inPlan', false);
        $this->as($owner)->postJson('/api/v1/business/ai/generate', ['kind' => 'sales_tips'])->assertForbidden();

        // In the plan, but the admin switched it off.
        $this->aiInFreePlan();
        app(SettingService::class)->set(['aiEnabled' => false]);
        $this->as($owner)->postJson('/api/v1/business/ai/generate', ['kind' => 'sales_tips'])->assertStatus(503);

        Http::assertNothingSent();
    }

    public function test_monthly_limit_and_required_input(): void
    {
        app(SettingService::class)->set(['aiEnabled' => true, 'aiProvider' => 'openai', 'openaiApiKey' => 'sk-test']);
        $this->aiInFreePlan();
        // The limit lives on the plan now.
        $this->as(User::factory()->admin()->create())
            ->patchJson('/api/v1/admin/plans/free', ['aiAnswersPerMonth' => 1])
            ->assertOk()
            ->assertJsonPath('data.limits.aiAnswersPerMonth', 1);
        $this->fakeOpenAi();
        [$owner] = $this->shop();

        $this->as($owner)->postJson('/api/v1/business/ai/generate', ['kind' => 'product_description'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name', 'errors');

        $this->as($owner)->postJson('/api/v1/business/ai/generate', ['kind' => 'push_message'])->assertOk();
        $this->as($owner)->postJson('/api/v1/business/ai/generate', ['kind' => 'push_message'])->assertStatus(422);
    }

    public function test_api_key_never_leaves_the_server(): void
    {
        $admin = User::factory()->admin()->create();
        $this->as($admin)->putJson('/api/v1/admin/settings', ['openaiApiKey' => 'sk-secret', 'aiEnabled' => true])
            ->assertOk()
            ->assertJsonPath('data.openaiApiKey', '')
            ->assertJsonPath('data.openaiApiKeySet', true);

        $this->assertStringNotContainsString('sk-secret', $this->getJson('/api/v1/config')->getContent());
    }

    public function test_customer_sounds_reach_the_app_config(): void
    {
        $this->getJson('/api/v1/config')
            ->assertOk()
            ->assertJsonPath('data.customerSounds.enabled', true)
            ->assertJsonPath('data.customerSounds.placed', null);
    }
}
