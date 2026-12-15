<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Business;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Suggestions the shop sets up once and every customer then sees: add-ons,
 * the next size up, goes-well-with, the bill target, bought together, and
 * what to add while the food is made.
 */
class UpsellTest extends TestCase
{
    use RefreshDatabase;

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    /** @return array{0: User, 1: Business, 2: Product, 3: Product, 4: Product} */
    private function shop(): array
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id, 'status' => 'active']);
        $momos = Product::factory()->create([
            'business_id' => $business->id, 'name' => 'Steam momos', 'selling_price' => 60,
            'options' => [
                'variants' => [
                    ['id' => 'half', 'name' => 'Half', 'price' => 60],
                    ['id' => 'full', 'name' => 'Full', 'price' => 100],
                ],
                'addons' => [
                    ['id' => 'mayo', 'name' => 'Mayo', 'price' => 10],
                    ['id' => 'cheese', 'name' => 'Cheese', 'price' => 25],
                ],
            ],
        ]);
        $coke = Product::factory()->create(['business_id' => $business->id, 'name' => 'Cold drink', 'selling_price' => 40]);
        $brownie = Product::factory()->create(['business_id' => $business->id, 'name' => 'Brownie', 'selling_price' => 90]);

        return [$owner, $business, $momos, $coke, $brownie];
    }

    private function suggest(Business $business, array $items)
    {
        return $this->postJson('/api/v1/orders/suggest', ['business' => $business->slug, 'items' => $items])->assertOk()->json('data.suggestions');
    }

    public function test_the_cart_gets_an_add_on_a_bigger_size_and_what_goes_well(): void
    {
        [$owner, $business, $momos, $coke] = $this->shop();

        // Set up once: cold drink goes with momos.
        $this->as($owner)->putJson('/api/v1/business/upsell', [
            'pairs' => [['productId' => $momos->uuid, 'pairsWith' => [$coke->uuid, $momos->uuid]]],
        ])->assertOk()->assertJsonPath('data.pairs.0.pairsWith', [$coke->uuid]);

        $out = $this->suggest($business, [['type' => 'product', 'id' => $momos->uuid, 'variant' => 'half', 'addons' => []]]);
        $kinds = array_column($out, 'kind');
        $this->assertSame(['addon', 'upgrade', 'item'], $kinds);
        $this->assertSame('mayo', $out[0]['addon']['id']);
        $this->assertSame('Add Mayo to Steam momos', $out[0]['label']);
        $this->assertSame('full', $out[1]['variant']['id']);
        $this->assertEquals(40, $out[1]['price']);
        $this->assertSame('pairs', $out[2]['reason']);
        $this->assertSame('Cold drink', $out[2]['product']['name']);

        // Already the biggest size, every add-on picked: only the pair is left.
        $out = $this->suggest($business, [['type' => 'product', 'id' => $momos->uuid, 'variant' => 'full', 'addons' => ['mayo', 'cheese']]]);
        $this->assertSame(['item'], array_column($out, 'kind'));

        // The shop turns kinds off.
        $this->as($owner)->putJson('/api/v1/business/upsell', ['switches' => ['addons' => false, 'pairs' => false]])->assertOk()
            ->assertJsonPath('data.switches.addons', false)->assertJsonPath('data.switches.upgrade', true);
        $out = $this->suggest($business, [['type' => 'product', 'id' => $momos->uuid, 'variant' => 'half']]);
        $this->assertSame(['upgrade'], array_column($out, 'kind'));
    }

    public function test_a_dish_that_reaches_the_bill_discount_and_what_people_take_together(): void
    {
        [$owner, $business, $momos, $coke, $brownie] = $this->shop();
        $this->as($owner)->putJson('/api/v1/business/rewards', [
            'bill_discount' => ['type' => 'percent', 'value' => 10, 'min_bill' => 150],
            'comeback' => null,
            'loyalty' => null,
        ])->assertOk();

        // Two paid orders with cold drink + brownie.
        $customer = User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active]);
        foreach ([1, 2] as $_) {
            $id = $this->as($customer)->postJson('/api/v1/orders', [
                'business' => $business->slug,
                'items' => [['type' => 'product', 'id' => $coke->uuid], ['type' => 'product', 'id' => $brownie->uuid]],
            ])->assertCreated()->json('data.id');
            $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/status", ['status' => 'confirmed'])->assertOk();
            $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/status", ['status' => 'paid', 'payment_method' => 'cod'])->assertOk();
        }

        // ₹40 in the cart: ₹110 more reaches the discount; brownie (₹90) doesn't, momos from ₹60 doesn't... none ≥ 110.
        $out = $this->suggest($business, [['type' => 'product', 'id' => $coke->uuid]]);
        $this->assertSame([['together', 'Brownie']], array_map(fn ($s) => [$s['reason'], $s['product']['name']], $out));

        // ₹80 (two drinks): ₹70 more -- the brownie gets there.
        $out = $this->suggest($business, [['type' => 'product', 'id' => $coke->uuid, 'quantity' => 2]]);
        $this->assertSame('target', $out[0]['reason']);
        $this->assertSame('Brownie', $out[0]['product']['name']);
        $this->assertStringContainsString('10% off', $out[0]['label']);
        $this->assertCount(1, $out, 'the same dish is not suggested twice');
    }

    public function test_while_you_wait_picks_show_on_an_open_order(): void
    {
        [$owner, $business, $momos, $coke, $brownie] = $this->shop();
        $this->as($owner)->putJson('/api/v1/business/upsell', ['waitItems' => [$coke->uuid, $brownie->uuid]])->assertOk()
            ->assertJsonPath('data.waitItems', [$coke->uuid, $brownie->uuid]);

        $customer = User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active]);
        $id = $this->as($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $coke->uuid]],
        ])->assertCreated()->json('data.id');

        // The drink is already on the order: only the brownie.
        $this->as($customer)->getJson("/api/v1/orders/{$id}/suggestions")->assertOk()
            ->assertJsonCount(1, 'data.suggestions')
            ->assertJsonPath('data.suggestions.0.reason', 'wait')
            ->assertJsonPath('data.suggestions.0.product.name', 'Brownie')
            ->assertJsonPath('data.suggestions.0.product.hasOptions', false);

        // Done orders get none.
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/status", ['status' => 'confirmed'])->assertOk();
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/status", ['status' => 'paid', 'payment_method' => 'cod'])->assertOk();
        $this->as($customer)->getJson("/api/v1/orders/{$id}/suggestions")->assertOk()->assertJsonCount(0, 'data.suggestions');
    }
}
