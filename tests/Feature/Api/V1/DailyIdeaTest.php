<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\BusinessVisit;
use App\Models\Combo;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** The dashboard's daily idea: the popup once ever, real numbers, only steps not taken yet. */
class DailyIdeaTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Business $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-23 23:00:00', 'Asia/Kolkata')->utc());
        $this->owner = User::factory()->businessOwner()->create();
        $this->shop = Business::factory()->create(['owner_id' => $this->owner->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function idea(): array
    {
        return $this->actingAs($this->owner)->getJson('/api/v1/business/dashboard')->assertOk()->json('data.dailyIdea');
    }

    public function test_the_popup_shows_once_ever_and_the_card_idea_changes_daily(): void
    {
        $first = $this->idea();
        $this->assertTrue($first['showPopup']);
        $this->assertCount(5, $first['ideas']);

        $this->actingAs($this->owner)->postJson('/api/v1/business/dashboard/daily-idea/seen')->assertOk();
        $this->assertFalse($this->idea()['showPopup']);

        // Past midnight in the shop's time zone.
        Carbon::setTestNow(now()->addHours(2));
        $next = $this->idea();
        $this->assertFalse($next['showPopup']);
        $this->assertNotSame($first['ideas'][0], $next['ideas'][0]);
    }

    public function test_it_counts_real_visits_and_customer_orders_and_skips_done_steps(): void
    {
        BusinessVisit::factory()->count(4)->create(['business_id' => $this->shop->id]);
        BusinessVisit::factory()->create(['business_id' => $this->shop->id, 'created_at' => now()->subDays(40)]);
        Order::factory()->create(['business_id' => $this->shop->id, 'source' => 'online', 'status' => 'completed']);
        Order::factory()->create(['business_id' => $this->shop->id, 'source' => 'counter', 'status' => 'completed']);
        Combo::factory()->create(['business_id' => $this->shop->id, 'is_visible' => true, 'starts_at' => null, 'ends_at' => null]);

        $idea = $this->idea();
        $this->assertSame(4, $idea['visits']);
        $this->assertSame(1, $idea['customerOrders']);
        $this->assertNotContains('combo', $idea['ideas']);
        $this->assertNotContains('bill', $idea['ideas']); // a counter bill already has its customer
    }

    public function test_a_walk_in_number_on_a_bill_counts_as_done(): void
    {
        $bill = Order::factory()->create(['business_id' => $this->shop->id, 'source' => 'counter', 'status' => 'completed', 'customer_id' => null]);
        $this->assertContains('bill', $this->idea()['ideas']);

        $bill->update(['delivery_phone' => '9000000033']);
        $this->assertNotContains('bill', $this->idea()['ideas']);
    }
}
