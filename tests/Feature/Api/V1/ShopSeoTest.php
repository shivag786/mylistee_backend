<?php

namespace Tests\Feature\Api\V1;

use App\Enums\BusinessStatus;
use App\Models\Business;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShopSeoTest extends TestCase
{
    use RefreshDatabase;

    private function shop(array $with = []): Business
    {
        return Business::factory()->create($with + [
            'name' => 'Chai Point', 'slug' => 'chai-point', 'city' => 'jhansi', 'status' => BusinessStatus::Active,
            'opening_time' => '08:00', 'closing_time' => '22:30', 'orders_paused' => true, 'personal_link_enabled' => false,
        ]);
    }

    public function test_a_shop_is_described_by_what_it_has(): void
    {
        config(['app.name' => 'Listee', 'app.frontend_url' => 'https://listee.test']);
        $shop = $this->shop();
        Product::factory()->create(['business_id' => $shop->id, 'name' => 'Masala chai', 'selling_price' => 20, 'is_visible' => true]);
        Product::factory()->create(['business_id' => $shop->id, 'name' => 'Secret', 'is_visible' => false]);

        $seo = $this->getJson('/api/v1/businesses/chai-point/seo')->assertOk()
            ->assertJsonPath('data.title', 'Chai Point, Jhansi — menu, prices and timings | Listee')
            ->assertJsonPath('data.url', 'https://listee.test/b/chai-point')
            ->assertJsonPath('data.hours', ['opens' => '08:00', 'closes' => '22:30'])
            ->assertJsonCount(1, 'data.menu')->assertJsonPath('data.menu.0.name', 'Masala chai')
            ->assertJsonPath('data.jsonLd.openingHoursSpecification.opens', '08:00')
            ->assertJsonMissingPath('data.jsonLd.aggregateRating')
            ->json('data');
        $this->assertStringContainsString('Masala chai', $seo['description']);
        $this->assertStringContainsString('in Jhansi', $seo['description']);
        $this->assertStringNotContainsString('Secret', $seo['description']);
        $this->assertStringNotContainsString('order online', strtolower($seo['description']));

        // The page itself says the same.
        $this->getJson('/api/v1/businesses/chai-point?preview=1')->assertOk()
            ->assertJsonPath('data.seo.title', $seo['title'])->assertJsonPath('data.seo.description', $seo['description']);
    }

    public function test_a_shop_without_menu_or_hours_does_not_claim_them(): void
    {
        $shop = $this->shop(['opening_time' => null, 'closing_time' => null, 'city' => null, 'address' => 'Sadar Bazar', 'phone' => null]);

        $seo = $this->getJson('/api/v1/businesses/chai-point/seo')->assertOk()->assertJsonPath('data.hours', null)->assertJsonPath('data.moreShops', [])->json('data');
        $this->assertStringContainsString('see the address.', $seo['description']);
        $this->assertStringNotContainsString('menu', $seo['title'].$seo['description']);

        $shop->forceFill(['address' => null])->save();
        $this->getJson('/api/v1/businesses/chai-point?preview=1')->assertJsonPath('data.seo.title', 'Chai Point — shop page | '.config('app.name'));
    }

    public function test_only_a_few_dishes_are_named(): void
    {
        $shop = $this->shop();
        foreach (['Samosa', 'Kachori', 'Jalebi.', 'Lassi'] as $i => $name) {
            Product::factory()->create(['business_id' => $shop->id, 'name' => $name, 'position' => $i, 'is_visible' => true]);
        }

        $url = '/api/v1/businesses/chai-point?preview=1';
        $this->assertStringContainsString(' Samosa, Kachori, Jalebi and more.', $this->getJson($url)->json('data.seo.description'));
        $shop->products()->where('name', 'Lassi')->delete();
        $this->assertStringContainsString(' Samosa, Kachori and Jalebi.', $this->getJson($url)->json('data.seo.description'));
    }

    public function test_it_links_other_open_shops_of_the_city_unless_the_shop_keeps_to_itself(): void
    {
        $before = $this->shop(['name' => 'Before', 'slug' => 'before']);
        $shop = $this->shop();
        $this->shop(['name' => 'After', 'slug' => 'after']);
        $this->shop(['name' => 'Waiting', 'slug' => 'waiting', 'status' => BusinessStatus::Pending]);
        $this->shop(['name' => 'Far', 'slug' => 'far', 'city' => 'Indore']);

        $this->getJson('/api/v1/businesses/chai-point/seo')
            ->assertJsonPath('data.moreShops', [['name' => 'After', 'slug' => 'after'], ['name' => 'Before', 'slug' => $before->slug]]);

        $shop->forceFill(['personal_link_enabled' => true])->save();
        $this->getJson('/api/v1/businesses/chai-point?preview=1')->assertJsonPath('data.seo.moreShops', []);
    }

    public function test_a_shop_that_is_not_live_is_not_found(): void
    {
        $this->shop(['status' => BusinessStatus::Pending]);
        $this->getJson('/api/v1/businesses/chai-point/seo')->assertNotFound();
        $this->getJson('/api/v1/businesses/nobody/seo')->assertNotFound();
    }
}
