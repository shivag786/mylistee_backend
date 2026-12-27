<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\GamePlay;
use App\Models\GameRun;
use App\Models\Offer;
use App\Models\Product;
use App\Models\Reward;
use App\Models\ShopCustomer;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\WhatsAppWalletService;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Food Tower: the shop starts a game with prizes, anyone plays, a winner takes one prize into the wallet. */
class GameTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Business $shop;

    private Product $coffee;

    private Product $burger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->atNoon();
        $this->seed(PlanSeeder::class);
        $this->owner = User::factory()->businessOwner()->create();
        $this->shop = Business::factory()->create(['owner_id' => $this->owner->id]);
        $this->coffee = Product::factory()->create(['business_id' => $this->shop->id, 'name' => 'Cold coffee', 'mrp' => 100, 'selling_price' => 80]);
        $this->burger = Product::factory()->create(['business_id' => $this->shop->id, 'name' => 'Veg burger', 'mrp' => null, 'selling_price' => 90]);
        config()->set('games.shops', [$this->shop->slug]);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    private function guest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders();
    }

    /** @return array<string, mixed> */
    private function setup1(array $extra = []): array
    {
        return $extra + ['hours' => 24, 'show' => 2, 'prizes' => [
            ['kind' => 'product', 'price' => 59, 'items' => [['productId' => $this->coffee->uuid]]],
            ['kind' => 'combo', 'price' => 200, 'items' => [
                ['productId' => $this->coffee->uuid], ['productId' => $this->burger->uuid, 'quantity' => 2],
            ]],
        ]];
    }

    private function begin(string $game = 'burger', array $extra = [])
    {
        return $this->as($this->owner)->postJson("/api/v1/business/games/{$game}/start", $this->setup1($extra));
    }

    private function play(int $layers, ?User $as = null, string $game = 'burger', int $seconds = 30): array
    {
        $on = $as ? $this->as($as) : $this->guest();
        $token = $on->postJson('/api/v1/games/start', ['businessSlug' => $this->shop->slug, 'game' => $game])->assertOk()->json('data.token');
        $this->travel($seconds)->seconds();

        return [$token, $on->postJson('/api/v1/games/finish', ['token' => $token, 'layers' => $layers])->assertOk()->json('data')];
    }

    /** What a guest's play won, seen after signing in. */
    private function unlock(string $token, ?User $as = null): array
    {
        return $this->as($as ?? User::factory()->create())->postJson('/api/v1/games/finish', ['token' => $token, 'layers' => 0])->assertOk()->json('data');
    }

    private function claim(User $user, string $token, ?string $prize = null)
    {
        return $this->as($user)->postJson('/api/v1/games/claim', ['token' => $token, 'prizeId' => $prize]);
    }

    public function test_only_chosen_shops_have_games_and_the_dashboard_shows_four(): void
    {
        $dash = $this->as($this->owner)->getJson('/api/v1/business/dashboard')->assertOk();
        $this->assertSame(['spin', 'burger', 'icecream', 'cake'], array_column($dash->json('data.games'), 'game'));
        $dash->assertJsonPath('data.dailyIdea.showPopup', false)->assertJsonPath('data.games.1.running', false);

        config()->set('games.shops', []);
        $dash = $this->as($this->owner)->getJson('/api/v1/business/dashboard')->assertOk();
        $this->assertNull($dash->json('data.games'));
        $this->as($this->owner)->getJson('/api/v1/business/games')->assertNotFound();
        $this->as($this->owner)->getJson('/api/v1/business/games/burger')->assertNotFound();
        // The wheel is in every shop, and so is its report.
        $this->as($this->owner)->getJson('/api/v1/business/games/spin')->assertOk()->assertJsonPath('data.game', 'spin');
        $this->begin()->assertNotFound();
        $this->guest()->getJson("/api/v1/businesses/{$this->shop->slug}")->assertOk()->assertJsonPath('data.games', []);
    }

    public function test_the_shop_page_leaves_out_games_that_are_off_and_wears_the_festival(): void
    {
        $page = fn () => $this->guest()->getJson("/api/v1/businesses/{$this->shop->slug}")->assertOk();

        $this->travelTo('2026-12-25 12:00:00');
        $page()->assertJsonPath('data.festival', 'xmas')
            ->assertJsonPath('data.games', [])->assertJsonMissingPath('data.lockedGames');

        // The shops' midnight, not the server's: 26 Dec 18:29 UTC is still the 26th in India.
        $this->travelTo('2026-12-26 18:29:00');
        $page()->assertJsonPath('data.festival', 'xmas');
        $this->travelTo('2026-12-26 18:31:00');
        $page()->assertJsonPath('data.festival', null);
    }

    public function test_every_shop_has_the_games_but_its_page_opens_with_them_only_when_one_runs(): void
    {
        $zone = fn (bool $open) => $this->guest()->getJson("/api/v1/businesses/{$this->shop->slug}")->assertOk()->assertJsonPath('data.gameZone', $open);
        // Named: always there, even with nothing to play.
        $zone(true);

        config()->set('games.shops', ['another-shop', '*']);
        $zone(false);
        $this->assertCount(4, $this->as($this->owner)->getJson('/api/v1/business/dashboard')->assertOk()->json('data.games'));

        $this->begin();
        $zone(true)->assertJsonCount(1, 'data.games');
        $this->as($this->owner)->postJson('/api/v1/business/games/burger/stop')->assertOk();
        $zone(false);

        // The wheel alone opens it too.
        Offer::factory()->count(2)->create(['business_id' => $this->shop->id]);
        $zone(true);
    }

    public function test_layers_on_the_way_have_prizes_of_their_own(): void
    {
        $small = ['kind' => 'product', 'price' => 72, 'items' => [['productId' => $this->coffee->uuid]]];
        $with = fn (array $prize) => ['prizes' => [...$this->setup1()['prizes'], $prize]];
        $this->begin(extra: ['safePrize' => $small])->assertJsonValidationErrors(['safePrize']); // an old page
        $this->begin(extra: $with(['at' => 5, 'price' => 80] + $small))->assertJsonValidationErrors(['prizes.2']);
        $this->begin(extra: $with(['at' => 6] + $small))->assertJsonValidationErrors(['prizes.2.at']);
        $this->begin(extra: $with(['at' => 5] + $small))->assertOk()
            ->assertJsonPath('data.choices.layers', [5])->assertJsonPath('data.run.prizes.2.at', 5)->assertJsonPath('data.run.prizes.2.name', 'Cold coffee')
            ->assertJsonPath('data.run.prizes.0.at', null)->assertJsonCount(3, 'data.run.prizes');
        $this->guest()->getJson("/api/v1/businesses/{$this->shop->slug}")->assertOk()
            ->assertJsonPath('data.games.0.safe.0.prize.name', 'Cold coffee')->assertJsonPath('data.games.0.prizes', 2);

        [, $end] = $this->play(4);
        $this->assertSame([], $end['prizes']);

        $customer = User::factory()->create();
        [$token, $end] = $this->play(6);
        // A guest learns that a prize waits, not which one.
        $this->assertSame([false, 6, true, []], [$end['won'], $end['layers'], $end['locked'], $end['prizes']]);
        $end = $this->unlock($token, $customer);
        $this->assertSame([false, 6, false], [$end['won'], $end['layers'], $end['locked']]);
        $this->assertCount(1, $end['prizes']);
        $this->assertEquals(72, $end['prizes'][0]['price']);
        $this->claim($customer, $token, $end['prizes'][0]['id'])->assertOk()->assertJsonPath('data.reward.title', 'Cold coffee for ₹72');
        $this->claim($customer, $token, $end['prizes'][0]['id'])->assertJsonValidationErrors(['token']);
        // One prize a day from a game.
        [$token, $end] = $this->play(10, $customer);
        $this->assertTrue($end['won'] && $end['doneToday']);
        $this->assertSame([], $end['prizes']);
        // The next day: the same one is not held twice; finishing wins the big ones only.
        $this->as($this->owner)->postJson('/api/v1/business/games/burger/stop')->assertOk()->assertJsonPath('data.last.prizes.2.won', 1);
        $this->begin(extra: ['hours' => 168] + $with(['at' => 5] + $small))->assertOk();
        [$token] = $this->play(5);
        $end = $this->unlock($token);
        $this->claim($customer, $token, $end['prizes'][0]['id'])->assertJsonValidationErrors(['prizeId']);
        $this->travel(1)->days();
        [$token, $end] = $this->play(5, $customer);
        $this->claim($customer, $token, $end['prizes'][0]['id'])->assertOk();
        $this->travel(1)->days();
        [, $end] = $this->play(5, $customer);
        $this->assertTrue($end['prizes'][0]['held']);
        [, $end] = $this->play(10, $customer);
        $this->assertCount(2, $end['prizes']);
        $this->assertFalse(in_array(72, array_column($end['prizes'], 'price')));

        $this->as($this->owner)->getJson('/api/v1/business/games/burger')->assertOk()->assertJsonPath('data.run.prizes.2.won', 1)->assertJsonPath('data.won', 2);
    }

    public function test_a_demo_customer_wins_again_and_again_without_coins(): void
    {
        $demo = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->as($this->owner)->patchJson("/api/v1/admin/customers/{$demo->uuid}/demo", ['demo' => true])->assertForbidden();
        $this->as($admin)->patchJson("/api/v1/admin/customers/{$demo->uuid}/demo", ['demo' => true])->assertOk()->assertJsonPath('data.isDemo', true);
        $demo->refresh();

        $this->begin();
        $this->as($demo)->getJson("/api/v1/businesses/{$this->shop->slug}")->assertJsonPath('data.games.0.won', true);
        for ($i = 0; $i < 2; $i++) {
            [$token, $end] = $this->play(10, $demo);
            $prize = collect($end['prizes'])->firstWhere('name', 'Cold coffee');
            $this->assertFalse($prize['held']);
            $this->claim($demo, $token, $prize['id'])->assertOk();
        }

        $offers = Offer::factory()->count(2)->create(['business_id' => $this->shop->id, 'remaining_quantity' => 1]);
        for ($i = 0; $i < 2; $i++) {
            $this->as($demo)->postJson('/api/v1/spinner/spin', ['businessSlug' => $this->shop->slug])->assertSuccessful();
        }
        $this->assertSame([1, 1], $offers->map(fn (Offer $o) => $o->fresh()->remaining_quantity)->all());
        $this->assertSame(4, $demo->rewards()->count());
        $this->assertSame(0, $demo->coinBalance());
        $this->as($demo)->getJson("/api/v1/businesses/{$this->shop->slug}")->assertJsonPath('data.spin.alreadySpunToday', false);

        $this->as($admin)->patchJson("/api/v1/admin/customers/{$demo->uuid}/demo", ['demo' => false])->assertOk();
        $this->as($demo->fresh())->postJson('/api/v1/spinner/spin', ['businessSlug' => $this->shop->slug])->assertJsonValidationErrors(['spin']);
    }

    public function test_festivals_never_overlap(): void
    {
        $before = '';
        foreach ((array) config('festivals') as $festival) {
            $this->assertTrue($festival['from'] <= $festival['to'] && $festival['from'] > $before, $festival['key']);
            $before = $festival['to'];
        }
    }

    public function test_the_shop_starts_a_game_with_a_dish_and_a_combo(): void
    {
        $res = $this->begin(extra: ['hours' => 48])->assertOk()->assertJsonPath('data.running', true)
            ->assertJsonPath('data.run.prizes.0.name', 'Cold coffee')
            ->assertJsonPath('data.run.prizes.1.name', 'Cold coffee + 2× Veg burger')
            ->assertJsonPath('data.run.prizes.1.items.1.productId', $this->burger->uuid);
        $this->assertEquals(80, $res->json('data.run.prizes.0.normalPrice'));
        $this->assertEquals(260, $res->json('data.run.prizes.1.normalPrice'));
        $this->assertEqualsWithDelta(48 * 3600, now()->diffInSeconds(GameRun::sole()->ends_at), 5);
        $this->begin()->assertJsonValidationErrors(['game']);

        $this->guest()->getJson("/api/v1/businesses/{$this->shop->slug}")->assertOk()
            ->assertJsonPath('data.games.0.game', 'burger')->assertJsonPath('data.games.0.goal', 10)->assertJsonPath('data.games.0.prizes', 2);

        $this->as($this->owner)->postJson('/api/v1/business/games/burger/stop')->assertOk()
            ->assertJsonPath('data.running', false)->assertJsonPath('data.last.prizes.0.name', 'Cold coffee');
        $this->guest()->postJson('/api/v1/games/start', ['businessSlug' => $this->shop->slug, 'game' => 'burger'])->assertJsonValidationErrors(['game']);
    }

    public function test_a_prize_can_only_cost_less_and_comes_from_this_menu(): void
    {
        $one = fn (array $prize, array $more = []) => $this->begin(extra: ['prizes' => [$prize], 'show' => 1] + $more);
        // Below the MRP of 100, but not below the 80 it sells for.
        $one(['kind' => 'product', 'price' => 85, 'items' => [['productId' => $this->coffee->uuid]]])->assertJsonValidationErrors(['prizes.0']);
        $one(['kind' => 'combo', 'price' => 50, 'items' => [['productId' => $this->coffee->uuid]]])->assertJsonValidationErrors(['prizes.0']);
        $one(['kind' => 'combo', 'price' => 50, 'items' => [['productId' => $this->coffee->uuid], ['productId' => $this->coffee->uuid]]])->assertJsonValidationErrors(['prizes.0']);
        $one(['kind' => 'product', 'price' => 5, 'items' => [['productId' => Product::factory()->create()->uuid]]])->assertJsonValidationErrors(['prizes.0']);
        $good = ['kind' => 'product', 'price' => 60, 'items' => [['productId' => $this->coffee->uuid]]];
        $one($good, ['hours' => 73])->assertJsonValidationErrors(['hours']);
        $this->begin(extra: ['prizes' => [$good], 'show' => 2])->assertJsonValidationErrors(['show']);
        $this->begin(extra: ['prizes' => [$good, $good], 'show' => 2])->assertJsonValidationErrors(['prizes']);
        $this->begin('spin')->assertNotFound();
        $this->assertSame(0, GameRun::count());
        $one($good)->assertOk();
    }

    public function test_a_guest_wins_signs_in_and_the_prize_is_in_the_wallet_and_on_the_shops_list(): void
    {
        $this->begin()->assertOk();
        [$token, $won] = $this->play(10);
        $this->assertTrue($won['won'] && $won['locked']);
        $won = $this->unlock($token);
        $this->assertTrue($won['won']);
        $this->assertCount(2, $won['prizes']);
        $coffee = collect($won['prizes'])->firstWhere('name', 'Cold coffee');
        $this->guest()->postJson('/api/v1/games/claim', ['token' => $token, 'prizeId' => $coffee['id']])->assertUnauthorized();

        $customer = User::factory()->create(['name' => 'Priya']);
        $this->claim($customer, $token, (string) Str::uuid())->assertJsonValidationErrors(['prizeId']);
        $this->claim($customer, $token, $coffee['id'])->assertOk()->assertJsonPath('data.reward.title', 'Cold coffee for ₹59')
            ->assertJsonPath('data.whatsapp', false);
        $this->claim($customer, $token, $coffee['id'])->assertJsonValidationErrors(['token']);

        $reward = $this->as($customer)->getJson('/api/v1/wallet/rewards')->assertOk()->json('data.0');
        $this->assertSame('Cold coffee for ₹59', $reward['title']);
        $this->assertSame('burger', $reward['game']);
        $this->guest();
        $this->as($customer)->getJson("/api/v1/businesses/{$this->shop->slug}")->assertJsonPath('data.games.0.won', true);

        $this->as($this->owner)->postJson('/api/v1/business/redeem', ['code' => $reward['code']])->assertOk();
        $this->as($this->owner)->getJson('/api/v1/business/games/burger')->assertOk()
            ->assertJsonPath('data.winners.0.name', 'Priya')->assertJsonPath('data.winners.0.status', 'redeemed')
            ->assertJsonPath('data.players', 1)->assertJsonPath('data.won', 1)->assertJsonPath('data.used', 1)->assertJsonPath('data.people', 1)
            ->assertJsonMissingPath('data.winners.0.phone');
        // The wheel's page counts only the wheel.
        $this->as($this->owner)->getJson('/api/v1/business/games/spin')->assertOk()->assertJsonPath('data.won', 0);
    }

    public function test_one_prize_a_day_and_the_same_one_is_not_held_twice(): void
    {
        $this->begin(extra: ['hours' => 168])->assertOk();
        $customer = User::factory()->create();
        [$first, $won] = $this->play(10, $customer);
        [$a, $b] = array_column($won['prizes'], 'id');
        $this->claim($customer, $first, $a)->assertOk();
        $page = fn () => $this->as($customer)->getJson("/api/v1/businesses/{$this->shop->slug}")->json('data.games.0.doneToday');
        $this->assertTrue($page());
        $this->travel(1)->days();
        $this->assertFalse($page());

        [$second, $again] = $this->play(10, $customer);
        $this->assertSame([true, false], collect([$a, $b])->map(fn ($id) => collect($again['prizes'])->firstWhere('id', $id)['held'])->all());
        $this->claim($customer, $second, $a)->assertJsonValidationErrors(['prizeId']);
        $this->claim($customer, $second, $b)->assertOk();

        // Used, and another day: it can be won again.
        $this->travel(1)->days();
        Reward::query()->where('customer_id', $customer->id)->update(['status' => 'redeemed']);
        [$third] = $this->play(10, $customer);
        $this->claim($customer, $third, $a)->assertOk();
    }

    public function test_a_win_too_quick_to_be_played_does_not_count(): void
    {
        $this->begin()->assertOk();
        [$token, $res] = $this->play(10, seconds: 2);
        $this->assertFalse($res['won']);
        $this->claim(User::factory()->create(), $token)->assertJsonValidationErrors(['token']);
        // Asking again later does not turn it into a win.
        $this->travel(60)->seconds();
        $this->guest()->postJson('/api/v1/games/finish', ['token' => $token, 'layers' => 10])->assertJsonPath('data.won', false);
    }

    public function test_coins_that_stay_after_a_loss_come_once_a_day_per_game(): void
    {
        $this->begin()->assertOk();
        $this->begin('cake')->assertOk();
        $customer = User::factory()->create();
        [, $low] = $this->play(4, $customer);
        $this->assertSame(0, $low['coins']);

        [$a, $res] = $this->play(7);
        [$b] = $this->play(7);
        $this->assertSame(10, $res['coins']);
        $this->claim($customer, $a)->assertOk()->assertJsonPath('data.coinsEarned', 10);
        $this->claim($customer, $b)->assertOk()->assertJsonPath('data.coinsEarned', 0);
        [, $later] = $this->play(7, $customer);
        $this->assertSame(0, $later['coins']);
        $this->as($customer)->getJson("/api/v1/businesses/{$this->shop->slug}")->assertJsonPath('data.games.0.safe.0.coins', 0);

        [$c, $cake] = $this->play(11, $customer, 'cake');
        $this->assertSame(30, $cake['coins']);
        $this->claim($customer, $c)->assertJsonPath('data.coinsEarned', 30);
        $this->assertSame(40, (int) $customer->walletTransactions()->where('source', 'game')->sum('amount'));
    }

    public function test_a_dish_out_of_stock_is_not_given(): void
    {
        $this->begin()->assertOk();
        $this->burger->update(['in_stock' => false]);
        [$token] = $this->play(10);
        $won = $this->unlock($token);
        $this->assertSame(['Cold coffee'], array_column($won['prizes'], 'name'));
        $this->coffee->update(['in_stock' => false]);
        $this->guest()->getJson("/api/v1/businesses/{$this->shop->slug}")->assertJsonPath('data.games', []);
    }

    public function test_the_whatsapp_message_goes_once_per_run_when_switched_on(): void
    {
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.'.Str::random(8)]]])]);
        app(WhatsAppSettings::class)->update(['enabled' => true, 'token' => 't', 'phoneNumberId' => '1', 'wabaId' => '2', 'shopBilling' => true]);
        app(WhatsAppWalletService::class)->add(500, 'topup', null, null);
        $this->shop->forceFill(['whatsapp_balance' => 50])->save();
        $this->as($this->owner)->getJson('/api/v1/business/games/burger')->assertJsonPath('data.message.ready', false);
        $template = WhatsAppTemplate::create([
            'name' => 'listee_game_won', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'APPROVED',
            'body' => 'Hi {{1}}, you won *{{2}}* at {{3}}! Valid till {{4}}. Play again.',
            'variables' => ['header' => null, 'body' => [['source' => 'customer_name'], ['source' => 'game_prize'], ['source' => 'shop_name'], ['source' => 'game_valid_till']],
                'buttons' => [['source' => 'shop_play']]],
        ]);
        app(WhatsAppSettings::class)->update(['events' => ['game_won' => $template->uuid]]);

        $this->begin(extra: ['message' => true, 'hours' => 48])->assertOk()->assertJsonPath('data.message.ready', true);
        $customer = User::factory()->create(['phone' => '9876543210', 'name' => 'Priya']);
        foreach ([0, 1] as $i) {
            [$token, $won] = $this->play(10, $customer);
            $free = collect($won['prizes'])->firstWhere('held', false);
            $this->claim($customer, $token, $free['id'])->assertOk()->assertJsonPath('data.whatsapp', true);
            $this->travel(1 - $i)->days(); // one prize a day
        }
        $sent = WhatsAppMessage::query()->where('purpose', 'game_won')->sole();
        $this->assertSame('sent', $sent->status, (string) $sent->error);
        $this->assertGreaterThan(0, (float) $sent->shop_charge);
        Http::assertSent(fn ($r) => str_contains(json_encode($r->data(), JSON_UNESCAPED_SLASHES), $this->shop->slug.'?play=1'));

        // Someone who told the shop "no WhatsApp" gets none.
        $quiet = User::factory()->create(['phone' => '9876543211']);
        ShopCustomer::factory()->create(['business_id' => $this->shop->id, 'phone' => '9876543211', 'whatsapp_ok' => false]);
        [$token, $won] = $this->play(10, $quiet);
        $this->claim($quiet, $token, $won['prizes'][0]['id'])->assertJsonPath('data.whatsapp', false);
        $this->assertSame(1, WhatsAppMessage::query()->where('purpose', 'game_won')->count());
        $this->assertSame(3, GamePlay::query()->where('won', true)->count());
    }
}
