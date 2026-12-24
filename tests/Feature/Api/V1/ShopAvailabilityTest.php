<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Business;
use App\Models\BusinessTable;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Owner Settings: close the shop for a while, reopen, pause orders. */
class ShopAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private function token(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    private function order(User $customer, Business $business, Product $product)
    {
        return $this->token($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 1]],
        ]);
    }

    public function test_a_closed_shop_shows_until_when_takes_no_orders_and_reopens_by_itself(): void
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id]);
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 100]);
        $customer = User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active]);

        $this->token($owner)->postJson('/api/v1/business/close', ['hours' => 24, 'note' => 'Family function'])
            ->assertOk()
            ->assertJsonPath('data.isOpen', false)
            ->assertJsonPath('data.closedNote', 'Family function');

        $this->getJson("/api/v1/businesses/{$business->slug}")
            ->assertJsonPath('data.business.isOpen', false)
            ->assertJsonPath('data.business.closedNote', 'Family function');
        $this->assertNotNull($this->getJson("/api/v1/businesses/{$business->slug}")->json('data.business.closedUntil'));

        $this->order($customer, $business, $product)->assertStatus(422)->assertJsonValidationErrors('business');

        // Reopens on its own once the time passes.
        $this->travel(25)->hours();
        $this->getJson("/api/v1/businesses/{$business->slug}")->assertJsonPath('data.business.closedUntil', null);
        $this->order($customer, $business, $product)->assertCreated();
    }

    public function test_table_qr_and_online_orders_have_their_own_switches(): void
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id]);
        $business->serviceSetting()->create(['modes' => ['pickup', 'dine_in'], 'default_mode' => 'pickup']);
        $table = BusinessTable::create(['business_id' => $business->id, 'label' => 'T1', 'status' => 'active']);
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 100]);
        $customer = User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active]);
        $cart = ['business' => $business->slug, 'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 1]]];
        $scan = $cart + ['serviceType' => 'dine_in', 'table' => $table->uuid, 'tableScanned' => true];
        $switch = fn (array $v) => $this->token($owner)->putJson('/api/v1/business/orders-paused', $v)->assertOk();
        $order = fn (array $v) => $this->token($customer)->postJson('/api/v1/orders', $v);
        $accepting = fn (array $v) => $this->token($customer)->postJson('/api/v1/orders/quote', $v)->assertOk()->json('data.acceptingOrders');

        // Online off, table QR on.
        $switch(['online' => false])->assertJsonPath('data.ordersPaused', true)->assertJsonPath('data.tableOrdersPaused', false);
        $this->getJson("/api/v1/businesses/{$business->slug}")
            ->assertJsonPath('data.business.ordersPaused', true)->assertJsonPath('data.business.tableOrdersPaused', false);
        $order($cart)->assertStatus(422);
        $order(['serviceType' => 'dine_in'] + $cart)->assertStatus(422);
        $this->assertFalse($accepting($cart));
        $this->assertTrue($accepting($scan));
        $order($scan)->assertCreated();

        // Table QR off, online on.
        $switch(['online' => true, 'table' => false])->assertJsonPath('data.ordersPaused', false)->assertJsonPath('data.tableOrdersPaused', true);
        $order($scan)->assertStatus(422);
        $this->assertFalse($accepting($scan));
        $order($cart)->assertCreated();

        // "Show menu only" still stops and starts both; a closed shop takes neither.
        $switch(['paused' => true])->assertJsonPath('data.ordersPaused', true)->assertJsonPath('data.tableOrdersPaused', true);
        $order(array_diff_key($scan, ['tableScanned' => 1]))->assertStatus(422);
        $switch(['paused' => false])->assertJsonPath('data.ordersPaused', false)->assertJsonPath('data.tableOrdersPaused', false);
        $this->token($owner)->postJson('/api/v1/business/close', ['hours' => 2])->assertOk();
        $order($scan)->assertStatus(422);
        $this->token($owner)->putJson('/api/v1/business/orders-paused', [])->assertStatus(422);
    }

    /** No one at Listee has to allow it: the owner's switch is all there is. */
    public function test_a_new_shop_is_a_menu_until_its_owner_turns_each_switch_on(): void
    {
        $owner = User::factory()->businessOwner()->create();
        // A real new shop (not the factory's ready-made one).
        $business = Business::create(['owner_id' => $owner->id, 'name' => 'New Momos', 'slug' => 'new-momos', 'status' => 'active'])->fresh();
        $this->assertTrue($business->orders_paused);
        $this->assertTrue($business->table_orders_paused);
        $this->assertTrue($business->online_pay_hidden);
        $table = BusinessTable::create(['business_id' => $business->id, 'label' => 'T1', 'status' => 'active']);
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 100]);
        $customer = User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active]);
        $cart = ['business' => $business->slug, 'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 1]]];

        $this->getJson('/api/v1/businesses/new-momos')->assertOk()
            ->assertJsonPath('data.business.menuOnly', true)->assertJsonPath('data.business.ordersPaused', true);
        $this->token($customer)->postJson('/api/v1/orders', $cart)->assertStatus(422);

        // Table QR on: Dine-in, which it needs, comes on with it.
        $this->token($owner)->putJson('/api/v1/business/orders-paused', ['table' => true])->assertOk()
            ->assertJsonPath('data.tableOrdersPaused', false)
            ->assertJsonPath('data.ordersPaused', true)
            ->assertJsonPath('data.orderingInPlan', true);
        $this->assertContains('dine_in', $business->serviceSetting()->first()->modes);
        $this->token($customer)->postJson('/api/v1/orders', $cart + ['serviceType' => 'dine_in', 'table' => $table->uuid, 'tableScanned' => true])->assertCreated();
        $this->token($customer)->postJson('/api/v1/orders', $cart)->assertStatus(422);

        // Online on: that works at once too.
        $this->token($owner)->putJson('/api/v1/business/orders-paused', ['online' => true])->assertOk();
        $this->getJson('/api/v1/businesses/new-momos')
            ->assertJsonPath('data.business.menuOnly', false)->assertJsonPath('data.business.ordersPaused', false);
        $this->token($customer)->postJson('/api/v1/orders', $cart)->assertCreated();
    }

    public function test_reopen_early_and_pause_orders(): void
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id]);
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 100]);
        $customer = User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active]);

        $this->token($owner)->postJson('/api/v1/business/close', ['hours' => 720])->assertOk();
        $this->token($owner)->postJson('/api/v1/business/reopen')->assertOk()->assertJsonPath('data.closedUntil', null);

        $this->token($owner)->putJson('/api/v1/business/orders-paused', ['paused' => true])->assertJsonPath('data.ordersPaused', true);
        $this->order($customer, $business, $product)->assertStatus(422);

        $this->token($owner)->putJson('/api/v1/business/orders-paused', ['paused' => false]);
        $this->order($customer, $business, $product)->assertCreated();
        $this->assertDatabaseHas('notifications', ['user_id' => $owner->id, 'type' => 'order_placed']);
    }
}
