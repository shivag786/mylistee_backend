<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Business;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Pre-orders: a shop with tables or a stall/cart without them, the making-time
 * timer the shop promises on accepting, a later pickup time, and the customer
 * adding more to an order the shop already has.
 */
class PreorderTimerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: User, 1: Business, 2: Product} */
    private function shop(): array
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id, 'status' => 'active']);
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 60]);

        return [$owner, $business, $product];
    }

    private function customer(): User
    {
        return User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active]);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    private function settings(User $owner, array $over = []): void
    {
        $this->as($owner)->putJson('/api/v1/business/service-settings', [
            'modes' => ['pickup', 'dine_in'],
            'defaultMode' => 'dine_in',
            'deliveryFee' => 0,
            ...$over,
        ])->assertOk();
    }

    private function order(User $customer, Business $business, Product $product, array $over = []): string
    {
        return $this->as($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => 2]],
            ...$over,
        ])->assertCreated()->json('data.id');
    }

    public function test_the_orders_page_timer_is_off_until_the_shop_turns_it_on(): void
    {
        [$owner] = $this->shop();
        $this->as($owner)->getJson('/api/v1/business/service-settings')->assertOk()->assertJsonPath('data.shopTimer', false);
        $this->settings($owner, ['shopTimer' => true]);
        $this->as($owner)->getJson('/api/v1/business/service-settings')->assertJsonPath('data.shopTimer', true);
        // Saving other things leaves it alone.
        $this->settings($owner, ['prepMinutes' => 20]);
        $this->as($owner)->getJson('/api/v1/business/service-settings')->assertJsonPath('data.shopTimer', true);
        $this->settings($owner, ['shopTimer' => false]);
        $this->as($owner)->getJson('/api/v1/business/service-settings')->assertJsonPath('data.shopTimer', false);
    }

    public function test_a_stall_has_no_tables_dine_in_or_booking(): void
    {
        [$owner, $business, $product] = $this->shop();
        $this->as($owner)->postJson('/api/v1/business/tables', ['label' => 'T1'])->assertCreated();

        $this->as($owner)->putJson('/api/v1/business/service-settings', [
            'modes' => ['pickup', 'dine_in'],
            'defaultMode' => 'dine_in',
            'deliveryFee' => 0,
            'layout' => 'counter',
            'prepMinutes' => 10,
        ])->assertOk()
            ->assertJsonPath('data.layout', 'counter')
            ->assertJsonPath('data.modes', ['pickup'])
            ->assertJsonPath('data.defaultMode', 'pickup')
            ->assertJsonPath('data.prepMinutes', 10);

        $this->getJson("/api/v1/businesses/{$business->slug}")->assertOk()
            ->assertJsonPath('data.business.service.layout', 'counter')
            ->assertJsonPath('data.business.service.modes', ['pickup'])
            ->assertJsonPath('data.business.service.prepMinutes', 10)
            ->assertJsonPath('data.business.tables', [])
            ->assertJsonPath('data.business.tableBooking', false);

        $this->as($this->customer())->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $product->uuid]],
            'serviceType' => 'dine_in',
        ])->assertUnprocessable()->assertJsonValidationErrors('serviceType');

        // Back to a cafe with tables: dine-in can be turned on again.
        $this->settings($owner, ['layout' => 'tables']);
        $this->getJson("/api/v1/businesses/{$business->slug}")
            ->assertJsonPath('data.business.service.modes', ['pickup', 'dine_in'])
            ->assertJsonPath('data.business.tables.0.label', 'T1');
    }

    public function test_accepting_starts_the_timer_and_more_time_tells_the_customer(): void
    {
        [$owner, $business, $product] = $this->shop();
        $this->settings($owner, ['prepMinutes' => 15]);
        $customer = $this->customer();
        $uuid = $this->order($customer, $business, $product, ['serviceType' => 'pickup']);

        // The shop's usual time is used when it doesn't pick one.
        $this->as($owner)->patchJson("/api/v1/business/orders/{$uuid}/status", ['status' => 'confirmed', 'prepMinutes' => 20])->assertOk()
            ->assertJsonPath('data.prepMinutes', 20)
            ->assertJsonPath('data.readyBy', Carbon::now()->addMinutes(20)->toIso8601String());
        $this->assertDatabaseHas('notifications', ['user_id' => $customer->id, 'title' => 'Order accepted 👨‍🍳']);
        $this->assertStringContainsString('ready by 12:20 PM', Notification::where('user_id', $customer->id)->latest('id')->value('body'));

        $this->as($owner)->patchJson("/api/v1/business/orders/{$uuid}/timer", ['addMinutes' => 5])->assertOk()
            ->assertJsonPath('data.readyBy', Carbon::now()->addMinutes(25)->toIso8601String());
        $this->assertDatabaseHas('notifications', ['user_id' => $customer->id, 'title' => 'A few more minutes ⏳']);

        // The customer sees the timer.
        $this->as($customer)->getJson("/api/v1/orders/{$uuid}")->assertOk()
            ->assertJsonPath('data.readyBy', Carbon::now()->addMinutes(25)->toIso8601String())
            ->assertJsonPath('data.showCountdown', true);

        // Default minutes on another order.
        $second = $this->order($customer, $business, $product, ['serviceType' => 'pickup']);
        $this->as($owner)->patchJson("/api/v1/business/orders/{$second}/status", ['status' => 'confirmed'])->assertOk()
            ->assertJsonPath('data.prepMinutes', 15);
    }

    public function test_a_later_pickup_time_is_kept_and_the_timer_runs_to_it(): void
    {
        [$owner, $business, $product] = $this->shop();
        $this->settings($owner);
        $customer = $this->customer();
        $at = Carbon::now()->addHours(2);

        $uuid = $this->order($customer, $business, $product, ['serviceType' => 'pickup', 'pickupAt' => $at->toIso8601String()]);
        $this->assertSame($at->toIso8601String(), Order::where('uuid', $uuid)->first()->pickup_at->toIso8601String());

        $this->as($owner)->patchJson("/api/v1/business/orders/{$uuid}/status", ['status' => 'confirmed', 'prepMinutes' => 10])->assertOk()
            ->assertJsonPath('data.pickupAt', $at->toIso8601String())
            ->assertJsonPath('data.readyBy', $at->toIso8601String());

        // Too soon, or a shop that doesn't allow it.
        $this->as($customer)->postJson('/api/v1/orders', [
            'business' => $business->slug,
            'items' => [['type' => 'product', 'id' => $product->uuid]],
            'serviceType' => 'pickup',
            'pickupAt' => Carbon::now()->addMinute()->toIso8601String(),
        ])->assertUnprocessable()->assertJsonValidationErrors('pickupAt');

        $this->settings($owner, ['pickupLater' => false]);
        $plain = $this->order($customer, $business, $product, ['serviceType' => 'pickup', 'pickupAt' => $at->toIso8601String()]);
        $this->assertNull(Order::where('uuid', $plain)->first()->pickup_at);
    }

    public function test_the_customer_adds_more_and_the_kitchen_gets_just_the_extra(): void
    {
        [$owner, $business, $product] = $this->shop();
        $this->settings($owner);
        $momos = Product::factory()->create(['business_id' => $business->id, 'name' => 'Fried momos', 'selling_price' => 90]);
        $customer = $this->customer();
        $uuid = $this->order($customer, $business, $product, ['serviceType' => 'pickup']);
        $this->as($owner)->patchJson("/api/v1/business/orders/{$uuid}/status", ['status' => 'confirmed'])->assertOk();

        $this->as($customer)->postJson("/api/v1/orders/{$uuid}/items", [
            'items' => [['type' => 'product', 'id' => $momos->uuid, 'quantity' => 1]],
        ])->assertOk()
            ->assertJsonPath('data.total', 210)
            ->assertJsonPath('data.kitchenChanges.0.name', 'Fried momos')
            ->assertJsonPath('data.kitchenChanges.0.quantity', 1);

        $this->assertDatabaseHas('notifications', ['user_id' => $owner->id, 'title' => "➕ Added to order ".Order::where('uuid', $uuid)->value('token').' · No. 1']);
        // The customer is not told about their own change.
        $this->assertDatabaseMissing('notifications', ['user_id' => $customer->id, 'title' => 'Order updated']);

        // Someone else's order, or a finished one: no.
        $this->as($this->customer())->postJson("/api/v1/orders/{$uuid}/items", [
            'items' => [['type' => 'product', 'id' => $momos->uuid]],
        ])->assertNotFound();
        $this->as($owner)->patchJson("/api/v1/business/orders/{$uuid}/status", ['status' => 'paid', 'payment_method' => 'cod'])->assertOk();
        $this->as($customer)->postJson("/api/v1/orders/{$uuid}/items", [
            'items' => [['type' => 'product', 'id' => $momos->uuid]],
        ])->assertUnprocessable();
    }
}
