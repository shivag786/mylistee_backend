<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Business;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** The vendor app's Money tab / Sales report numbers, and the live tables board. */
class SalesReportAndLiveTablesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        // 2 pm on a Thursday, shop time.
        Carbon::setTestNow(Carbon::parse('2026-11-12 14:00:00', 'Asia/Kolkata'));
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

    /** @return array{0: User, 1: Business, 2: Product} */
    private function shop(): array
    {
        $owner = User::factory()->businessOwner()->create(['name' => 'Owner']);
        $business = Business::factory()->create(['owner_id' => $owner->id]);
        $product = Product::factory()->create(['business_id' => $business->id, 'name' => 'Samosa', 'selling_price' => 100, 'stock_qty' => null]);

        return [$owner, $business, $product];
    }

    private function bill(User $owner, Product $product, int $qty, array $extra = []): string
    {
        return $this->as($owner)->postJson('/api/v1/business/orders', [
            'items' => [['type' => 'product', 'id' => $product->uuid, 'quantity' => $qty]],
        ] + $extra)->assertCreated()->json('data.id');
    }

    public function test_money_today_splits_cash_and_upi_and_counts_cancelled_orders(): void
    {
        [$owner, , $product] = $this->shop();
        User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active, 'phone' => '9876543210']);

        $this->bill($owner, $product, 3, ['paid' => 'cod', 'customerPhone' => '9876543210']);   // 300 cash, a new customer
        $this->bill($owner, $product, 1, ['paid' => 'upi']);                                    // 100 UPI
        $open = $this->bill($owner, $product, 2);                                               // not paid yet
        $this->as($owner)->patchJson("/api/v1/business/orders/{$open}/status", ['status' => 'cancelled'])->assertOk();

        $res = $this->as($owner)->getJson('/api/v1/business/sales-report?period=today')->assertOk();
        $this->assertSame('2026-11-12', $res->json('data.from'));
        $this->assertSame(1, $res->json('data.days'));
        $this->assertEquals(400, $res->json('data.totals.sales'));
        $this->assertSame(2, $res->json('data.totals.orders'));
        $this->assertEquals(200, $res->json('data.totals.averageBill'));
        $this->assertSame(1, $res->json('data.totals.newCustomers'));
        $this->assertEquals(300, $res->json('data.payments.cash.amount'));
        $this->assertEquals(100, $res->json('data.payments.upiCard.amount'));
        $this->assertEquals(0, $res->json('data.payments.listeePay.amount'));
        $this->assertSame(1, $res->json('data.cancelled.orders'));
        $this->assertSame('Samosa', $res->json('data.topItems.0.name'));
        $this->assertSame(4, $res->json('data.topItems.0.quantity'));
    }

    public function test_seven_days_has_a_bar_per_day_and_compares_with_the_week_before(): void
    {
        [$owner, , $product] = $this->shop();

        Carbon::setTestNow(Carbon::parse('2026-11-03 13:00:00', 'Asia/Kolkata'));    // the week before
        $this->bill($owner, $product, 1, ['paid' => 'cod']);
        Carbon::setTestNow(Carbon::parse('2026-11-10 13:00:00', 'Asia/Kolkata'));
        $this->bill($owner, $product, 2, ['paid' => 'cod']);
        Carbon::setTestNow(Carbon::parse('2026-11-12 14:00:00', 'Asia/Kolkata'));
        $this->bill($owner, $product, 1, ['paid' => 'cod']);

        $res = $this->as($owner)->getJson('/api/v1/business/sales-report?period=7d')->assertOk()
            ->assertJsonCount(7, 'data.series')
            ->assertJsonPath('data.from', '2026-11-06')
            ->assertJsonPath('data.to', '2026-11-12')
            ->assertJsonPath('data.previous.from', '2026-10-30')
            ->assertJsonPath('data.previous.orders', 1);
        $this->assertEquals(300, $res->json('data.totals.sales'));
        $this->assertEquals(100, $res->json('data.previous.sales'));
        $series = collect($res->json('data.series'))->keyBy('date');
        $this->assertEquals(200, $series['2026-11-10']['amount']);
        $this->assertSame(0, $series['2026-11-11']['orders']);

        $this->as($owner)->getJson('/api/v1/business/sales-report?period=month')->assertOk()
            ->assertJsonPath('data.from', '2026-11-01')
            ->assertJsonCount(12, 'data.series')
            ->assertJsonPath('data.totals.orders', 3);
        $this->as($owner)->getJson('/api/v1/business/sales-report?period=week')->assertStatus(422);
    }

    public function test_a_waiter_cannot_see_sales_but_sees_the_tables(): void
    {
        [$owner] = $this->shop();
        $this->as($owner)->postJson('/api/v1/business/staff', [
            'name' => 'Waiter Ravi', 'phone' => '9812345678', 'pin' => '4826', 'role' => 'waiter',
        ])->assertCreated();
        $waiter = \App\Models\BusinessStaff::where('phone', '9812345678')->firstOrFail()->user;

        $this->as($waiter)->getJson('/api/v1/business/sales-report')->assertForbidden();
        $this->as($waiter)->getJson('/api/v1/business/tables/live')->assertOk();
    }

    public function test_live_tables_show_free_busy_and_booked(): void
    {
        [$owner, , $product] = $this->shop();
        $this->as($owner)->putJson('/api/v1/business/service-settings', ['modes' => ['pickup', 'dine_in'], 'defaultMode' => 'dine_in'])->assertOk();
        $t1 = $this->as($owner)->postJson('/api/v1/business/tables', ['label' => 'T1', 'capacity' => 2])->json('data.id');
        $t2 = $this->as($owner)->postJson('/api/v1/business/tables', ['label' => 'T2', 'capacity' => 4])->json('data.id');
        $t3 = $this->as($owner)->postJson('/api/v1/business/tables', ['label' => 'T3', 'capacity' => 6])->json('data.id');

        // T1: a running bill. T2: booked for 8 pm tonight. T3: free.
        $this->bill($owner, $product, 2, ['serviceType' => 'dine_in', 'table' => $t1]);
        $this->as($owner)->putJson('/api/v1/business/booking/settings', ['enabled' => true, 'autoConfirm' => true])->assertOk();
        $this->as($owner)->postJson('/api/v1/business/bookings', [
            'date' => '2026-11-12', 'time' => '20:00', 'guests' => 4, 'tableIds' => [$t2], 'name' => 'Anjali',
        ])->assertSuccessful();

        $res = $this->as($owner)->getJson('/api/v1/business/tables/live')->assertOk()
            ->assertJsonPath('data.bookings.on', true)
            ->assertJsonPath('data.bookings.today', 1);
        $live = collect($res->json('data.tables'))->keyBy('id');
        $this->assertSame('busy', $live[$t1]['live']['state']);
        $this->assertEquals(200, $live[$t1]['live']['amount']);
        $this->assertNotNull($live[$t1]['live']['orderId']);
        $this->assertSame('booked', $live[$t2]['live']['state']);
        $this->assertSame('20:00', $live[$t2]['live']['time']);
        $this->assertSame('Anjali', $live[$t2]['live']['name']);
        $this->assertSame('free', $live[$t3]['live']['state']);
        $this->assertNotNull($live[$t3]['qrUrl']);

        // Paying the bill frees T1; guests arriving makes T2 busy.
        $order = $live[$t1]['live']['orderId'];
        $this->as($owner)->patchJson("/api/v1/business/orders/{$order}/status", ['status' => 'paid', 'payment_method' => 'cod'])->assertOk();
        $this->as($owner)->patchJson('/api/v1/business/bookings/'.$live[$t2]['live']['bookingId'], ['status' => 'seated'])->assertOk();

        $live = collect($this->as($owner)->getJson('/api/v1/business/tables/live')->json('data.tables'))->keyBy('id');
        $this->assertSame('free', $live[$t1]['live']['state']);
        $this->assertSame('busy', $live[$t2]['live']['state']);
        $this->assertSame('Anjali', $live[$t2]['live']['name']);
    }
}
