<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\Offer;
use App\Models\Product;
use App\Models\User;
use App\Services\PrizeTerms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What a prize is worth, and till when it works. */
class PrizeTermsTest extends TestCase
{
    use RefreshDatabase;

    private function shop(?string $open = '09:00', ?string $close = '19:00'): Business
    {
        $shop = Business::factory()->create(['opening_time' => $open, 'closing_time' => $close]);
        foreach (['Momo' => 160, 'Tea' => 20] as $name => $price) {
            Product::factory()->create(['business_id' => $shop->id, 'name' => $name, 'selling_price' => $price, 'options' => null]);
        }

        return $shop;
    }

    /** @return array<string, array{string, array{float, float}|null}> */
    public static function titles(): array
    {
        return [
            'rupees off a dish' => ['₹20 off momo', [160.0, 140.0]],
            'percent off a dish' => ['10% off momo', [160.0, 144.0]],
            'percent in whole rupees' => ['7% off Tea', [20.0, 19.0]],
            'a small percent still takes a rupee off' => ['1% off Tea', [20.0, 19.0]],
            'a combo for the winner' => ['Momo + 2× Tea for ₹150', [200.0, 150.0]],
            'something free with a dish' => ['Free Tea with Momo', [20.0, 0.0]],
            'something free' => ['Free tea', [20.0, 0.0]],
            'off the bill' => ['10% off next bill', null],
            'off a big bill' => ['10% off your bill on bills over ₹299', null],
            'rupees off the bill' => ['₹20 off next bill', null],
            'a dish that left the menu' => ['₹20 off pizza', null],
            'no saving' => ['Momo + Tea for ₹500', null],
        ];
    }

    #[DataProvider('titles')]
    public function test_the_value_comes_from_the_menu(string $title, ?array $prices): void
    {
        $shop = $this->shop();
        $value = app(PrizeTerms::class)->value($shop, Offer::factory()->create(['business_id' => $shop->id, 'title' => $title]));

        $this->assertSame($prices, $value === null ? null : array_values($value));
    }

    private function until(Business $shop, string $now): string
    {
        $this->travelTo(Carbon::parse($now, 'Asia/Kolkata'));

        return app(PrizeTerms::class)->until($shop, Carbon::today('Asia/Kolkata'))->setTimezone('Asia/Kolkata')->format('Y-m-d H:i:s');
    }

    public function test_a_games_prize_works_till_the_shop_closes(): void
    {
        $day = $this->shop();
        $this->assertSame('2026-12-28 19:00:00', $this->until($day, '2026-12-28 13:00'));
        // About to close, or closed: till the next closing.
        $this->assertSame('2026-12-29 19:00:00', $this->until($day, '2026-12-28 18:30'));
        $this->assertSame('2026-12-29 19:00:00', $this->until($day, '2026-12-28 21:00'));
        $this->assertSame('2026-12-28 23:59:59', $this->until($this->shop(null, null), '2026-12-28 13:00'));
        $this->assertSame('2026-12-29 02:00:00', $this->until($this->shop('18:00', '02:00'), '2026-12-28 20:00'));

        $this->travelTo(Carbon::parse('2026-12-28 13:00', 'Asia/Kolkata'));
        $day->forceFill(['closed_until' => Carbon::parse('2026-12-30 10:00', 'Asia/Kolkata')->utc()])->save();
        $this->assertSame('2026-12-30 19:00:00', $this->until($day->fresh(), '2026-12-28 13:00'));
    }

    public function test_a_wheel_prize_works_24_hours_and_waits_for_a_shop_shut_for_a_while(): void
    {
        $until = fn (Business $shop) => app(PrizeTerms::class)->spinUntil($shop)->setTimezone('Asia/Kolkata')->format('Y-m-d H:i:s');
        $shop = $this->shop();
        $this->travelTo(Carbon::parse('2026-12-28 18:30', 'Asia/Kolkata'));
        $this->assertSame('2026-12-29 18:30:00', $until($shop));

        $shop->forceFill(['closed_until' => Carbon::parse('2026-12-30 10:00', 'Asia/Kolkata')->utc()])->save();
        $this->assertSame('2026-12-31 10:00:00', $until($shop->fresh()));
    }

    public function test_the_winner_and_the_shop_see_the_prices_and_the_end(): void
    {
        $this->travelTo(Carbon::parse('2026-12-28 13:00', 'Asia/Kolkata'));
        $shop = $this->shop();
        Offer::factory()->count(2)->create(['business_id' => $shop->id, 'title' => '₹20 off Momo', 'starts_at' => '2026-12-28', 'ends_at' => '2026-12-28']);
        $this->getJson("/api/v1/businesses/{$shop->slug}")->assertOk()
            ->assertJsonPath('data.spin.endsAt', fn (string $at) => Carbon::parse($at)->equalTo(Carbon::parse('2026-12-28 19:00', 'Asia/Kolkata'))); // the shop's closing

        config()->set('spin.odds', ['prize' => 100, 'again' => 0, 'coins' => 0]);
        $token = $this->postJson('/api/v1/spinner/draw', ['businessSlug' => $shop->slug])->json('data.token');
        $this->actingAs(User::factory()->create())->postJson('/api/v1/spinner/open', ['businessSlug' => $shop->slug, 'token' => $token])->assertOk()
            ->assertJsonPath('data.reward.normalPrice', 160)->assertJsonPath('data.reward.payPrice', 140)->assertJsonPath('data.reward.source', 'spin')
            ->assertJsonPath('data.reward.expiresAt', fn (string $at) => Carbon::parse($at)->equalTo(Carbon::parse('2026-12-29 13:00', 'Asia/Kolkata')));

        $this->actingAs($shop->owner)->getJson('/api/v1/business/grow')->assertOk()
            ->assertJsonPath('data.spin.prizeUntil', fn (string $at) => Carbon::parse($at)->equalTo(Carbon::parse('2026-12-29 13:00', 'Asia/Kolkata')));
    }
}
