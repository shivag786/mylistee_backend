<?php

namespace Tests\Feature\Api\V1\Admin;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LootTest extends TestCase
{
    use RefreshDatabase;

    private function asAdmin(): static
    {
        Sanctum::actingAs(User::factory()->create(['role' => UserRole::Admin]));

        return $this;
    }

    public function test_it_is_off_in_every_shop_and_hindi_at_first(): void
    {
        $shop = Business::factory()->create();

        $this->asAdmin()->getJson('/api/v1/admin/loot')->assertOk()
            ->assertJsonPath('data.language', 'hi')
            ->assertJsonPath('data.shops.0', ['id' => $shop->uuid, 'name' => $shop->name, 'city' => $shop->city, 'active' => true, 'on' => false, 'plays' => 0]);
        $this->getJson("/api/v1/businesses/{$shop->slug}")->assertOk()->assertJsonPath('data.loot', null);
    }

    public function test_one_shop_then_all_then_none(): void
    {
        $a = Business::factory()->create(['name' => 'A']);
        $b = Business::factory()->create(['name' => 'B']);
        $was = $a->fresh()->updated_at;
        $this->travel(5)->minutes();

        $this->asAdmin()->putJson('/api/v1/admin/loot/shops', ['on' => true, 'shops' => [$a->uuid]])->assertOk()
            ->assertJsonPath('data.shops.0.on', true)->assertJsonPath('data.shops.1.on', false);
        // Not an edit of the shop.
        $this->assertEquals($was, $a->fresh()->updated_at);
        $this->getJson("/api/v1/businesses/{$a->slug}")->assertJsonPath('data.loot', ['language' => 'hi']);
        $this->getJson("/api/v1/businesses/{$b->slug}")->assertJsonPath('data.loot', null);
        $this->putJson('/api/v1/admin/loot/shops', ['on' => true, 'all' => true])->assertOk()->assertJsonPath('data.shops.1.on', true);
        $this->putJson('/api/v1/admin/loot/shops', ['on' => false, 'all' => true])->assertOk()
            ->assertJsonPath('data.shops.0.on', false)->assertJsonPath('data.shops.1.on', false);
        $this->assertSame(3, AuditLog::where('action', 'like', 'loot.%')->count());
    }

    public function test_a_switch_must_say_which_shops(): void
    {
        $shop = Business::factory()->create();
        $this->asAdmin()->putJson('/api/v1/admin/loot/shops', ['on' => true])->assertStatus(422);
        $this->putJson('/api/v1/admin/loot/shops', ['on' => true, 'all' => false])->assertStatus(422);
        $this->putJson('/api/v1/admin/loot/shops', ['on' => true, 'shops' => ['11111111-1111-4111-8111-111111111111']])->assertStatus(422);
        $this->assertFalse($shop->fresh()->loot_enabled);
    }

    public function test_the_language_is_the_admins_choice(): void
    {
        $shop = Business::factory()->create();
        $shop->forceFill(['loot_enabled' => true])->save();
        $this->asAdmin()->putJson('/api/v1/admin/loot/language', ['language' => 'en'])->assertOk()->assertJsonPath('data.language', 'en');
        $this->getJson("/api/v1/businesses/{$shop->slug}")->assertJsonPath('data.loot.language', 'en');
        $this->putJson('/api/v1/admin/loot/language', ['language' => 'fr'])->assertStatus(422);
    }

    public function test_plays_count_only_where_it_is_on(): void
    {
        $shop = Business::factory()->create();
        $play = ['businessSlug' => $shop->slug, 'source' => 'web', 'caught' => 4, 'won' => true];
        $this->postJson('/api/v1/loot/plays', $play)->assertStatus(422);

        $shop->forceFill(['loot_enabled' => true])->save();
        $this->postJson('/api/v1/loot/plays', $play)->assertOk();
        $this->postJson('/api/v1/loot/plays', [...$play, 'caught' => 5000])->assertStatus(422);
        $this->asAdmin()->getJson('/api/v1/admin/loot')->assertJsonPath('data.shops.0.plays', 1);
    }

    public function test_only_the_admin_gets_in(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => UserRole::BusinessOwner]));
        $this->getJson('/api/v1/admin/loot')->assertForbidden();
        $this->putJson('/api/v1/admin/loot/shops', ['on' => true, 'all' => true])->assertForbidden();
        $this->assertDatabaseCount('loot_plays', 0);
    }
}
