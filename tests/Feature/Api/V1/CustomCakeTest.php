<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\CakeOrder;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CustomCakeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        Storage::fake('public');
        // Tue 1 Dec 2026, 10:00 local.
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

    /** A bakery taking cake orders with the default rates, 50% advance, 2 cakes a day. */
    private function shop(array $settings = []): array
    {
        $owner = User::factory()->businessOwner()->create();
        $category = BusinessCategory::factory()->create(['business_type' => 'bakery']);
        $business = Business::factory()->create(['owner_id' => $owner->id, 'status' => 'active', 'category_id' => $category->id]);
        $this->as($owner)->putJson('/api/v1/business/cakes/settings', array_merge([
            'enabled' => true, 'maxPerDay' => 2, 'advanceMode' => 'half', 'delivery' => true, 'deliveryFee' => 40,
        ], $settings))->assertOk()->assertJsonPath('data.enabled', true);

        return [$owner, $business->fresh(), $category];
    }

    private function order(Business $business, User $customer, array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->as($customer)->post("/api/v1/businesses/{$business->slug}/cake-orders", array_merge([
            'occasion' => 'birthday', 'forWhom' => 'girl', 'age' => 6,
            'flavour' => 'Chocolate', 'weight' => 1.5, 'eggless' => 1, 'style' => 'Semi-fondant', 'shape' => 'Round',
            'extras' => [['name' => 'Number candle', 'qty' => 1]],
            'message' => 'Happy Birthday Riya', 'note' => 'Less sweet',
            'date' => '2026-12-03', 'slot' => '16:00-18:00', 'fulfilment' => 'pickup',
            'name' => 'Asha', 'phone' => '9876543210',
        ], $over), ['Accept' => 'application/json']);
    }

    public function test_customer_builds_a_cake_and_the_price_comes_from_the_shop_rates(): void
    {
        [, $business] = $this->shop();
        $this->getJson("/api/v1/businesses/{$business->slug}")->assertOk()->assertJsonPath('data.business.customCakes', true);
        $page = $this->getJson("/api/v1/businesses/{$business->slug}/cakes")->assertOk();
        $page->assertJsonPath('data.open', true)->assertJsonPath('data.settings.flavours.0.name', 'Chocolate');
        // Rasmalai is off by default, so customers don't see it.
        $this->assertNotContains('Rasmalai', array_column($page->json('data.settings.flavours'), 'name'));

        $customer = User::factory()->create();
        $res = $this->order($business, $customer, ['photos' => [UploadedFile::fake()->image('ref.jpg', 1800, 1400)]])->assertCreated();
        // 600×1.5 + eggless 50×1.5 + semi-fondant 150×1.5 + candle 30 = 900 + 75 + 225 + 30
        $res->assertJsonPath('data.estimate', 1230)->assertJsonPath('data.status', 'requested')
            ->assertJsonPath('data.code', 'C-101')->assertJsonPath('data.serves', '12–15 people');
        $this->assertNotNull($res->json('data.photos.0.thumbUrl'));
        $this->assertCount(2, Storage::disk('public')->allFiles('cakes/'.$business->id.'/orders'));
    }

    public function test_rules_block_too_soon_closed_and_unknown_choices(): void
    {
        [, $business] = $this->shop(['closedDates' => ['2026-12-05']]);
        $customer = User::factory()->create();
        // Needs 24 h: today 4 pm is too soon.
        $this->order($business, $customer, ['date' => '2026-12-01'])->assertStatus(422)->assertJsonValidationErrors('date');
        // Full fondant is a slow style (48 h): Wed 2 Dec 4 pm is fine for cream but too soon for fondant.
        $this->order($business, $customer, ['style' => 'Full fondant', 'date' => '2026-12-02'])->assertStatus(422)->assertJsonValidationErrors('date');
        $this->order($business, $customer, ['date' => '2026-12-05'])->assertStatus(422)->assertJsonValidationErrors('date');
        $this->order($business, $customer, ['flavour' => 'Rasmalai'])->assertStatus(422)->assertJsonValidationErrors('flavour');
        $this->order($business, $customer, ['weight' => 1.25])->assertStatus(422)->assertJsonValidationErrors('weight');
        $this->order($business, $customer, ['style' => 'Photo print'])->assertStatus(422)->assertJsonValidationErrors('printPhoto');
        $this->order($business, $customer, ['fulfilment' => 'delivery'])->assertStatus(422)->assertJsonValidationErrors('address');
        $this->order($business, $customer, ['fulfilment' => 'midnight', 'slot' => '23:30-00:00', 'address' => 'Home'])->assertStatus(422);
    }

    public function test_shop_accepts_customer_pays_advance_at_shop_then_it_is_made_and_handed_over(): void
    {
        // The old way: the shop takes the advance itself (not Listee Pay).
        [$owner, $business] = $this->shop(['advanceVia' => 'shop']);
        $customer = User::factory()->create();
        $id = $this->order($business, $customer)->assertCreated()->json('data.id');

        $this->as($owner)->getJson('/api/v1/business/cake-orders?tab=requests')->assertOk()
            ->assertJsonPath('data.counts.requests', 1)->assertJsonPath('data.items.0.id', $id);

        // Accept at the estimate: 50% advance is due.
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'accept'])->assertOk()
            ->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.advanceAmount', 615)
            ->assertJsonPath('data.advanceStatus', 'due')->assertJsonPath('data.priceChanged', false);

        // No online payments: the customer is told to pay the shop.
        $this->as($customer)->getJson("/api/v1/cake-orders/{$id}")->assertOk()->assertJsonPath('data.payOnline', false);
        $this->as($customer)->postJson("/api/v1/cake-orders/{$id}/confirm")->assertStatus(422);

        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'advance', 'method' => 'upi'])->assertOk()
            ->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.balance', 615);
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'making'])->assertOk();
        $this->as($owner)->post("/api/v1/business/cake-orders/{$id}/photo", ['photo' => UploadedFile::fake()->image('done.jpg', 1200, 1200)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.status', 'making');
        $this->as($customer)->postJson("/api/v1/cake-orders/{$id}/react", ['reaction' => 'change', 'note' => 'More pink'])->assertOk()
            ->assertJsonPath('data.changeNote', 'More pink');
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'ready'])->assertOk();
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'complete', 'method' => 'cash'])->assertOk()
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.balanceMethod', 'cash');

        $this->assertDatabaseHas('owner_alerts', ['business_id' => $business->id, 'type' => 'cake_order']);
        $this->assertDatabaseHas('notifications', ['user_id' => $customer->id, 'title' => 'Your cake is ready 🎉']);
    }

    public function test_changed_price_without_advance_needs_the_customer_to_agree(): void
    {
        [$owner, $business] = $this->shop(['advanceMode' => 'none']);
        $customer = User::factory()->create();
        $id = $this->order($business, $customer)->json('data.id');

        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'accept', 'price' => 1400])->assertOk()
            ->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.priceChanged', true)->assertJsonPath('data.advanceStatus', 'none');
        $this->as($customer)->postJson("/api/v1/cake-orders/{$id}/confirm")->assertOk()
            ->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.total', 1400);

        // Same price and no advance: confirmed straight away.
        $id2 = $this->order($business, $customer, ['date' => '2026-12-04'])->json('data.id');
        $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id2}", ['action' => 'accept'])->assertOk()
            ->assertJsonPath('data.status', 'confirmed');
    }

    public function test_a_full_day_is_closed_to_new_orders_and_late_cancel_keeps_the_advance(): void
    {
        [$owner, $business] = $this->shop(['advanceVia' => 'shop']);
        $customer = User::factory()->create();
        foreach (range(1, 2) as $i) {
            $id = $this->order($business, $customer)->json('data.id');
            $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'accept'])->assertOk();
            $this->as($owner)->patchJson("/api/v1/business/cake-orders/{$id}", ['action' => 'advance', 'method' => 'cash'])->assertOk();
        }
        $days = collect($this->getJson("/api/v1/businesses/{$business->slug}/cakes")->json('data.days'))->keyBy('date');
        $this->assertSame('full', $days['2026-12-03']['state']);
        $this->order($business, $customer)->assertStatus(422)->assertJsonValidationErrors('date');

        // Within 24 h of pickup the advance stays with the shop.
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00', 'Asia/Kolkata'));
        $this->as($customer)->postJson("/api/v1/cake-orders/{$id}/cancel")->assertOk()
            ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.advanceStatus', 'kept');
    }

    public function test_designs_gallery_and_admin_category_switch(): void
    {
        [$owner, $business, $category] = $this->shop();
        $design = $this->as($owner)->post('/api/v1/business/cakes/designs', [
            'name' => 'Unicorn dream', 'photo' => UploadedFile::fake()->image('u.jpg', 1500, 1500),
            'occasions' => ['birthday', 'kids'], 'forWhom' => ['girl'], 'extra' => 300, 'minWeight' => 1, 'style' => 'Full fondant',
        ], ['Accept' => 'application/json'])->assertCreated();
        // Cheapest flavour (500/kg) × 1 kg + full fondant 250 + design 300.
        $design->assertJsonPath('data.fromPrice', 1050);
        $this->getJson("/api/v1/businesses/{$business->slug}/cakes")->assertJsonPath('data.designs.0.name', 'Unicorn dream');

        $customer = User::factory()->create();
        $this->order($business, $customer, ['designId' => $design->json('data.id'), 'weight' => 0.5])->assertStatus(422)->assertJsonValidationErrors('weight');

        // Admin turns the module off for the category: gone for owner and customers.
        $admin = User::factory()->admin()->create();
        $this->as($admin)->patchJson("/api/v1/admin/categories/{$category->uuid}/visibility", ['custom_cakes' => false])->assertOk()
            ->assertJsonPath('data.customCakes', false);
        $this->getJson("/api/v1/businesses/{$business->slug}/cakes")->assertJsonPath('data.open', false);
        $this->as($owner)->getJson('/api/v1/business/cake-orders')->assertStatus(403);
        $this->as($owner)->getJson('/api/v1/business/profile')->assertJsonPath('data.customCakes.available', false);
    }
}
