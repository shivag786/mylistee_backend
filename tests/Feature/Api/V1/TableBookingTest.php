<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\TableBooking;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class TableBookingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        // 10:00 local on a fixed day, so slots are predictable.
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00', 'Asia/Kolkata'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    /** A shop with a café floor (2 tables) and a rooftop (1 big table), booking switched on. */
    private function shop(array $settings = []): array
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create([
            'owner_id' => $owner->id, 'status' => 'active', 'opening_time' => '10:00:00', 'closing_time' => '22:00:00',
        ]);

        $this->as($owner)->putJson('/api/v1/business/booking/floor', ['areas' => [
            ['name' => 'Café floor', 'kind' => 'indoor', 'width' => 12, 'height' => 8, 'tables' => [
                ['label' => 'T1', 'seats' => 2, 'shape' => 'couple', 'x' => 2, 'y' => 2, 'tags' => ['window']],
                ['label' => 'T2', 'seats' => 4, 'shape' => 'square', 'x' => 6, 'y' => 2],
            ]],
            ['name' => 'Rooftop', 'kind' => 'rooftop', 'width' => 10, 'height' => 8, 'tables' => [
                ['label' => 'R1', 'seats' => 8, 'shape' => 'round', 'x' => 5, 'y' => 4, 'tags' => ['view']],
            ]],
        ]])->assertOk()->assertJsonPath('data.0.tables.0.tags.0', 'window');

        $this->as($owner)->putJson('/api/v1/business/booking/settings', array_merge([
            'enabled' => true, 'autoConfirm' => true, 'slotMinutes' => 30, 'durationMinutes' => 90,
            'addons' => [['name' => 'Birthday cake', 'price' => 450, 'emoji' => '🎂'], ['name' => 'Balloon decoration', 'price' => 300]],
        ], $settings))->assertOk();

        return [$owner, $business->fresh()];
    }

    private function tableIds(Business $business, array $labels): array
    {
        return $business->tables()->whereIn('label', $labels)->pluck('uuid')->all();
    }

    public function test_customer_sees_floor_plan_and_free_slots(): void
    {
        [, $business] = $this->shop();

        $this->getJson("/api/v1/businesses/{$business->slug}")->assertOk()->assertJsonPath('data.business.tableBooking', true);
        $this->getJson("/api/v1/businesses/{$business->slug}/booking")
            ->assertOk()
            ->assertJsonPath('data.settings.enabled', true)
            ->assertJsonCount(2, 'data.areas')
            ->assertJsonPath('data.areas.1.kind', 'rooftop')
            ->assertJsonPath('data.areas.1.tables.0.seats', 8);

        // Today: 10:00 now + 60 min notice → first slot 11:00; last start 20:30 (90 min before 22:00).
        $slots = $this->getJson("/api/v1/businesses/{$business->slug}/booking/availability?date=2026-12-01")
            ->assertOk()->json('data.slots');
        $this->assertSame('11:00', $slots[0]['time']);
        $this->assertSame('20:30', end($slots)['time']);
        $this->assertCount(3, $slots[0]['free']);
    }

    public function test_auto_confirmed_booking_with_addons_blocks_the_table(): void
    {
        [, $business] = $this->shop();
        $customer = User::factory()->create();

        $id = $this->as($customer)->postJson("/api/v1/businesses/{$business->slug}/bookings", [
            'date' => '2026-12-01', 'time' => '19:00', 'guests' => 2, 'tableIds' => $this->tableIds($business, ['T1']),
            'occasion' => 'anniversary', 'occasionNote' => 'Happy anniversary Riya',
            'addons' => [['name' => 'Birthday cake', 'qty' => 1], ['name' => 'Not on the list']],
            'name' => 'Aman', 'phone' => '9876543210',
        ])->assertCreated()
            ->assertJsonPath('data.booking.status', 'confirmed')
            ->assertJsonPath('data.booking.addonsTotal', 450)
            ->assertJsonCount(1, 'data.booking.addons')
            ->assertJsonPath('data.checkout', null)
            ->json('data.booking.id');

        // The shop hears about it.
        $this->assertDatabaseHas('owner_alerts', ['business_id' => $business->id, 'type' => 'table_booking']);

        // T1 is no longer free at 19:00 or 19:30 (90 min overlap), free again at 20:30.
        $slots = collect($this->getJson("/api/v1/businesses/{$business->slug}/booking/availability?date=2026-12-01")->json('data.slots'))->keyBy('time');
        $t1 = $this->tableIds($business, ['T1'])[0];
        $this->assertNotContains($t1, $slots['19:00']['free']);
        $this->assertNotContains($t1, $slots['20:00']['free']);
        $this->assertContains($t1, $slots['20:30']['free']);

        // Nobody else can book T1 at 19:30.
        $this->as(User::factory()->create())->postJson("/api/v1/businesses/{$business->slug}/bookings", [
            'date' => '2026-12-01', 'time' => '19:30', 'guests' => 2, 'tableIds' => [$t1], 'name' => 'B', 'phone' => '9876543211',
        ])->assertStatus(422);

        // The customer sees it, then cancels in time.
        $this->as($customer)->getJson('/api/v1/bookings')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->as($customer)->postJson("/api/v1/bookings/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_manual_confirm_shop_decides_and_tables_must_seat_everyone(): void
    {
        [$owner, $business] = $this->shop(['autoConfirm' => false]);
        $customer = User::factory()->create();

        // 6 guests don't fit at a 4-seat table.
        $this->as($customer)->postJson("/api/v1/businesses/{$business->slug}/bookings", [
            'date' => '2026-12-02', 'time' => '20:00', 'guests' => 6, 'tableIds' => $this->tableIds($business, ['T2']), 'name' => 'Big family', 'phone' => '9876543210',
        ])->assertStatus(422);

        // Joining T1 + T2 seats 6.
        $id = $this->as($customer)->postJson("/api/v1/businesses/{$business->slug}/bookings", [
            'date' => '2026-12-02', 'time' => '20:00', 'guests' => 6, 'tableIds' => $this->tableIds($business, ['T1', 'T2']), 'name' => 'Big family', 'phone' => '9876543210',
        ])->assertCreated()->assertJsonPath('data.booking.status', 'pending')->json('data.booking.id');

        $this->as($owner)->getJson('/api/v1/business/bookings?date=2026-12-02')
            ->assertOk()->assertJsonPath('data.items.0.id', $id)->assertJsonPath('data.pendingCount', 1);

        $this->as($owner)->patchJson("/api/v1/business/bookings/{$id}", ['status' => 'confirmed'])
            ->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->assertDatabaseHas('notifications', ['user_id' => $customer->id, 'title' => 'Booking confirmed · '.$business->name]);

        $this->as($owner)->patchJson("/api/v1/business/bookings/{$id}", ['status' => 'seated'])->assertOk();
        // Can't go back.
        $this->as($owner)->patchJson("/api/v1/business/bookings/{$id}", ['status' => 'declined'])->assertStatus(422);
    }

    public function test_switched_off_booking_and_phone_booking_by_shop(): void
    {
        [$owner, $business] = $this->shop(['enabled' => false, 'maxGuests' => 4]);

        $this->getJson("/api/v1/businesses/{$business->slug}/booking/availability?date=2026-12-01")
            ->assertOk()->assertJsonCount(0, 'data.slots');
        $this->as(User::factory()->create())->postJson("/api/v1/businesses/{$business->slug}/bookings", [
            'date' => '2026-12-01', 'time' => '19:00', 'guests' => 2, 'tableIds' => $this->tableIds($business, ['T1']), 'name' => 'X', 'phone' => '9876543210',
        ])->assertStatus(422);

        // The shop can still add a phone booking, even above the online guest limit.
        $this->as($owner)->postJson('/api/v1/business/bookings', [
            'date' => '2026-12-01', 'time' => '13:00', 'guests' => 8, 'tableIds' => $this->tableIds($business, ['R1']), 'name' => 'Office party', 'source' => 'phone',
        ])->assertCreated()->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.source', 'phone');
    }

    public function test_advance_is_due_only_with_a_gateway_and_unpaid_holds_expire(): void
    {
        // Without Razorpay set up, an advance rule can't be charged: booking goes through, nothing due.
        [, $business] = $this->shop(['advanceMode' => 'per_guest', 'advanceAmount' => 100]);
        $this->as(User::factory()->create())->postJson("/api/v1/businesses/{$business->slug}/bookings", [
            'date' => '2026-12-01', 'time' => '19:00', 'guests' => 2, 'tableIds' => $this->tableIds($business, ['T1']), 'name' => 'A', 'phone' => '9876543210',
        ])->assertCreated()->assertJsonPath('data.booking.advanceStatus', 'none');

        // A held booking whose advance was never paid frees the table after the shop's hold time.
        $held = TableBooking::create([
            'business_id' => $business->id, 'name' => 'Held', 'guests' => 4,
            'starts_at' => Carbon::parse('2026-12-01 21:00', 'Asia/Kolkata')->utc(), 'ends_at' => Carbon::parse('2026-12-01 22:30', 'Asia/Kolkata')->utc(),
            'status' => 'pending', 'advance_amount' => 400, 'advance_status' => 'due',
        ]);
        $held->tables()->attach($business->tables()->where('label', 'T2')->value('id'));
        TableBooking::whereKey($held->id)->update(['created_at' => now()->subMinutes(30)]);

        $this->getJson("/api/v1/businesses/{$business->slug}/booking/availability?date=2026-12-01")->assertOk();
        $this->assertSame('cancelled', $held->fresh()->status);
    }

    public function test_staff_waiter_can_handle_bookings_but_not_change_settings(): void
    {
        [$owner, $business] = $this->shop();
        $waiter = User::factory()->create(['role' => 'staff']);
        $business->staff()->create(['user_id' => $waiter->id, 'name' => 'W', 'phone' => '9811111111', 'role' => 'waiter', 'permissions' => ['take_orders', 'bookings'], 'active' => true]);

        $this->as($waiter)->getJson('/api/v1/business/bookings')->assertOk();
        $this->as($waiter)->putJson('/api/v1/business/booking/settings', ['enabled' => false])->assertForbidden();
    }

    public function test_demo_floor_command_sets_up_a_shop(): void
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id, 'status' => 'active', 'slug' => 'demo-bakery']);
        \App\Models\Product::factory()->create(['business_id' => $business->id, 'name' => 'black forest cake', 'selling_price' => 450]);

        $this->artisan('listee:demo-floor', ['slug' => 'demo-bakery'])->assertSuccessful();
        $this->artisan('listee:demo-floor', ['slug' => 'demo-bakery'])->assertFailed(); // never overwrites

        $this->getJson('/api/v1/businesses/demo-bakery/booking')
            ->assertOk()
            ->assertJsonPath('data.settings.enabled', true)
            ->assertJsonCount(2, 'data.areas')
            ->assertJsonCount(6, 'data.areas.0.tables')
            ->assertJsonPath('data.settings.addons.0.name', 'Black Forest Cake');
    }
}
