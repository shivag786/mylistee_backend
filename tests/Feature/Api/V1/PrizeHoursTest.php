<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\Offer;
use App\Models\Product;
use App\Models\Reward;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Prizes by the hour and with a daily count, the wheel in the shop's hours, exact start and end times. */
class PrizeHoursTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Business $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
        $this->owner = User::factory()->businessOwner()->create();
        $this->shop = Business::factory()->create(['owner_id' => $this->owner->id, 'opening_time' => '09:00', 'closing_time' => '21:00']);
        config()->set('spin.odds', ['prize' => 100, 'again' => 0, 'coins' => 0]);
        config()->set('games.shops', ['*']);
        $this->at('12:00');
    }

    private function at(string $time, string $day = '2027-01-05'): void
    {
        $this->travelTo(Carbon::parse("{$day} {$time}", 'Asia/Kolkata'));
    }

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    private function guest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->flushHeaders();
    }

    private function prize(string $title, array $extra = []): TestResponse
    {
        return $this->as($this->owner)->postJson('/api/v1/business/offers', $extra + ['title' => $title, 'type' => 'flat', 'startsAt' => '2027-01-05', 'endsAt' => '2027-01-08']);
    }

    /** @return array<string, mixed> */
    private function page(string $key): array
    {
        return $this->guest()->getJson("/api/v1/businesses/{$this->shop->slug}")->assertOk()->json("data.{$key}");
    }

    private function moment(?string $iso): ?string
    {
        return $iso === null ? null : Carbon::parse($iso)->setTimezone('Asia/Kolkata')->format('d H:i');
    }

    private function draw(?User $as = null, ?string $token = null): TestResponse
    {
        return ($as ? $this->as($as) : $this->guest())->postJson('/api/v1/spinner/draw', ['businessSlug' => $this->shop->slug, 'token' => $token]);
    }

    private function win(?User $as = null): TestResponse
    {
        $token = $this->draw()->assertOk()->json('data.token');

        return $this->as($as ?? User::factory()->create())->postJson('/api/v1/spinner/open', ['businessSlug' => $this->shop->slug, 'token' => $token]);
    }

    public function test_the_wheel_opens_and_closes_with_the_shop(): void
    {
        $this->prize('Free tea')->assertCreated();
        $this->prize('Free momo')->assertCreated();
        $spin = $this->page('spin');
        $this->assertSame([true, '05 21:00', null], [$spin['available'], $this->moment($spin['endsAt']), $spin['opensAt']]);
        $token = $this->draw()->assertOk()->json('data.token');

        $this->at('21:00');
        $spin = $this->page('spin');
        $this->assertSame([false, '06 09:00'], [$spin['available'], $this->moment($spin['opensAt'])]);
        $this->assertTrue($this->guest()->getJson("/api/v1/businesses/{$this->shop->slug}")->json('data.gameZone'));
        $this->draw()->assertJsonValidationErrors(['business']);
        $this->as(User::factory()->create())->postJson('/api/v1/spinner/spin', ['businessSlug' => $this->shop->slug])->assertJsonValidationErrors(['business']);
        // Turned while it was open: the box still opens.
        $this->travel(-20)->minutes();
        $token = $this->draw()->json('data.token');
        $this->travel(30)->minutes();
        $this->as(User::factory()->create())->postJson('/api/v1/spinner/open', ['businessSlug' => $this->shop->slug, 'token' => $token])->assertOk();

        $this->as($this->owner)->getJson('/api/v1/business/grow')->assertOk()->assertJsonPath('data.spin.running', true)->assertJsonPath('data.spin.openNow', false)
            ->assertJsonPath('data.spin.hours', ['from' => '09:00', 'to' => '21:00']);

        // The last evening: no next opening.
        $this->at('21:30', '2027-01-08');
        $this->assertSame([false, null], [$this->page('spin')['available'], $this->page('spin')['opensAt']]);

        // Shut for a while: from the reopening, and then its hours.
        $this->at('12:00');
        $this->shop->forceFill(['closed_until' => Carbon::parse('2027-01-06 23:00', 'Asia/Kolkata')->utc()])->save();
        $this->assertSame('07 09:00', $this->moment($this->page('spin')['opensAt']));

        // Without hours it is open all day.
        $this->shop->forceFill(['closed_until' => null, 'opening_time' => null, 'closing_time' => null])->save();
        $this->at('23:30');
        $this->assertTrue($this->page('spin')['available']);
    }

    public function test_a_wheel_prize_comes_only_in_its_hours(): void
    {
        $this->prize('Free tea', ['dailyFrom' => '16:00'])->assertJsonValidationErrors(['dailyTo']);
        $this->prize('Free tea', ['dailyFrom' => '16:00', 'dailyTo' => '18:00'])->assertCreated()->assertJsonPath('data.dailyFrom', '16:00');
        $this->prize('Free momo', ['dailyFrom' => '17:00', 'dailyTo' => '19:00'])->assertCreated();
        $spin = $this->page('spin');
        $this->assertSame([false, '05 16:00'], [$spin['available'], $this->moment($spin['opensAt'])]);
        $this->draw()->assertJsonValidationErrors(['business']);

        $this->at('16:30');
        $this->assertSame('05 18:00', $this->moment($this->page('spin')['endsAt']));
        for ($i = 0; $i < 4; $i++) {
            $this->win()->assertOk()->assertJsonPath('data.reward.title', 'Free tea');
        }
        $this->at('19:00');
        $this->assertSame('06 16:00', $this->moment($this->page('spin')['opensAt']));
    }

    public function test_only_so_many_a_day_and_customers_see_how_many_are_left(): void
    {
        config()->set('spin.daily_counts', true);
        $this->prize('Free tea', ['perDay' => 2])->assertCreated()->assertJsonPath('data.perDay', 2);
        $this->prize('Free momo', ['perDay' => 1])->assertCreated();
        $this->assertSame(['count' => 3, 'all' => true], $this->page('spin')['left']);

        // Shown to a shop: not taken from the count.
        $demo = User::factory()->create();
        $demo->forceFill(['is_demo' => true])->save();
        $this->win($demo)->assertOk();
        $this->assertSame(3, $this->page('spin')['left']['count']);

        $late = $this->draw()->json('data.token');
        for ($i = 0; $i < 3; $i++) {
            $this->win()->assertOk();
        }
        $this->assertSame(['Free momo' => 1, 'Free tea' => 2], Reward::query()->where('customer_id', '!=', $demo->id)->pluck('title')->countBy()->sortKeys()->all());
        $spin = $this->page('spin');
        $this->assertSame([false, '06 09:00'], [$spin['available'], $this->moment($spin['opensAt'])]);
        $this->draw()->assertJsonValidationErrors(['business']);
        // A box from before: coins where the shop has them, or an honest answer.
        config()->set('loyalty.enabled', false);
        $this->as(User::factory()->create())->postJson('/api/v1/spinner/open', ['businessSlug' => $this->shop->slug, 'token' => $late])->assertJsonValidationErrors(['business']);

        $this->at('10:00', '2027-01-06');
        $this->assertSame(3, $this->page('spin')['left']['count']);
        // One without a count: the number is no longer all there is.
        $this->prize('Free coffee')->assertCreated();
        $this->assertFalse($this->page('spin')['left']['all']);

        // Switched off: saved counts are neither shown nor used.
        config()->set('spin.daily_counts', false);
        $this->assertNull($this->page('spin')['left']);
        for ($i = 0; $i < 5; $i++) {
            $this->win()->assertOk();
        }
        $this->assertTrue($this->page('spin')['available']);
    }

    public function test_once_on_it_runs_every_day_but_the_day_off(): void
    {
        $always = ['startsAt' => null, 'endsAt' => null, 'always' => true];
        $id = $this->prize('Free tea', $always)->assertCreated()->assertJsonPath('data.endsAt', null)->assertJsonPath('data.isLive', true)->json('data.id');
        // One with an end: one tap keeps it too. The day's end still shows on the clock.
        $this->prize('Free momo')->assertCreated();
        $this->assertSame('05 21:00', $this->moment($this->page('spin')['endsAt']));
        $this->as($this->owner)->postJson('/api/v1/business/games/spin/keep')->assertOk()->assertJsonPath('data.endsAt', null);
        $this->as($this->owner)->putJson("/api/v1/business/offers/{$id}", ['title' => 'Free chai'])->assertOk()->assertJsonPath('data.endsAt', null);

        $dish = Product::factory()->create(['business_id' => $this->shop->id, 'mrp' => null, 'selling_price' => 80]);
        $this->as($this->owner)->postJson('/api/v1/business/games/burger/start', ['always' => true, 'show' => 1, 'prizes' => [['kind' => 'product', 'price' => 50, 'items' => [['productId' => $dish->uuid]]]]])
            ->assertOk()->assertJsonPath('data.run.endsAt', null)->assertJsonPath('data.times.closesAt', fn (string $at) => $this->moment($at) === '05 21:00');

        // A year later, a Wednesday: open, then shut with the clock to the morning.
        $this->at('12:00', '2028-01-05');
        $this->assertTrue($this->page('spin')['available']);
        $this->assertSame([null, '05 21:00'], [$this->page('games')[0]['nextAt'], $this->moment($this->page('games')[0]['endsAt'])]);
        $this->at('22:00', '2028-01-05');
        $this->assertSame(['06 09:00', '06 09:00'], [$this->moment($this->page('spin')['opensAt']), $this->moment($this->page('games')[0]['nextAt'])]);
        $this->guest()->postJson('/api/v1/games/start', ['businessSlug' => $this->shop->slug, 'game' => 'burger'])->assertJsonValidationErrors(['game']);

        // Thursday off: Friday morning, for the wheel and the games.
        $off = fn (?int $day) => $this->as($this->owner)->postJson('/api/v1/business/games/off-day', ['day' => $day]);
        $off(8)->assertJsonValidationErrors(['day']);
        $off(4)->assertOk()->assertJsonPath('data.offDay', 4);
        $this->assertSame(['07 09:00', '07 09:00'], [$this->moment($this->page('spin')['opensAt']), $this->moment($this->page('games')[0]['nextAt'])]);
        $this->at('12:00', '2028-01-06');
        $this->draw()->assertJsonValidationErrors(['business']);
        // Open past midnight: Wednesday's night goes on, Thursday's does not.
        $this->shop->refresh()->forceFill(['opening_time' => '18:00', 'closing_time' => '02:00'])->save();
        $this->at('01:00', '2028-01-06');
        $this->assertTrue($this->page('spin')['available']);
        $this->at('01:00', '2028-01-07');
        $this->assertSame('07 18:00', $this->moment($this->page('spin')['opensAt']));
        // Without hours: from midnight to midnight.
        $this->shop->forceFill(['opening_time' => null, 'closing_time' => null])->save();
        $this->at('23:00', '2028-01-05');
        $this->assertSame('06 00:00', $this->moment($this->page('spin')['endsAt']));
        $this->at('10:00', '2028-01-06');
        $this->assertSame('07 00:00', $this->moment($this->page('spin')['opensAt']));
        $off(null)->assertOk()->assertJsonPath('data.openNow', true)->assertJsonPath('data.closesAt', null);
        $this->assertNull($this->page('spin')['endsAt']);
    }

    /** As the panel sends it: a form, not JSON. */
    public function test_a_prize_is_made_and_changed_from_a_form(): void
    {
        foreach (['true', '1'] as $i => $yes) {
            $id = $this->as($this->owner)->post('/api/v1/business/offers', ['title' => "Free tea {$i}", 'type' => 'free_item', 'always' => $yes, 'dailyFrom' => '', 'dailyTo' => ''], ['Accept' => 'application/json'])
                ->assertCreated()->assertJsonPath('data.endsAt', null)->json('data.id');
            $this->as($this->owner)->post("/api/v1/business/offers/{$id}", ['_method' => 'PUT', 'title' => "Free chai {$i}", 'always' => $yes], ['Accept' => 'application/json'])
                ->assertOk()->assertJsonPath('data.title', "Free chai {$i}");
        }
    }

    public function test_a_refusal_says_what_is_wrong_in_plain_words(): void
    {
        $this->prize('')->assertUnprocessable()->assertJsonPath('message', 'Please fill in the name.');
        $this->prize('Free tea', ['dailyFrom' => '16:00'])->assertUnprocessable()->assertJsonPath('message', 'Please fill in the "to" time too.');
        $this->as($this->owner)->postJson('/api/v1/business/games/off-day', ['day' => 9])->assertUnprocessable()->assertJsonPath('message', 'The day off must be from 1 to 7.');
    }

    public function test_the_wheel_runs_between_exact_times(): void
    {
        $iso = fn (string $at) => Carbon::parse($at, 'Asia/Kolkata')->utc()->toIso8601String();
        $exact = ['startsAt' => null, 'endsAt' => null, 'liveFrom' => $iso('2027-01-05 15:00'), 'liveUntil' => $iso('2027-01-06 17:30')];
        $this->prize('Free tea', ['liveUntil' => $iso('2027-01-05 14:00')] + $exact)->assertJsonValidationErrors(['liveUntil']);
        $id = $this->prize('Free tea', $exact)->assertCreated()->assertJsonPath('data.startsAt', '2027-01-05')->assertJsonPath('data.endsAt', '2027-01-06')
            ->assertJsonPath('data.status', 'scheduled')->json('data.id');
        $this->prize('Free momo', $exact)->assertCreated();
        $this->assertFalse($this->page('spin')['available']);
        $this->as($this->owner)->getJson('/api/v1/business/grow')->assertJsonCount(2, 'data.spin.upcoming')
            ->assertJsonPath('data.spin.upcoming.0.begins', fn (string $at) => $this->moment($at) === '05 15:00');

        $this->at('15:00');
        $this->assertTrue($this->page('spin')['available']);
        $this->at('10:00', '2027-01-06');
        $this->assertSame('06 17:30', $this->moment($this->page('spin')['endsAt']));
        $this->at('17:30', '2027-01-06');
        $this->assertFalse($this->page('spin')['available']);
        $this->as($this->owner)->getJson('/api/v1/business/grow')->assertJsonPath('data.spin.again', ['Free momo', 'Free tea']);

        // Changed by its days (the app): the exact times stay for the same day and go for another.
        $this->as($this->owner)->putJson("/api/v1/business/offers/{$id}", ['title' => 'Free chai', 'startsAt' => '2027-01-05', 'endsAt' => '2027-01-06', 'perDay' => null])->assertOk()
            ->assertJsonPath('data.liveUntil', fn (?string $at) => $this->moment($at) === '06 17:30');
        $this->as($this->owner)->putJson("/api/v1/business/offers/{$id}", ['startsAt' => '2027-01-06', 'endsAt' => '2027-01-07'])->assertOk()
            ->assertJsonPath('data.liveUntil', null)->assertJsonPath('data.isLive', true);
    }

    public function test_better_luck_is_off_until_the_shop_switches_it_on(): void
    {
        Offer::factory()->count(2)->create(['business_id' => $this->shop->id]);
        config()->set('spin.better_luck', ['rarely' => 1000000, 'sometimes' => 2000000]);
        $this->draw()->assertJsonPath('data.result', 'box');
        $set = fn (string $level) => $this->as($this->owner)->postJson('/api/v1/business/grow/better-luck', ['level' => $level]);
        $this->as($this->owner)->getJson('/api/v1/business/grow')->assertJsonPath('data.spin.betterLuck', 'off')->assertJsonPath('data.spin.betterLuckChoices', ['off', 'rarely', 'sometimes']);
        $set('always')->assertJsonValidationErrors(['level']);
        $this->assertFalse($this->page('spin')['luck']);
        $set('rarely')->assertOk()->assertJsonPath('data.spin.betterLuck', 'rarely');
        $this->assertTrue($this->page('spin')['luck']);

        $token = $this->draw()->assertJsonPath('data.result', 'luck')->json('data.token');
        $this->draw(null, $token)->assertJsonPath('data.result', 'luck'); // the same turn stays the same
        $customer = User::factory()->create();
        $this->as($customer)->postJson('/api/v1/spinner/open', ['businessSlug' => $this->shop->slug, 'token' => $token])->assertJsonValidationErrors(['token']);
        // Signed in, it is the day's spin.
        $this->draw($customer)->assertJsonPath('data.result', 'luck');
        $this->draw($customer)->assertJsonValidationErrors(['spin']);
        $this->assertSame(0, $customer->rewards()->count());

        // Never after "1 more spin".
        config()->set('spin.odds.again', 1000000000);
        $token = $this->draw()->assertJsonPath('data.result', 'again')->json('data.token');
        $this->draw(null, $token)->assertJsonPath('data.result', 'box');
        $set('off')->assertOk()->assertJsonPath('data.spin.betterLuck', 'off');
    }

    public function test_game_prizes_by_the_hour_with_a_count_and_exact_times(): void
    {
        config()->set('spin.daily_counts', true);
        $dish = Product::factory()->create(['business_id' => $this->shop->id, 'name' => 'Momo', 'mrp' => null, 'selling_price' => 80]);
        $prize = fn (int $price, array $more) => $more + ['kind' => 'product', 'price' => $price, 'items' => [['productId' => $dish->uuid]]];
        $iso = fn (string $at) => Carbon::parse($at, 'Asia/Kolkata')->utc()->toIso8601String();
        $start = fn (array $data, string $game = 'burger') => $this->as($this->owner)->postJson("/api/v1/business/games/{$game}/start", $data + ['show' => 2]);

        $start(['prizes' => [$prize(50, [])], 'show' => 1])->assertJsonValidationErrors(['hours']);
        $start(['prizes' => [$prize(50, [])], 'show' => 1, 'endsAt' => $iso('2027-06-05 12:00')])->assertJsonValidationErrors(['endsAt']);
        $start(['prizes' => [$prize(50, ['from' => '16:00'])], 'show' => 1, 'hours' => 24])->assertJsonValidationErrors(['prizes.0.to']);
        // Prizes only on the way: at 5 layers all through the evening, one a day.
        $start(['prizes' => [$prize(50, ['at' => 5, 'from' => '16:00', 'to' => '20:00', 'perDay' => 1])], 'startsAt' => $iso('2027-01-05 14:00'), 'endsAt' => $iso('2027-01-07 18:00')])
            ->assertOk()->assertJsonPath('data.running', false)->assertJsonPath('data.run.prizes.0.from', '16:00')
            ->assertJsonPath('data.run.startsAt', fn (string $at) => $this->moment($at) === '05 14:00');
        $start(['prizes' => [$prize(50, [])], 'show' => 1, 'hours' => 24])->assertJsonValidationErrors(['game']);
        $this->assertSame([], $this->page('games'));

        $this->at('15:00');
        $game = $this->page('games')[0];
        $this->assertSame(['05 16:00', 0, 0], [$this->moment($game['nextAt']), $game['prizes'], $game['safe'][0]['coins'] > 0 ? 0 : 1]);
        $this->guest()->postJson('/api/v1/games/start', ['businessSlug' => $this->shop->slug, 'game' => 'burger'])->assertJsonValidationErrors(['game']);

        $this->at('16:00');
        $game = $this->page('games')[0];
        $this->assertSame([null, '05 20:00', 1, 'Momo'], [$game['nextAt'], $this->moment($game['endsAt']), $game['left']['count'], $game['safe'][0]['prize']['name']]);
        $tokens = [];
        foreach ([10, 7] as $layers) { // finishing wins it too, as there is no bigger one
            $token = $this->guest()->postJson('/api/v1/games/start', ['businessSlug' => $this->shop->slug, 'game' => 'burger'])->json('data.token');
            $this->travel(20)->seconds();
            $end = $this->as(User::factory()->create())->postJson('/api/v1/games/finish', ['token' => $token, 'layers' => $layers])->assertOk()->json('data');
            $this->assertSame([1, 1], [count($end['prizes']), $end['prizes'][0]['left']]);
            $tokens[] = [$token, $end['prizes'][0]['id']];
        }
        $claim = fn (array $t) => $this->as(User::factory()->create())->postJson('/api/v1/games/claim', ['token' => $t[0], 'prizeId' => $t[1]]);
        $claim($tokens[0])->assertOk();
        $claim($tokens[1])->assertJsonValidationErrors(['prizeId']);
        $this->assertSame('06 16:00', $this->moment($this->page('games')[0]['nextAt']));
        // The last window is past the end of the run: gone.
        $this->at('20:30', '2027-01-06');
        $this->assertSame('07 16:00', $this->moment($this->page('games')[0]['nextAt']));
        $this->at('17:59', '2027-01-07');
        $this->assertSame('07 18:00', $this->moment($this->page('games')[0]['endsAt']));

        // A cake has two layers on the way: the highest one passed counts.
        $start(['prizes' => [$prize(60, ['at' => 5]), $prize(40, ['at' => 10])], 'hours' => 720], 'cake')->assertOk()->assertJsonPath('data.choices.layers', [5, 10]);
        $token = $this->guest()->postJson('/api/v1/games/start', ['businessSlug' => $this->shop->slug, 'game' => 'cake'])->json('data.token');
        $this->travel(60)->seconds();
        $this->as(User::factory()->create())->postJson('/api/v1/games/finish', ['token' => $token, 'layers' => 11])->assertJsonPath('data.prizes.0.price', 40)->assertJsonCount(1, 'data.prizes');
    }
}
