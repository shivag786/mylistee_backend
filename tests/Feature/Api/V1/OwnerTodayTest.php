<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\BusinessStaff;
use App\Models\Product;
use App\Models\RawMaterial;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The web dashboard's day in one call: money by way of payment, every bill,
 * live orders, staff, raw stock running low and khata — each part only for
 * someone allowed to see it.
 */
class OwnerTodayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        Carbon::setTestNow(Carbon::parse('2026-12-08 14:00:00', 'Asia/Kolkata'));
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

    public function test_the_owner_sees_the_whole_day(): void
    {
        $owner = User::factory()->businessOwner()->create(['name' => 'Owner']);
        $business = Business::factory()->create(['owner_id' => $owner->id, 'kitchen_enabled' => true]);
        $thali = Product::factory()->create(['business_id' => $business->id, 'name' => 'Veg Thali', 'selling_price' => 200, 'stock_qty' => null]);
        Product::factory()->create(['business_id' => $business->id, 'name' => 'Rasmalai', 'selling_price' => 60, 'in_stock' => false]);
        RawMaterial::create(['business_id' => $business->id, 'name' => 'Paneer', 'unit' => 'kg', 'stock_qty' => 1, 'low_stock_at' => 3, 'is_active' => true]);
        RawMaterial::create(['business_id' => $business->id, 'name' => 'Rice', 'unit' => 'kg', 'stock_qty' => 40, 'low_stock_at' => 5, 'is_active' => true]);
        $item = [['type' => 'product', 'id' => $thali->uuid, 'quantity' => 1]];

        $this->as($owner)->postJson('/api/v1/business/orders', ['items' => $item, 'paid' => 'cod'])->assertCreated();
        $this->as($owner)->postJson('/api/v1/business/orders', ['items' => $item, 'payments' => [
            ['method' => 'upi', 'amount' => 150], ['method' => 'cod'],
        ]])->assertCreated();
        $this->as($owner)->postJson('/api/v1/business/orders', ['items' => $item, 'paid' => 'credit', 'customerPhone' => '9876543210'])->assertCreated();
        $this->as($owner)->postJson('/api/v1/business/orders', ['items' => $item])->assertCreated();
        $this->as($owner)->postJson('/api/v1/business/staff', ['name' => 'Ravi', 'phone' => '9812345678', 'pin' => '4826', 'role' => 'waiter'])->assertCreated();

        $data = $this->as($owner)->getJson('/api/v1/business/dashboard/today')->assertOk()->json('data');

        $this->assertSame(4, $data['bills']['total']);
        $this->assertSame(3, $data['bills']['paid']);
        $this->assertSame(1, $data['bills']['open']);
        $this->assertSame(1, $data['live']['openBills']);
        $this->assertContains('UPI ₹150 + Cash ₹50', collect($data['bills']['list'])->pluck('payment')->all());

        $this->assertEquals(600, $data['money']['sales']);
        $pay = collect($data['money']['payments'])->keyBy('method');
        $this->assertEquals(250, $pay['cash']['amount']);
        $this->assertEquals(150, $pay['upi']['amount']);
        $this->assertEquals(200, $pay['credit']['amount']);
        $this->assertCount(7, $data['week']);

        $this->assertSame(1, $data['stock']['low']);
        $this->assertSame('Paneer', $data['stock']['list'][0]['name']);
        $this->assertSame(1, $data['menu']['soldOut']);
        $this->assertSame(['Rasmalai'], $data['menu']['soldOutNames']);
        $this->assertEquals(200, $data['khata']['totalDue']);
        $this->assertSame(1, $data['staff']['total']);
        $this->assertSame('Ravi', $data['staff']['people'][0]['name']);
    }

    public function test_a_waiter_sees_no_money_staff_or_stock(): void
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id]);
        $this->as($owner)->postJson('/api/v1/business/staff', ['name' => 'Ravi', 'phone' => '9812345678', 'pin' => '4826', 'role' => 'waiter'])->assertCreated();
        $waiter = BusinessStaff::where('phone', '9812345678')->firstOrFail()->user;

        $data = $this->as($waiter)->getJson('/api/v1/business/dashboard/today')->assertOk()->json('data');

        $this->assertArrayHasKey('bills', $data);
        $this->assertArrayHasKey('live', $data);
        foreach (['money', 'week', 'staff', 'stock', 'khata', 'customers', 'alerts'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $data, "$hidden should be hidden from a waiter");
        }
        $this->assertSame($business->id, $waiter->business()->id);
    }
}
