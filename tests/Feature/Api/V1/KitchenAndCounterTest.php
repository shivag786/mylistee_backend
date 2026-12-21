<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Vendor app kitchen flow: walk-in orders at the counter, accepted orders on
 * the kitchen screen with a running "to make" total, ready → customer told,
 * and the shop type deciding whether there is a kitchen at all.
 */
class KitchenAndCounterTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Business} */
    private function shop(string $type = 'food'): array
    {
        $owner = User::factory()->businessOwner()->create();
        $category = BusinessCategory::factory()->create(['business_type' => $type]);
        $business = Business::factory()->create(['owner_id' => $owner->id, 'category_id' => $category->id]);

        return [$owner, $business];
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    /** A product sold in Half / Full. */
    private function momos(Business $business, string $name): Product
    {
        return Product::factory()->create([
            'business_id' => $business->id,
            'name' => $name,
            'selling_price' => 100,
            'options' => ['variants' => [
                ['id' => 'h', 'name' => 'Half', 'price' => 60],
                ['id' => 'f', 'name' => 'Full', 'price' => 100],
            ]],
        ]);
    }

    public function test_a_walk_in_order_starts_accepted_in_the_kitchen(): void
    {
        [$owner, $business] = $this->shop();
        $momos = $this->momos($business, 'Veg Steam Momos');

        $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $momos->uuid, 'variant' => 'f', 'quantity' => 1]],
            'customerName' => 'Rahul',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.source', 'counter')
            ->assertJsonPath('data.kitchenStatus', 'queued')
            ->assertJsonPath('data.customerName', 'Rahul')
            ->assertJsonPath('data.total', 100)
            ->assertJsonPath('data.items.0.name', 'Veg Steam Momos (Full)');

        $this->assertDatabaseHas('orders', ['business_id' => $business->id, 'customer_id' => null, 'source' => 'counter']);
    }

    public function test_a_walk_in_order_can_be_paid_at_once(): void
    {
        [$owner, $business] = $this->shop();
        $momos = $this->momos($business, 'Veg Momos');

        $id = $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $momos->uuid, 'variant' => 'h']],
            'paid' => 'online',
        ])->assertCreated()
            // Paying completes the bill: no Complete step left for the shop.
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.paymentMethod', 'online')
            // Paid at the counter, but still to be made.
            ->assertJsonPath('data.kitchenStatus', 'queued')
            ->json('data.id');

        // So it stays on the kitchen screen until it is ready…
        $this->as($owner)->getJson('/api/v1/business/kitchen')->assertJsonPath('data.orders.0.id', $id);
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/kitchen", ['status' => 'ready'])->assertOk();

        // …and then waits under "ready" for pickup.
        $kitchen = $this->as($owner)->getJson('/api/v1/business/kitchen')->json('data');
        $this->assertCount(0, $kitchen['orders']);
        $this->assertSame($id, $kitchen['ready'][0]['id']);
    }

    public function test_a_table_bill_paid_at_the_end_closes_its_kitchen_ticket(): void
    {
        [$owner, $business] = $this->shop();
        $momos = $this->momos($business, 'Veg Momos');
        $this->as($owner)->putJson('/api/v1/business/service-settings', ['modes' => ['pickup', 'dine_in'], 'defaultMode' => 'pickup'])->assertOk();
        $table = $this->as($owner)->postJson('/api/v1/business/tables', ['label' => 'T1', 'capacity' => 4])->json('data.id');

        $id = $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $momos->uuid, 'variant' => 'h']],
            'serviceType' => 'dine_in', 'table' => $table,
        ])->assertCreated()->assertJsonPath('data.kitchenStatus', 'queued')->json('data.id');

        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/status", ['status' => 'paid', 'paymentMethod' => 'cod'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.kitchenStatus', 'ready');

        // Eaten and paid: neither cooking nor waiting for pickup on the kitchen screen.
        $kitchen = $this->as($owner)->getJson('/api/v1/business/kitchen')->json('data');
        $this->assertCount(0, $kitchen['orders']);
        $this->assertCount(0, $kitchen['ready']);
    }

    public function test_the_kitchen_adds_up_what_to_make_across_orders(): void
    {
        [$owner, $business] = $this->shop();
        $steam = $this->momos($business, 'Veg Steam Momos');
        $paneer = $this->momos($business, 'Paneer Momos');
        $fry = $this->momos($business, 'Veg Fry Momos');
        $kurkure = $this->momos($business, 'Kurkure Veg Momos');
        $noodles = $this->momos($business, 'Noodles');
        $platter = Product::factory()->create(['business_id' => $business->id, 'name' => 'Platter', 'selling_price' => 250]);

        $order = fn (array $items) => $this->as($owner)->postJson('/api/v1/business/orders', ['items' => $items])
            ->assertCreated()->json('data.token');

        $line = fn (Product $p, ?string $size = null) => ['type' => 'product', 'id' => $p->uuid, 'variant' => $size];
        $t1 = $order([$line($steam, 'f')]);
        $t2 = $order([$line($paneer, 'h'), $line($fry, 'h')]);
        $order([$line($kurkure, 'f')]);
        $t4 = $order([$line($noodles, 'h'), $line($steam, 'f'), $line($platter)]);

        $kitchen = $this->as($owner)->getJson('/api/v1/business/kitchen')->assertOk()->json('data');

        $this->assertTrue($kitchen['kitchenEnabled']);
        $this->assertCount(4, $kitchen['orders']);
        $this->assertSame($t1, $kitchen['orders'][0]['token']); // oldest first

        $toMake = collect($kitchen['toMake'])->keyBy('name');
        $this->assertSame(2, $toMake['Veg Steam Momos (Full)']['quantity']);
        $this->assertEqualsCanonicalizing([$t1, $t4], $toMake['Veg Steam Momos (Full)']['tokens']);
        $this->assertSame(1, $toMake['Paneer Momos (Half)']['quantity']);
        $this->assertSame([$t2], $toMake['Veg Fry Momos (Half)']['tokens']);
        $this->assertSame(1, $toMake['Platter']['quantity']);
        $this->assertCount(6, $kitchen['toMake']);
    }

    public function test_ready_tells_the_customer_and_leaves_the_queue(): void
    {
        [$owner, $business] = $this->shop();
        $customer = User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active]);
        $momos = $this->momos($business, 'Veg Momos');

        $id = $this->as($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $momos->uuid, 'variant' => 'f']],
        ])->assertCreated()->json('data.id');

        // Placed orders wait for the shop; accepting sends them to the kitchen.
        $this->as($owner)->getJson('/api/v1/business/kitchen')->assertJsonCount(0, 'data.orders');
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/status", ['status' => 'confirmed'])
            ->assertJsonPath('data.kitchenStatus', 'queued');

        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/kitchen", ['status' => 'preparing'])
            ->assertOk()->assertJsonPath('data.kitchenStatus', 'preparing');
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/kitchen", ['status' => 'ready'])
            ->assertOk()->assertJsonPath('data.kitchenStatus', 'ready');

        $kitchen = $this->as($owner)->getJson('/api/v1/business/kitchen')->json('data');
        $this->assertCount(0, $kitchen['orders']);
        $this->assertSame($id, $kitchen['ready'][0]['id']);
        $this->assertContains('Your order is ready 🍽️', $customer->appNotifications()->pluck('title')->all());

        // Handed over: gone from the kitchen entirely.
        $this->travel(2)->minutes();
        $this->as($owner)->patchJson("/api/v1/business/orders/{$id}/status", ['status' => 'paid'])
            ->assertOk()->assertJsonPath('data.status', 'completed');
        $this->as($owner)->getJson('/api/v1/business/kitchen')->assertJsonCount(0, 'data.ready');
    }

    public function test_only_accepted_orders_can_move_in_the_kitchen(): void
    {
        [$owner, $business] = $this->shop();
        $order = Order::factory()->create(['business_id' => $business->id, 'status' => 'placed']);

        $this->as($owner)->patchJson("/api/v1/business/orders/{$order->uuid}/kitchen", ['status' => 'ready'])
            ->assertStatus(422);
    }

    public function test_a_retail_shop_has_no_kitchen_until_the_owner_turns_it_on(): void
    {
        [$owner, $business] = $this->shop('retail');
        $soap = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 40]);

        $this->as($owner)->getJson('/api/v1/business/profile')
            ->assertJsonPath('data.businessType', 'retail')
            ->assertJsonPath('data.kitchenEnabled', false);
        $this->as($owner)->postJson('/api/v1/business/orders', ['items' => [['type' => 'product', 'id' => $soap->uuid]]])
            ->assertCreated()->assertJsonPath('data.kitchenStatus', null);

        $this->as($owner)->putJson('/api/v1/business/kitchen', ['enabled' => true])
            ->assertOk()->assertJsonPath('data.kitchenEnabled', true);
        $this->as($owner)->postJson('/api/v1/business/orders', ['items' => [['type' => 'product', 'id' => $soap->uuid]]])
            ->assertCreated()->assertJsonPath('data.kitchenStatus', 'queued');

        // Back to what the shop type suggests.
        $this->as($owner)->putJson('/api/v1/business/kitchen', ['enabled' => null])
            ->assertOk()->assertJsonPath('data.kitchenEnabled', false);
    }

    public function test_the_admin_sets_a_categorys_shop_type(): void
    {
        $admin = User::factory()->admin()->create();
        $category = BusinessCategory::factory()->create(['business_type' => 'food']);

        $this->as($admin)->postJson("/api/v1/admin/categories/{$category->uuid}", [
            '_method' => 'PUT',
            'name' => $category->name,
            'business_type' => 'service',
        ])->assertOk()->assertJsonPath('data.businessType', 'service');

        $this->as($admin)->postJson("/api/v1/admin/categories/{$category->uuid}", [
            '_method' => 'PUT',
            'name' => $category->name,
            'business_type' => 'spaceship',
        ])->assertStatus(422);
    }

    public function test_a_counter_order_finds_the_customers_coupons_by_mobile(): void
    {
        [$owner, $business] = $this->shop();
        $momos = $this->momos($business, 'Paneer Momos');
        $customer = User::factory()->create(['phone' => '9876543210']);
        Coupon::create(['business_id' => $business->id, 'kind' => 'code', 'code' => 'FLAT20', 'title' => '₹20 off', 'discount_type' => 'flat', 'value' => 20, 'active' => true]);
        Coupon::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'kind' => 'comeback', 'code' => 'BACK30', 'title' => '₹30 off', 'discount_type' => 'flat', 'value' => 30, 'per_customer_limit' => 1, 'active' => true]);
        $items = [['type' => 'product', 'id' => $momos->uuid, 'variant' => 'f']];

        $this->as($owner)->postJson('/api/v1/business/orders/quote', ['items' => $items, 'customerPhone' => '98765 43210'])
            ->assertOk()
            ->assertJsonPath('data.customer.name', $customer->name)
            ->assertJsonCount(2, 'data.coupons');

        // Someone without an account only sees the shop's open codes.
        $this->as($owner)->postJson('/api/v1/business/orders/quote', ['items' => $items, 'customerPhone' => '9000000000'])
            ->assertOk()
            ->assertJsonPath('data.customer', null)
            ->assertJsonCount(1, 'data.coupons');

        $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => $items,
            'customerPhone' => '9876543210',
            'couponCode' => 'BACK30',
        ])->assertCreated()
            ->assertJsonPath('data.total', 70)
            ->assertJsonPath('data.couponDiscount', 30)
            ->assertJsonPath('data.deliveryPhone', '9876543210');

        $this->assertDatabaseHas('orders', ['business_id' => $business->id, 'customer_id' => $customer->id, 'source' => 'counter']);
        $this->assertDatabaseHas('coupon_redemptions', ['customer_id' => $customer->id, 'amount' => 30]);
    }

    public function test_a_counter_order_rejects_a_bad_mobile(): void
    {
        [$owner, $business] = $this->shop();
        $momos = $this->momos($business, 'Fried Momos');

        $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $momos->uuid, 'variant' => 'h']],
            'customerPhone' => '12345',
        ])->assertUnprocessable()->assertJsonValidationErrors('customerPhone');
    }

    public function test_past_orders_filter_by_day_range(): void
    {
        [$owner, $business] = $this->shop();
        $momos = $this->momos($business, 'Tandoori Momos');
        $items = [['type' => 'product', 'id' => $momos->uuid, 'variant' => 'h']];

        $this->travelTo(now()->subDays(10));
        $old = $this->as($owner)->postJson('/api/v1/business/orders', ['items' => $items, 'paid' => 'cod'])->json('data.id');
        $this->travelBack();
        $new = $this->as($owner)->postJson('/api/v1/business/orders', ['items' => $items, 'paid' => 'cod'])->json('data.id');
        Order::query()->update(['status' => 'completed']);

        $zone = config('app.business_timezone');
        $today = now($zone)->toDateString();
        $this->as($owner)->getJson('/api/v1/business/orders?status=completed&from='.now($zone)->subDays(2)->toDateString().'&to='.$today)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $new);

        $this->as($owner)->getJson('/api/v1/business/orders?status=completed&from='.now($zone)->subDays(11)->toDateString().'&to='.now($zone)->subDays(9)->toDateString())
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $old);
    }

    public function test_walk_in_customers_are_listed_by_mobile(): void
    {
        [$owner, $business] = $this->shop();
        $momos = $this->momos($business, 'Cheese Momos');
        $items = [['type' => 'product', 'id' => $momos->uuid, 'variant' => 'h']];

        foreach (['9811111111', '9811111111', '9822222222'] as $phone) {
            $this->as($owner)->postJson('/api/v1/business/orders', ['items' => $items, 'customerPhone' => $phone, 'customerName' => 'Ravi'])
                ->assertCreated();
        }

        $this->as($owner)->getJson('/api/v1/business/walk-ins')
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.customers.0.orders', 2)
            ->assertJsonPath('data.customers.0.spent', 120)
            ->assertJsonPath('data.customers.0.name', 'Ravi');
    }

    public function test_the_dashboard_counts_followers_and_orders(): void
    {
        [$owner, $business] = $this->shop();
        $momos = $this->momos($business, 'Kurkure Momos');
        $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $momos->uuid, 'variant' => 'h']],
        ])->assertCreated();
        \App\Models\Favorite::create(['customer_id' => User::factory()->create()->id, 'business_id' => $business->id]);

        $this->as($owner)->getJson('/api/v1/business/dashboard')
            ->assertOk()
            ->assertJsonPath('data.metrics.totalOrders', 1)
            ->assertJsonPath('data.metrics.totalFollowers', 1);
    }
}
