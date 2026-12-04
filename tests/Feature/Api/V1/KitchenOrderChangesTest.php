<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The kitchen hears when items are added to or taken off an order it already
 * has, and food added to a ready order sends it back to be made.
 */
class KitchenOrderChangesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Business, 2: Product, 3: Product} */
    private function shop(): array
    {
        $owner = User::factory()->businessOwner()->create();
        $category = BusinessCategory::factory()->create(['business_type' => 'food']);
        $business = Business::factory()->create(['owner_id' => $owner->id, 'category_id' => $category->id]);
        $samosa = Product::factory()->create(['business_id' => $business->id, 'name' => 'Samosa', 'selling_price' => 20]);
        $chai = Product::factory()->create(['business_id' => $business->id, 'name' => 'Masala Chai', 'selling_price' => 15]);

        return [$owner, $business, $samosa, $chai];
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    public function test_items_added_to_a_ready_order_send_it_back_to_the_kitchen(): void
    {
        [$owner, , $samosa, $chai] = $this->shop();

        $order = $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $samosa->uuid, 'quantity' => 2]],
        ])->assertCreated()
            ->assertJsonPath('data.kitchenStatus', 'queued')
            ->assertJsonPath('data.kitchenChanges', [])
            ->json('data');

        $this->as($owner)->patchJson("/api/v1/business/orders/{$order['id']}/kitchen", ['status' => 'ready'])->assertOk();

        // Two chai added after the food was ready: back on the kitchen's list.
        $this->as($owner)->patchJson("/api/v1/business/orders/{$order['id']}", [
            'add' => [['type' => 'product', 'id' => $chai->uuid, 'quantity' => 2]],
        ])->assertOk()
            ->assertJsonPath('data.kitchenStatus', 'preparing')
            ->assertJsonPath('data.readyAt', null)
            ->assertJsonPath('data.kitchenChanges.0.name', 'Masala Chai')
            ->assertJsonPath('data.kitchenChanges.0.quantity', 2);

        $kitchen = $this->as($owner)->getJson('/api/v1/business/kitchen')->json('data');
        $this->assertSame($order['id'], $kitchen['orders'][0]['id']);
        $this->assertNotNull($kitchen['orders'][0]['kitchenUpdatedAt']);
        $this->assertCount(0, $kitchen['ready']);

        // One samosa taken off too: the kitchen sees both changes.
        $line = $order['items'][0]['id'];
        $this->as($owner)->patchJson("/api/v1/business/orders/{$order['id']}", ['quantities' => [$line => 1]])
            ->assertOk()
            ->assertJsonCount(2, 'data.kitchenChanges');
        $changes = collect(Order::where('uuid', $order['id'])->value('kitchen_changes'))->keyBy('name');
        $this->assertSame(-1, $changes['Samosa']['quantity']);
        $this->assertSame(2, $changes['Masala Chai']['quantity']);

        // Marked ready again: the changes are done.
        $this->as($owner)->patchJson("/api/v1/business/orders/{$order['id']}/kitchen", ['status' => 'ready'])
            ->assertOk()
            ->assertJsonPath('data.kitchenChanges', [])
            ->assertJsonPath('data.kitchenUpdatedAt', null);
    }

    public function test_adding_then_removing_the_same_dish_cancels_out(): void
    {
        [$owner, , $samosa, $chai] = $this->shop();
        $order = $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $samosa->uuid]],
        ])->assertCreated()->json('data');

        $this->as($owner)->patchJson("/api/v1/business/orders/{$order['id']}", [
            'add' => [['type' => 'product', 'id' => $chai->uuid]],
        ])->assertOk()->assertJsonCount(1, 'data.kitchenChanges');

        $chaiLine = Order::where('uuid', $order['id'])->first()->items()->where('product_id', $chai->id)->value('id');
        $this->as($owner)->patchJson("/api/v1/business/orders/{$order['id']}", ['quantities' => [$chaiLine => 0]])
            ->assertOk()
            ->assertJsonPath('data.kitchenChanges', [])
            ->assertJsonPath('data.kitchenStatus', 'queued');
    }

    public function test_changes_before_the_shop_accepts_are_not_kitchen_news(): void
    {
        [$owner, $business, $samosa, $chai] = $this->shop();
        $customer = User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active]);

        $id = $this->as($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $samosa->uuid]],
        ])->assertCreated()->assertJsonPath('data.status', 'placed')->json('data.id');

        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}", [
            'add' => [['type' => 'product', 'id' => $chai->uuid]],
        ])->assertOk()
            ->assertJsonPath('data.kitchenChanges', [])
            ->assertJsonPath('data.kitchenUpdatedAt', null);
    }
}
