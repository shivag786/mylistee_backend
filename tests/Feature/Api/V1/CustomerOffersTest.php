<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\Reward;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The shop's list of customers' offers: today's first, ticked off when taken. */
class CustomerOffersTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Business $shop;

    protected function setUp(): void
    {
        parent::setUp();
        // 26 Dec, 3:30 pm in India.
        Carbon::setTestNow('2026-12-26 10:00:00');
        $this->owner = User::factory()->businessOwner()->create();
        $this->shop = Business::factory()->create(['owner_id' => $this->owner->id]);
        Sanctum::actingAs($this->owner);
    }

    /** @param array<string, mixed> $extra */
    private function won(string $at, array $extra = []): Reward
    {
        $won = Carbon::parse($at);

        return Reward::factory()->create($extra + ['business_id' => $this->shop->id, 'won_at' => $won, 'expires_at' => $won->copy()->addDay()]);
    }

    private function offers(string $query = ''): TestResponse
    {
        return $this->getJson('/api/v1/business/customer-offers'.$query);
    }

    public function test_it_opens_on_today_newest_first_with_the_number_masked(): void
    {
        $priya = User::factory()->create(['name' => 'Priya', 'phone' => '+919876543210']);
        $first = $this->won('2026-12-26 05:00:00', ['customer_id' => $priya->id]);
        $second = $this->won('2026-12-26 09:00:00');
        $this->won('2026-12-20 09:00:00');
        Reward::factory()->create(['won_at' => now()]); // another shop's

        $res = $this->offers()->assertOk()
            ->assertJsonCount(2, 'data.offers')
            ->assertJsonPath('data.offers.0.id', $second->uuid)
            ->assertJsonPath('data.offers.1.id', $first->uuid)
            ->assertJsonPath('data.offers.1.customerName', 'Priya')
            ->assertJsonPath('data.offers.1.customerPhone', 'XXXXXXX210')
            ->assertJsonPath('data.offers.1.from', 'Spin & win')
            ->assertJsonPath('data.counts', ['waiting' => 2, 'taken' => 0]);
        $this->assertStringNotContainsString('9876543', $res->getContent());
        $this->assertStringNotContainsString($first->code, $res->getContent());
    }

    public function test_the_day_changes_at_the_shops_day_start(): void
    {
        $this->won('2026-12-25 22:29:00'); // 26 Dec, 3:59 am: still the 25th for the shop
        $today = $this->won('2026-12-25 22:31:00'); // 4:01 am

        $this->offers()->assertJsonCount(1, 'data.offers')->assertJsonPath('data.offers.0.id', $today->uuid)
            // Last night's still works: the page says so.
            ->assertJsonPath('data.stillOpen', 1);
        $this->offers('?period=yesterday')->assertJsonCount(1, 'data.offers');
        $this->offers('?period=open')->assertJsonCount(2, 'data.offers')->assertJsonPath('data.stillOpen', 0);
    }

    public function test_week_and_own_dates(): void
    {
        $this->won('2026-12-20 08:00:00');
        $this->won('2026-12-19 08:00:00');
        $this->won('2026-11-02 08:00:00');

        $this->offers('?period=week')->assertJsonCount(1, 'data.offers')->assertJsonPath('data.from', '2026-12-20');
        $this->offers('?period=custom&from=2026-11-01&to=2026-12-19')->assertJsonCount(2, 'data.offers');
        $this->offers('?period=custom')->assertStatus(422)->assertJsonPath('message', 'Pick the first day.');
        $this->offers('?period=custom&from=2026-12-19&to=2026-11-01')->assertStatus(422)->assertJsonPath('message', 'The last day must be after the first day.');
        $this->offers('?period=custom&from=2024-01-01&to=2026-11-01')->assertStatus(422)->assertJsonPath('message', 'Pick at most one year at a time.');
    }

    public function test_the_shop_ticks_an_offer_off_and_it_moves_to_taken_on_that_day(): void
    {
        $reward = $this->won('2026-12-25 12:00:00');

        $this->postJson("/api/v1/business/customer-offers/{$reward->uuid}/taken")->assertOk()->assertJsonPath('data.status', 'redeemed');
        $this->assertDatabaseHas('rewards', ['id' => $reward->id, 'status' => 'redeemed', 'redeemed_by' => $this->owner->id]);

        // Won yesterday, taken today.
        $this->offers('?tab=taken')->assertJsonCount(1, 'data.offers')->assertJsonPath('data.counts', ['waiting' => 0, 'taken' => 1]);
        $this->offers('?period=yesterday')->assertJsonCount(0, 'data.offers');

        $this->postJson("/api/v1/business/customer-offers/{$reward->uuid}/taken")->assertStatus(422)
            ->assertJsonPath('message', 'The customer has already taken this offer.');
    }

    public function test_an_expired_offer_stays_in_the_list_but_cannot_be_taken(): void
    {
        $reward = $this->won('2026-12-25 08:00:00');

        $this->offers('?period=yesterday')->assertJsonPath('data.offers.0.status', 'expired');
        $this->postJson("/api/v1/business/customer-offers/{$reward->uuid}/taken")->assertStatus(422)->assertJsonPath('message', 'This offer has expired.');
    }

    public function test_another_shops_offer_cannot_be_ticked_off(): void
    {
        $other = Reward::factory()->create();

        $this->postJson("/api/v1/business/customer-offers/{$other->uuid}/taken")->assertStatus(422);
        $this->assertDatabaseHas('rewards', ['id' => $other->id, 'status' => 'active']);
    }
}
