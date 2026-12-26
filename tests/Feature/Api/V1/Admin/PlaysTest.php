<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\UserRole;
use App\Models\Business;
use App\Models\GameRun;
use App\Models\Offer;
use App\Models\Reward;
use App\Models\Spin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlaysTest extends TestCase
{
    use RefreshDatabase;

    private Business $on;

    private Business $stopped;

    protected function setUp(): void
    {
        parent::setUp();
        $this->on = Business::factory()->create(['name' => 'Chai Point']);
        $offers = Offer::factory()->count(2)->create(['business_id' => $this->on->id]);
        $asha = User::factory()->create(['name' => 'Asha', 'phone' => '+919876543210']);
        $won = Reward::factory()->create(['business_id' => $this->on->id, 'customer_id' => $asha->id, 'offer_id' => $offers[0]->id, 'title' => 'Free tea', 'won_at' => now()->subHour()]);
        Spin::create(['uuid' => (string) Str::uuid(), 'business_id' => $this->on->id, 'customer_id' => $asha->id, 'offer_id' => $offers[0]->id, 'reward_id' => $won->id]);
        // Bought with coins: not won.
        Reward::factory()->create(['business_id' => $this->on->id, 'offer_id' => null]);

        $this->stopped = Business::factory()->create(['name' => 'Momo Hut']);
        $run = GameRun::create(['business_id' => $this->stopped->id, 'game' => 'burger', 'hours' => 24, 'show_prizes' => 1, 'starts_at' => now()->subDays(3), 'ends_at' => now()->subDay()]);
        $prize = $run->prizes()->create(['kind' => 'product', 'items' => [], 'name' => 'Burger', 'normal_price' => 100, 'price' => 60]);
        $demo = User::factory()->create();
        $demo->forceFill(['is_demo' => true])->save();
        Reward::factory()->create(['business_id' => $this->stopped->id, 'customer_id' => $demo->id, 'offer_id' => null, 'game_prize_id' => $prize->id, 'status' => 'redeemed', 'won_at' => now()->subDays(2), 'redeemed_at' => now()->subDays(2)]);

        Business::factory()->create(['name' => 'Never played']);
    }

    private function asAdmin(): static
    {
        Sanctum::actingAs(User::factory()->create(['role' => UserRole::Admin]));

        return $this;
    }

    public function test_it_lists_shops_with_plays_those_running_first(): void
    {
        $this->asAdmin()->getJson('/api/v1/admin/plays')->assertOk()
            ->assertJsonCount(2, 'data.shops')
            ->assertJsonPath('data.shops.0', ['id' => $this->on->uuid, 'name' => 'Chai Point', 'city' => $this->on->city, 'on' => true, 'plays' => 1, 'won' => 1])
            ->assertJsonPath('data.shops.1.on', false)
            ->assertJsonPath('data.totals', ['shops' => 2, 'shopsOn' => 1, 'plays' => 1, 'playsToday' => 1, 'won' => 2, 'taken' => 1]);
    }

    public function test_one_shop_shows_each_games_state_and_who_won_what(): void
    {
        $this->asAdmin()->getJson("/api/v1/admin/plays/{$this->on->uuid}")->assertOk()
            ->assertJsonPath('data.games.0.game', 'spin')->assertJsonPath('data.games.0.state', 'on')
            ->assertJsonPath('data.games.0.plays', 1)->assertJsonPath('data.games.0.won', 1)
            ->assertJsonPath('data.games.1.state', 'never')
            ->assertJsonPath('data.counts', ['all' => 1, 'waiting' => 1, 'taken' => 0])
            ->assertJsonPath('data.winners.0.customerName', 'Asha')
            ->assertJsonPath('data.winners.0.title', 'Free tea')
            ->assertJsonPath('data.winners.0.customerPhoneFull', '9876543210')
            ->assertJsonMissingPath('data.winners.0.code');

        $this->on->offers()->update(['ends_at' => now()->subDays(2)]);
        $this->getJson("/api/v1/admin/plays/{$this->on->uuid}")->assertJsonPath('data.games.0.state', 'stopped');
    }

    public function test_winners_by_game_and_by_result(): void
    {
        $url = "/api/v1/admin/plays/{$this->stopped->uuid}";
        $this->asAdmin()->getJson("{$url}?game=burger&result=taken")->assertOk()
            ->assertJsonPath('data.games.1.state', 'stopped')
            ->assertJsonCount(1, 'data.winners')->assertJsonPath('data.winners.0.from', 'Burger Tower')->assertJsonPath('data.winners.0.demo', true);
        $this->getJson("{$url}?game=spin")->assertJsonCount(0, 'data.winners');
        $this->getJson("{$url}?result=waiting")->assertJsonCount(0, 'data.winners')->assertJsonPath('data.counts.taken', 1);
        $this->getJson("{$url}?game=chess")->assertStatus(422);
    }

    public function test_only_an_admin_sees_it(): void
    {
        $this->getJson('/api/v1/admin/plays')->assertStatus(401);
        Sanctum::actingAs($this->on->owner);
        $this->getJson('/api/v1/admin/plays')->assertStatus(403);
        $this->getJson("/api/v1/admin/plays/{$this->on->uuid}")->assertStatus(403);
    }
}
