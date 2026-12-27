<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Models\Business;
use App\Models\Combo;
use App\Models\Coupon;
use App\Models\FeatureFlag;
use App\Models\Offer;
use App\Models\Product;
use App\Models\ShopRewardSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/** The home page: coupon tickets, city by city, the admin's featured shop and the WhatsApp number. */
class HomeCouponsTest extends TestCase
{
    use RefreshDatabase;

    private function coupon(Business $shop, string $code, array $extra = []): Coupon
    {
        return Coupon::create($extra + [
            'business_id' => $shop->id, 'kind' => Coupon::KIND_CODE, 'code' => $code, 'title' => $code,
            'discount_type' => 'flat', 'value' => 75, 'min_bill' => 500, 'active' => true, 'per_customer_limit' => 1,
        ]);
    }

    private function tickets(string $query = ''): Collection
    {
        return collect($this->getJson('/api/v1/home/coupons'.$query)->assertOk()->json('data'));
    }

    public function test_shows_shop_codes_and_never_a_customers_own(): void
    {
        $shop = Business::factory()->create();
        $this->coupon($shop, 'SAVE75');
        $this->coupon($shop, 'MINE', ['customer_id' => User::factory()->create()->id]);
        $this->coupon($shop, 'PHONE', ['phone' => '9876543210']);
        $this->coupon($shop, 'OLD', ['expires_at' => now()->subDay()]);
        $this->coupon(Business::factory()->create(['status' => 'suspended']), 'HIDDEN');

        $tickets = $this->tickets();

        $this->assertSame(['SAVE75'], $tickets->pluck('code')->all());
        $this->assertSame('₹75 off', $tickets[0]['label']);
        $this->assertEquals(500, $tickets[0]['minBill']);
        $this->assertSame($shop->slug, $tickets[0]['business']['slug']);
        $this->assertArrayNotHasKey('score', $tickets[0]);
    }

    public function test_two_tickets_a_shop_with_codes_first(): void
    {
        $shop = Business::factory()->create();
        ShopRewardSetting::create(['business_id' => $shop->id, 'loyalty' => ['steps' => [['at' => 2, 'type' => 'flat', 'value' => 200, 'min_bill' => 1560]], 'repeat' => true]]);
        Offer::factory()->count(3)->create(['business_id' => $shop->id]);
        $this->coupon($shop, 'SAVE75');

        $tickets = $this->tickets();

        $this->assertSame(['code', 'loyalty'], $tickets->pluck('kind')->all());
        $this->assertSame(2, $tickets[1]['atOrder']);
        $this->assertSame('₹200 off', $tickets[1]['label']);
    }

    public function test_an_open_wheel_is_a_ticket_and_rewards_off_hides_the_rest(): void
    {
        // Midday in India: the wheel keeps the shop's hours, so an evening run would find it closed.
        $this->travelTo(now('Asia/Kolkata')->setTime(12, 0));
        $shop = Business::factory()->create();
        Offer::factory()->count(3)->create(['business_id' => $shop->id]);
        $this->coupon($shop, 'SAVE75');
        FeatureFlag::updateOrCreate(['key' => 'owner_rewards'], ['name' => 'Rewards', 'enabled' => false]);

        $this->assertSame(['spin'], $this->tickets()->pluck('kind')->all());
    }

    public function test_feeds_keep_to_one_city(): void
    {
        foreach (['Jhansi', 'Indore'] as $city) {
            $shop = Business::factory()->create(['city' => $city]);
            $this->coupon($shop, strtoupper($city));
            Product::factory()->create(['business_id' => $shop->id, 'image_path' => 'products/x.jpg', 'name' => "{$city} cake"]);
            Combo::create(['business_id' => $shop->id, 'name' => "{$city} combo", 'combo_price' => 100, 'is_visible' => true]);
        }

        $this->assertSame(['INDORE'], $this->tickets('?city=Indore')->pluck('code')->all());
        $this->assertSame(['Indore cake'], collect($this->getJson('/api/v1/home/spotlight?city=Indore')->json('data.hero'))->pluck('name')->all());
        $this->assertSame(['Indore combo'], collect($this->getJson('/api/v1/combos?city=Indore')->json('data'))->pluck('name')->all());
        $this->assertCount(2, $this->getJson('/api/v1/combos')->json('data'));
    }

    public function test_cravings_are_dishes_shops_here_sell_most_shops_first(): void
    {
        [$a, $b] = [Business::factory()->create(['city' => 'Jhansi']), Business::factory()->create(['city' => 'Jhansi'])];
        $dish = fn (Business $shop, string $name, array $extra = []) => Product::factory()->create($extra + ['business_id' => $shop->id, 'name' => $name, 'image_path' => 'products/'.md5($shop->id.$name).'.jpg']);
        $dish($a, 'Fruit cake');
        $dish($a, 'Paneer momos');
        $plain = $dish($b, 'Momos');
        $dish($b, 'Pizza', ['image_path' => null]);
        $dish($b, 'Dosa', ['is_visible' => false]);
        $dish(Business::factory()->create(['city' => 'Indore']), 'Samosa');

        $cravings = collect($this->getJson('/api/v1/home/cravings?city=Jhansi')->assertOk()->json('data'));

        $this->assertSame(['momo', 'cake', 'paneer'], $cravings->pluck('word')->all());
        $this->assertSame(2, $cravings[0]['shops']);
        $this->assertStringEndsWith($plain->image_path, $cravings[0]['imageUrl']);
    }

    public function test_search_finds_shops_by_area(): void
    {
        $shop = Business::factory()->create(['address' => 'Near the bridge, Sipri Bazar']);
        Business::factory()->create(['address' => 'Civil Lines']);

        $this->assertSame([$shop->slug], collect($this->getJson('/api/v1/businesses?search=sipri')->json('data'))->pluck('slug')->all());
    }

    public function test_featured_shops_can_be_asked_for(): void
    {
        $star = Business::factory()->create(['featured' => true]);
        Business::factory()->create(['featured' => false]);

        $this->assertSame([$star->slug], collect($this->getJson('/api/v1/businesses?featured=1')->json('data'))->pluck('slug')->all());
    }

    public function test_admin_sets_the_whatsapp_number_and_blank_uses_the_phone(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->withToken($admin->createToken('api')->plainTextToken);

        $this->putJson('/api/v1/admin/settings', ['supportPhone' => '9000000001'])->assertOk();
        $this->getJson('/api/v1/config')->assertJsonPath('data.support.whatsapp', '9000000001');

        $this->putJson('/api/v1/admin/settings', ['supportWhatsapp' => '+91 90000 00002'])->assertOk();
        $this->getJson('/api/v1/config')
            ->assertJsonPath('data.support.whatsapp', '+91 90000 00002')
            ->assertJsonPath('data.support.phone', '9000000001');

        $this->putJson('/api/v1/admin/settings', ['supportWhatsapp' => 'call me'])->assertStatus(422);
    }
}
