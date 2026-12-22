<?php

namespace Tests\Feature\Api\V1;

use App\Enums\OrderStatus;
use App\Models\Business;
use App\Models\Combo;
use App\Models\Coupon;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Grow page: what is running, how many used it, one-tap stop, spin needs 3 prizes. */
class GrowTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Business $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->businessOwner()->create();
        $this->shop = Business::factory()->create(['owner_id' => $this->owner->id]);
    }

    private function line(array $data, string $status = 'paid'): void
    {
        $order = Order::factory()->create(['business_id' => $this->shop->id, 'status' => OrderStatus::from($status), 'subtotal' => 100, 'total' => 100]);
        DB::table('order_items')->insert($data + [
            'order_id' => $order->id, 'name' => 'Line', 'unit_price' => 50, 'quantity' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_it_lists_running_items_with_use_counts_and_stops_them(): void
    {
        $product = Product::factory()->create(['business_id' => $this->shop->id, 'selling_price' => 100]);
        $combo = Combo::factory()->create(['business_id' => $this->shop->id, 'is_visible' => true, 'combo_price' => 99]);
        $promo = Promotion::factory()->create([
            'business_id' => $this->shop->id, 'product_id' => $product->id, 'status' => 'running',
            'config' => ['discount_type' => 'percentage', 'value' => 10], 'starts_at' => null, 'ends_at' => now()->addDay(),
        ]);
        Coupon::create(['business_id' => $this->shop->id, 'kind' => Coupon::KIND_CODE, 'code' => 'HELLO10', 'title' => 'Hello', 'discount_type' => 'percent', 'value' => 10, 'active' => true, 'used_count' => 4]);

        $this->line(['combo_id' => $combo->id, 'item_type' => 'combo']);
        $this->line(['combo_id' => $combo->id, 'item_type' => 'combo']);
        $this->line(['combo_id' => $combo->id, 'item_type' => 'combo'], 'cancelled'); // not counted
        $this->line(['product_id' => $product->id, 'promotion_id' => $promo->id, 'item_type' => 'product']);

        $res = $this->actingAs($this->owner)->getJson('/api/v1/business/grow')->assertOk()
            ->assertJsonPath('data.combos.0.id', $combo->uuid)
            ->assertJsonPath('data.combos.0.orders', 2)
            ->assertJsonPath('data.combos.0.sold', 4)
            ->assertJsonPath('data.offers.0.kind', 'promotion')
            ->assertJsonPath('data.offers.0.orders', 1)
            ->assertJsonPath('data.offers.1.kind', 'coupon')
            ->assertJsonPath('data.offers.1.orders', 4);
        $this->assertSame(200.0, (float) $res->json('data.combos.0.revenue'));

        $this->actingAs($this->owner)->postJson('/api/v1/business/grow/stop', ['type' => 'combo', 'id' => $combo->uuid])
            ->assertOk()->assertJsonCount(0, 'data.combos');
        $this->actingAs($this->owner)->postJson('/api/v1/business/grow/stop', ['type' => 'promotion', 'id' => $promo->uuid])->assertOk();
        $this->assertSame('paused', $promo->fresh()->status->value);

        // Another shop's combo cannot be stopped from here.
        $other = Combo::factory()->create(['is_visible' => true]);
        $this->actingAs($this->owner)->postJson('/api/v1/business/grow/stop', ['type' => 'combo', 'id' => $other->uuid])->assertNotFound();
        $this->assertTrue((bool) $other->fresh()->is_visible);
    }

    public function test_the_wheel_runs_only_with_three_prizes(): void
    {
        Offer::factory()->count(2)->create(['business_id' => $this->shop->id]);
        $this->actingAs($this->owner)->getJson('/api/v1/business/grow')
            ->assertJsonPath('data.spin.running', false)->assertJsonPath('data.spin.minPrizes', 3)->assertJsonCount(2, 'data.spin.prizes');

        Offer::factory()->create(['business_id' => $this->shop->id]);
        $this->actingAs($this->owner)->getJson('/api/v1/business/grow')->assertJsonPath('data.spin.running', true);
    }
}
