<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\BusinessStaff;
use App\Models\BusinessTable;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The tag on the shop's order card: where the order came from.
 */
class OrderChannelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    public function test_each_order_says_where_it_came_from(): void
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id]);
        $table = BusinessTable::create(['business_id' => $business->id, 'label' => 'T1']);
        $this->as($owner)->postJson('/api/v1/business/staff', ['name' => 'Ravi', 'phone' => '9812345678', 'pin' => '4826', 'role' => 'waiter'])->assertCreated();
        $this->as($owner)->postJson('/api/v1/business/staff', ['name' => 'Sita', 'phone' => '9812345679', 'pin' => '4827', 'role' => 'cashier'])->assertCreated();
        $waiter = BusinessStaff::where('phone', '9812345678')->firstOrFail()->user;
        $cashier = BusinessStaff::where('phone', '9812345679')->firstOrFail()->user;

        $make = fn (array $a) => Order::factory()->create(['business_id' => $business->id] + $a)->token;
        $tokens = [
            'counter' => $make(['source' => 'counter', 'created_by' => $owner->id]),
            'cashier' => $make(['source' => 'counter', 'created_by' => $cashier->id]),
            'waiter' => $make(['source' => 'counter', 'created_by' => $waiter->id, 'table_id' => $table->id]),
            'qr' => $make(['source' => 'app', 'table_id' => $table->id]),
            'app' => $make(['source' => 'app']),
        ];

        $channels = collect($this->as($owner)->getJson('/api/v1/business/orders')->assertOk()->json('data'))
            ->pluck('channel', 'token');

        $this->assertSame('counter', $channels[$tokens['counter']]);
        $this->assertSame('counter', $channels[$tokens['cashier']]);
        $this->assertSame('waiter', $channels[$tokens['waiter']]);
        $this->assertSame('table_qr', $channels[$tokens['qr']]);
        $this->assertSame('app', $channels[$tokens['app']]);
    }

    public function test_the_table_board_shows_a_qr_order_still_to_accept(): void
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id]);
        $table = BusinessTable::create(['business_id' => $business->id, 'label' => 'T2']);
        Order::factory()->create(['business_id' => $business->id, 'source' => 'app', 'table_id' => $table->id, 'placed_at' => now()]);

        $bill = collect($this->as($owner)->getJson('/api/v1/business/tables/live')->assertOk()->json('data.tables'))
            ->firstWhere('label', 'T2')['live']['bills'][0];

        $this->assertSame('placed', $bill['status']);
        $this->assertSame('table_qr', $bill['channel']);
    }

    public function test_the_shop_turns_on_a_kot_when_an_order_is_accepted(): void
    {
        $owner = User::factory()->businessOwner()->create();
        Business::factory()->create(['owner_id' => $owner->id]);

        $this->as($owner)->getJson('/api/v1/business/payment-message')->assertOk()->assertJsonPath('data.kotOnAccept', false);
        $this->as($owner)->putJson('/api/v1/business/payment-message', ['kotOnAccept' => true])->assertOk()->assertJsonPath('data.kotOnAccept', true);
        $this->as($owner)->putJson('/api/v1/business/payment-message', ['kotOnAccept' => 'maybe'])->assertUnprocessable();
    }

    public function test_order_history_pages_carry_totals_for_the_whole_list(): void
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id]);
        $make = fn (array $a) => Order::factory()->create(['business_id' => $business->id, 'source' => 'counter'] + $a);
        $make(['status' => 'completed', 'total' => 300, 'payment_method' => 'cod']);
        $make(['status' => 'completed', 'total' => 200, 'payment_method' => 'upi']);
        $make(['status' => 'confirmed', 'total' => 150]);
        $make(['status' => 'cancelled', 'total' => 999]);

        $summary = $this->as($owner)->getJson('/api/v1/business/orders?status=all&page=1&perPage=5')
            ->assertOk()->json('meta.summary');

        $this->assertSame(3, $summary['orders']);
        $this->assertEquals(650, $summary['sales']);
        $this->assertEquals(150, $summary['due']);
        $pay = collect($summary['payments'])->pluck('amount', 'method');
        $this->assertEquals(300, $pay['cash']);
        $this->assertEquals(200, $pay['upi']);
    }
}
