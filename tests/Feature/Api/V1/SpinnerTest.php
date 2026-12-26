<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\Offer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SpinnerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->atNoon();
    }

    private function customer(): User
    {
        return User::factory()->create(); // default role customer
    }

    private function token(User $user): string
    {
        return $user->createToken('api')->plainTextToken;
    }

    private function businessWithOffers(int $offers = 3): Business
    {
        $business = Business::factory()->create();
        Offer::factory()->count($offers)->create(['business_id' => $business->id]);

        return $business;
    }

    public function test_public_profile_is_visible_logged_out_with_spin_locked(): void
    {
        $business = $this->businessWithOffers();

        $this->getJson("/api/v1/businesses/{$business->slug}")
            ->assertOk()
            ->assertJsonPath('data.business.name', $business->name)
            ->assertJsonPath('data.spin.available', true)
            ->assertJsonPath('data.spin.requiresLogin', true)
            ->assertJsonPath('data.spin.alreadySpunToday', null)
            ->assertJsonCount(3, 'data.business.offers');
    }

    public function test_public_profile_hides_owner_only_fields(): void
    {
        $business = Business::factory()->create(['gst' => 'GST123', 'email' => 'owner@x.com']);

        $json = $this->getJson("/api/v1/businesses/{$business->slug}")->json('data.business');
        $this->assertArrayNotHasKey('gst', $json);
        $this->assertArrayNotHasKey('email', $json);
    }

    public function test_unknown_slug_returns_404(): void
    {
        $this->getJson('/api/v1/businesses/nope')->assertStatus(404);
    }

    public function test_authenticated_customer_can_spin_and_win_a_reward(): void
    {
        $customer = $this->customer();
        $business = $this->businessWithOffers();

        $response = $this->withToken($this->token($customer))
            ->postJson('/api/v1/spinner/spin', ['businessSlug' => $business->slug]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['reward' => ['id', 'code', 'title', 'status'], 'offer' => ['id', 'title']]]);

        $this->assertDatabaseHas('rewards', ['customer_id' => $customer->id, 'status' => 'active']);
        $this->assertDatabaseHas('spins', ['customer_id' => $customer->id, 'business_id' => $business->id]);
        $this->assertSame(1, $business->fresh()->total_spins);
    }

    public function test_spinning_awards_listee_coins(): void
    {
        config()->set('loyalty.earn.spin', 10);
        $customer = $this->customer();
        $business = $this->businessWithOffers();

        $this->withToken($this->token($customer))
            ->postJson('/api/v1/spinner/spin', ['businessSlug' => $business->slug])
            ->assertOk();

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $customer->id,
            'business_id' => $business->id,
            'source' => 'spin',
            'amount' => 10,
        ]);
        $this->assertSame(10, $customer->coinBalance());
    }

    public function test_spin_is_limited_to_once_per_business_per_day(): void
    {
        $customer = $this->customer();
        $business = $this->businessWithOffers();
        $token = $this->token($customer);

        $this->withToken($token)->postJson('/api/v1/spinner/spin', ['businessSlug' => $business->slug])->assertOk();

        $this->withToken($token)->postJson('/api/v1/spinner/spin', ['businessSlug' => $business->slug])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['spin']);
    }

    public function test_spin_requires_authentication(): void
    {
        $business = $this->businessWithOffers();

        $this->postJson('/api/v1/spinner/spin', ['businessSlug' => $business->slug])
            ->assertStatus(401);
    }

    public function test_spin_fails_when_business_has_no_live_offers(): void
    {
        $business = Business::factory()->create(); // no offers

        $this->withToken($this->token($this->customer()))
            ->postJson('/api/v1/spinner/spin', ['businessSlug' => $business->slug])
            ->assertStatus(422);
    }

    public function test_limited_offer_stock_decrements_on_win(): void
    {
        $customer = $this->customer();
        $business = Business::factory()->create();
        // The wheel needs three prizes; all limited, so whichever wins loses one.
        $offers = Offer::factory()->count(3)->limited(5)->create(['business_id' => $business->id]);

        $this->withToken($this->token($customer))
            ->postJson('/api/v1/spinner/spin', ['businessSlug' => $business->slug])
            ->assertOk();

        $this->assertSame(14, (int) Offer::whereIn('id', $offers->pluck('id'))->sum('remaining_quantity'));
    }

    public function test_already_spun_today_flag_reflects_history(): void
    {
        $customer = $this->customer();
        $business = $this->businessWithOffers();
        $token = $this->token($customer);

        $this->withToken($token)->postJson('/api/v1/spinner/spin', ['businessSlug' => $business->slug])->assertOk();

        $this->withToken($token)->getJson("/api/v1/businesses/{$business->slug}")
            ->assertJsonPath('data.spin.alreadySpunToday', true);
    }
}
