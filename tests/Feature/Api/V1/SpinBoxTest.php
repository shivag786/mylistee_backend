<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\Offer;
use App\Models\SpinBox;
use App\Models\User;
use App\Services\SettingService;
use App\Services\SpinnerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Spin without signing in; the prize waits in a locked box until a customer signs in. */
class SpinBoxTest extends TestCase
{
    use RefreshDatabase;

    private Business $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->atNoon();
        $this->shop = Business::factory()->create();
        Offer::factory()->count(2)->create(['business_id' => $this->shop->id]);
        $this->odds(100, 0, 0);
    }

    private function odds(int $prize, int $again, int $coins): void
    {
        config()->set('spin.odds', ['prize' => $prize, 'again' => $again, 'coins' => $coins]);
    }

    private function draw(?string $token = null)
    {
        return $this->postJson('/api/v1/spinner/draw', ['businessSlug' => $this->shop->slug, 'token' => $token]);
    }

    private function open(string $token, User $customer)
    {
        return $this->actingAs($customer)->postJson('/api/v1/spinner/open', ['businessSlug' => $this->shop->slug, 'token' => $token]);
    }

    public function test_a_guest_spins_and_the_box_opens_after_sign_in(): void
    {
        $res = $this->draw()->assertOk()->assertJsonPath('data.result', 'box');
        $this->assertSame(['result', 'token'], array_keys($res->json('data')), 'The answer must not say what is inside.');
        $token = $res->json('data.token');
        $this->postJson('/api/v1/spinner/open', ['businessSlug' => $this->shop->slug, 'token' => $token])->assertUnauthorized();
        // Asking again keeps the same box.
        $this->draw($token)->assertJsonPath('data.token', $token);

        $customer = User::factory()->create();
        $drawn = SpinBox::firstOrFail()->offer;
        $this->open($token, $customer)->assertOk()
            ->assertJsonPath('data.reward.title', $drawn->title)->assertJsonPath('data.coinsEarned', 0);
        $this->assertSame(0, $customer->coinBalance());

        $this->open($token, $customer)->assertJsonValidationErrors(['token']);
        $this->assertSame(1, $customer->rewards()->count());
    }

    public function test_one_box_a_day_for_a_customer(): void
    {
        $customer = User::factory()->create();
        [$a, $b] = [$this->draw()->json('data.token'), $this->draw()->json('data.token')];
        $this->open($a, $customer)->assertOk();
        $this->open($b, $customer)->assertJsonValidationErrors(['spin']);
        $this->draw()->assertJsonValidationErrors(['spin']);
    }

    public function test_the_shop_page_tells_how_many_really_opened_a_box(): void
    {
        config()->set('spin.show_opened_from', 2);
        $opened = fn () => $this->getJson("/api/v1/businesses/{$this->shop->slug}")->assertOk()->json('data.spin.opened');
        $box = fn (?int $customer, ?Carbon $at) => SpinBox::create([
            'token_hash' => SpinBox::hashOf((string) random_int(1, PHP_INT_MAX)), 'business_id' => $this->shop->id, 'kind' => SpinBox::COINS,
            'agains' => 0, 'customer_id' => $customer, 'opened_at' => $at, 'expires_at' => now()->addHour(),
        ]);
        [$a, $b, $c] = User::factory()->count(3)->create()->modelKeys();

        $box($a, now());
        $box(null, null); // not opened: not counted
        $box($b, now()->subDays(8)); // too long ago
        $this->assertNull($opened());

        $box($a, now()->subDays(2)); // the same person twice is one person
        $this->assertNull($opened());
        $box($b, now()->subDays(2));
        $this->assertSame(['people' => 2, 'period' => 'week'], $opened());

        $box($c, now());
        $this->assertSame(['people' => 2, 'period' => 'today'], $opened());

        app(SettingService::class)->set(['spinShowCounts' => false]);
        $this->assertNull($opened());
    }

    public function test_one_more_spin_ends_in_a_box(): void
    {
        $this->odds(1, 100000, 0);
        config()->set('spin.max_again', 2);
        $token = $this->draw()->assertJsonPath('data.result', 'again')->json('data.token');
        $this->draw($token)->assertJsonPath('data.result', 'again');
        $this->draw($token)->assertJsonPath('data.result', 'box');
    }

    public function test_a_coin_box_gives_coins_and_a_prize_when_coins_are_off(): void
    {
        $this->odds(1, 0, 100000);
        $customer = User::factory()->create();
        $this->open($this->draw()->json('data.token'), $customer)->assertOk()
            ->assertJsonPath('data.reward', null)->assertJsonPath('data.coinsEarned', 15);
        $this->assertSame(15, $customer->coinBalance());

        $token = null;
        $this->app['auth']->forgetGuards();
        $token = $this->draw()->json('data.token');
        config()->set('loyalty.enabled', false);
        $this->open($token, User::factory()->create())->assertOk()->assertJsonPath('data.coinsEarned', 0)->assertJsonStructure(['data' => ['reward' => ['code']]]);
    }

    public function test_old_boxes_and_boxes_of_another_shop_stay_shut(): void
    {
        $token = $this->draw()->json('data.token');
        $other = Business::factory()->create();
        $customer = User::factory()->create();
        $this->actingAs($customer)->postJson('/api/v1/spinner/open', ['businessSlug' => $other->slug, 'token' => $token])->assertJsonValidationErrors(['token']);
        $this->travel(61)->minutes();
        $this->open($token, $customer)->assertJsonValidationErrors(['token']);
    }

    public function test_prizes_and_spins_change_at_midnight_in_india(): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 18:00', 'UTC')); // 11:30 pm
        $shop = Business::factory()->create(['opening_time' => null, 'closing_time' => null]); // open all day
        Offer::factory()->count(2)->create(['business_id' => $shop->id, 'starts_at' => '2026-12-25', 'ends_at' => '2026-12-25']);
        $this->assertSame(0, $shop->offers()->live()->count());
        $this->travelTo(Carbon::parse('2026-12-24 19:00', 'UTC')); // 12:30 am
        $this->assertSame(2, $shop->offers()->live()->count());

        $this->shop = $shop;
        $this->open($this->draw()->json('data.token'), $customer = User::factory()->create())->assertOk();
        // It works 24 hours.
        $this->assertSame('2026-12-25 19:00:00', $customer->rewards()->first()->expires_at->format('Y-m-d H:i:s'));
        $this->travelTo(Carbon::parse('2026-12-25 18:29', 'UTC'));
        $this->assertSame(0, $shop->offers()->live()->count() - 2);
        $this->travelTo(Carbon::parse('2026-12-25 18:31', 'UTC'));
        $this->assertSame(0, $shop->offers()->live()->count());
        $this->assertFalse(app(SpinnerService::class)->hasSpunToday($customer, $shop));
    }
}
