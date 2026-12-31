<?php

namespace Tests\Feature\Api\V1;

use App\Enums\PromotionStatus;
use App\Models\Business;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\User;
use App\Services\PromotionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PromotionEngineTest extends TestCase
{
    use RefreshDatabase;

    private function ownerWithBusiness(): array
    {
        $owner = User::factory()->businessOwner()->create();
        $business = Business::factory()->create(['owner_id' => $owner->id]);

        return [$owner, $business];
    }

    private function actingAsToken(User $user): static
    {
        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    public function test_owner_creates_a_percentage_smart_offer_and_effective_price_reflects_it(): void
    {
        [$owner, $business] = $this->ownerWithBusiness();
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 200]);

        $this->actingAsToken($owner)
            ->postJson('/api/v1/business/promotions', [
                'promotion_type' => 'percentage',
                'name' => '25% off burger',
                'product_id' => $product->uuid,
                'value' => 25,
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'running')
            ->assertJsonPath('data.productName', $product->name)
            ->assertJsonPath('data.isActiveNow', true);

        // Product list now carries the discounted effective price.
        $this->actingAsToken($owner)
            ->getJson('/api/v1/business/products')
            ->assertOk()
            ->assertJsonPath('data.0.effectivePrice', 150)
            ->assertJsonPath('data.0.activeOffer.name', '25% off burger');
    }

    public function test_flat_discount_applies(): void
    {
        [$owner, $business] = $this->ownerWithBusiness();
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 200]);

        $this->actingAsToken($owner)->postJson('/api/v1/business/promotions', [
            'promotion_type' => 'flat',
            'name' => '₹40 off',
            'product_id' => $product->uuid,
            'value' => 40,
        ])->assertCreated();

        $this->assertSame(160.0, $product->fresh()->load('promotions')->effectivePrice());
    }

    public function test_happy_hour_only_applies_inside_the_daily_window(): void
    {
        [, $business] = $this->ownerWithBusiness();
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 100]);
        Promotion::factory()->create([
            'business_id' => $business->id,
            'product_id' => $product->id,
            'promotion_type' => 'happy_hour',
            'config' => ['discount_type' => 'percentage', 'value' => 50],
            'status' => PromotionStatus::Running,
            'daily_start_time' => '15:00',
            'daily_end_time' => '18:00',
        ]);

        Carbon::setTestNow(Carbon::parse('today 16:00'));
        $this->assertSame(50.0, $product->fresh()->load('promotions')->effectivePrice());

        Carbon::setTestNow(Carbon::parse('today 20:00'));
        $this->assertSame(100.0, $product->fresh()->load('promotions')->effectivePrice());

        Carbon::setTestNow();
    }

    public function test_bogo_does_not_change_unit_price(): void
    {
        [, $business] = $this->ownerWithBusiness();
        $product = Product::factory()->create(['business_id' => $business->id, 'selling_price' => 100]);
        Promotion::factory()->create([
            'business_id' => $business->id,
            'product_id' => $product->id,
            'promotion_type' => 'bogo',
            'config' => ['buy_qty' => 1, 'get_qty' => 1],
            'status' => PromotionStatus::Running,
        ]);

        $this->assertSame(100.0, $product->fresh()->load('promotions')->effectivePrice());
    }

    public function test_future_promotion_is_scheduled_then_tick_starts_it(): void
    {
        [$owner, $business] = $this->ownerWithBusiness();
        $product = Product::factory()->create(['business_id' => $business->id]);

        Carbon::setTestNow(Carbon::parse('2026-07-22 10:00'));
        $this->actingAsToken($owner)->postJson('/api/v1/business/promotions', [
            'promotion_type' => 'percentage',
            'name' => 'Later',
            'product_id' => $product->uuid,
            'value' => 10,
            'starts_at' => '2026-07-22 12:00:00',
        ])->assertCreated()->assertJsonPath('data.status', 'scheduled');

        // Before start — tick keeps it scheduled.
        app(PromotionService::class)->tick();
        $this->assertSame(PromotionStatus::Scheduled, Promotion::first()->status);

        // After start — tick promotes to running.
        Carbon::setTestNow(Carbon::parse('2026-07-22 12:30'));
        app(PromotionService::class)->tick();
        $this->assertSame(PromotionStatus::Running, Promotion::first()->status);

        Carbon::setTestNow();
    }

    public function test_tick_expires_finished_promotions(): void
    {
        [, $business] = $this->ownerWithBusiness();
        Promotion::factory()->create([
            'business_id' => $business->id,
            'status' => PromotionStatus::Running,
            'ends_at' => Carbon::now()->subHour(),
        ]);

        app(PromotionService::class)->tick();

        $this->assertSame(PromotionStatus::Expired, Promotion::first()->status);
    }

    public function test_owner_can_pause_and_resume(): void
    {
        [$owner, $business] = $this->ownerWithBusiness();
        $promotion = Promotion::factory()->create(['business_id' => $business->id, 'status' => PromotionStatus::Running]);

        $this->actingAsToken($owner)
            ->patchJson("/api/v1/business/promotions/{$promotion->uuid}/status", ['action' => 'pause'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paused');

        $this->actingAsToken($owner)
            ->patchJson("/api/v1/business/promotions/{$promotion->uuid}/status", ['action' => 'resume'])
            ->assertOk()
            ->assertJsonPath('data.status', 'running');
    }

    /** Momos: Half 100, Full 180. */
    private function momos(Business $business): Product
    {
        return Product::factory()->create([
            'business_id' => $business->id,
            'name' => 'Momos',
            'selling_price' => 100,
            'options' => ['variants' => [
                ['id' => 'h', 'name' => 'Half', 'price' => 100],
                ['id' => 'f', 'name' => 'Full', 'price' => 180],
            ]],
        ]);
    }

    /** @param  array<string, mixed>  $more */
    private function offer(Product $product, array $more = []): array
    {
        return ['promotion_type' => 'percentage', 'name' => 'Go big', 'product_id' => $product->uuid, 'value' => 10, ...$more];
    }

    public function test_an_offer_can_be_on_one_size_only(): void
    {
        [$owner, $business] = $this->ownerWithBusiness();
        $momos = $this->momos($business);

        $id = $this->actingAsToken($owner)->postJson('/api/v1/business/promotions', $this->offer($momos, ['variants' => ['f']]))
            ->assertCreated()
            ->assertJsonPath('data.variants', ['f'])
            ->assertJsonPath('data.sizeNames', ['Full'])
            ->assertJsonPath('data.productSizes.1', ['id' => 'f', 'label' => 'Full', 'price' => 180])
            ->json('data.id');

        // The menu: Full is cheaper, Half and the dish's own price are not.
        $this->getJson('/api/v1/business/products')->assertOk()
            ->assertJsonPath('data.0.effectivePrice', 100)
            ->assertJsonPath('data.0.activeOffer', null)
            ->assertJsonPath('data.0.promo.label', '10% OFF on Full')
            ->assertJsonPath('data.0.variants.0.effectivePrice', 100)
            ->assertJsonPath('data.0.variants.1.effectivePrice', 162);

        // The bill charges the same, and only Full counts as an offer sold.
        $this->postJson('/api/v1/business/orders', ['items' => [
            ['type' => 'product', 'id' => $momos->uuid, 'quantity' => 1, 'variant' => 'h'],
            ['type' => 'product', 'id' => $momos->uuid, 'quantity' => 1, 'variant' => 'f'],
        ]])->assertCreated()->assertJsonPath('data.subtotal', 262);
        $promotion = Promotion::where('uuid', $id)->firstOrFail();
        $this->assertDatabaseHas('order_items', ['name' => 'Momos (Half)', 'promotion_id' => null]);
        $this->assertDatabaseHas('order_items', ['name' => 'Momos (Full)', 'promotion_id' => $promotion->id]);
    }

    public function test_an_offer_for_a_size_goes_before_one_for_the_whole_dish(): void
    {
        [$owner, $business] = $this->ownerWithBusiness();
        $momos = $this->momos($business);
        $this->actingAsToken($owner)->postJson('/api/v1/business/promotions', $this->offer($momos))->assertCreated();
        $this->postJson('/api/v1/business/promotions', $this->offer($momos, ['value' => 50, 'variants' => ['f']]))->assertCreated();

        $momos = $momos->fresh();
        $this->assertSame([90.0, 90.0], [$momos->priceFor('h'), $momos->priceFor('f')]);
    }

    public function test_every_size_picked_is_the_whole_dish_and_wrong_sizes_are_refused(): void
    {
        [$owner, $business] = $this->ownerWithBusiness();
        $momos = $this->momos($business);
        $this->actingAsToken($owner)->postJson('/api/v1/business/promotions', $this->offer($momos, ['variants' => ['h', 'f']]))
            ->assertCreated()->assertJsonPath('data.variants', []);
        $this->postJson('/api/v1/business/promotions', $this->offer($momos, ['variants' => ['x']]))
            ->assertUnprocessable()->assertJsonValidationErrors('variants');
        // ₹150 off is fine on Full, not on Half.
        $flat = ['promotion_type' => 'flat', 'value' => 150];
        $this->postJson('/api/v1/business/promotions', $this->offer($momos, [...$flat, 'variants' => ['h']]))
            ->assertUnprocessable()->assertJsonValidationErrors('value');
        $this->postJson('/api/v1/business/promotions', $this->offer($momos, [...$flat, 'variants' => ['f']]))->assertCreated();
    }

    public function test_an_older_app_saving_the_offer_keeps_its_size_and_days(): void
    {
        [$owner, $business] = $this->ownerWithBusiness();
        $momos = $this->momos($business);
        $promotion = Promotion::factory()->create([
            'business_id' => $business->id, 'product_id' => $momos->id,
            'config' => ['discount_type' => 'percentage', 'value' => 20, 'variant_ids' => ['f'], 'days' => ['sat', 'sun']],
        ]);
        $url = "/api/v1/business/promotions/{$promotion->uuid}";

        $this->actingAsToken($owner)->putJson($url, $this->offer($momos))->assertOk()->assertJsonPath('data.variants', ['f']);
        $this->assertSame(['sat', 'sun'], $promotion->fresh()->config['days']);
        $this->putJson($url, $this->offer($momos, ['variants' => []]))->assertOk()->assertJsonPath('data.variants', []);

        // Moved to another dish: the old dish's sizes do not come along.
        $promotion->update(['config' => ['variant_ids' => ['f']] + $promotion->fresh()->config]);
        $tea = Product::factory()->create(['business_id' => $business->id, 'name' => 'Tea', 'selling_price' => 20]);
        $this->putJson($url, $this->offer($tea))->assertOk()
            ->assertJsonPath('data.productName', 'Tea')->assertJsonPath('data.variants', []);
    }

    public function test_an_offer_on_a_size_taken_off_the_menu_does_nothing(): void
    {
        [, $business] = $this->ownerWithBusiness();
        $momos = $this->momos($business);
        Promotion::factory()->create([
            'business_id' => $business->id, 'product_id' => $momos->id,
            'config' => ['discount_type' => 'percentage', 'value' => 20, 'variant_ids' => ['f']],
        ]);
        $momos->update(['options' => ['variants' => [['id' => 'h', 'name' => 'Half', 'price' => 100]]]]);

        $momos = $momos->fresh();
        $this->assertSame(100.0, $momos->priceFor('h'));
        $this->assertNull($momos->activeDisplayPromotion());
    }

    public function test_promotions_are_scoped_to_the_owning_business(): void
    {
        [, $businessA] = $this->ownerWithBusiness();
        [$ownerB] = $this->ownerWithBusiness();
        $promotion = Promotion::factory()->create(['business_id' => $businessA->id]);

        $this->actingAsToken($ownerB)
            ->deleteJson("/api/v1/business/promotions/{$promotion->uuid}")
            ->assertStatus(404);
    }
}
