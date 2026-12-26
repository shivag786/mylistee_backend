<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Notification;
use App\Models\Reward;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** "Your offer ends soon", three hours before, once. */
class OfferReminderTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string, mixed> $extra */
    private function offer(string $expires, array $extra = []): Reward
    {
        return Reward::factory()->create($extra + [
            'title' => 'Free coffee',
            'business_id' => Business::factory()->state(['name' => 'Demo Cafe', 'status' => 'active']),
            'won_at' => Carbon::parse($expires)->subDay(),
            'expires_at' => $expires,
        ]);
    }

    public function test_only_offers_ending_soon_are_told_and_only_once(): void
    {
        Carbon::setTestNow('2026-12-26 10:00:00'); // 3:30 pm in India
        $soon = $this->offer('2026-12-26 12:30:00');
        $this->offer('2026-12-26 14:00:00'); // four hours left
        $this->offer('2026-12-26 09:00:00'); // over
        $this->offer('2026-12-26 12:00:00', ['status' => 'redeemed']);
        $this->offer('2026-12-26 12:00:00', ['won_at' => '2026-12-26 09:30:00']); // just won
        $this->offer('2026-12-26 12:00:00', ['customer_id' => User::factory()->create(['is_demo' => true])->id]);

        $this->artisan('offers:remind')->expectsOutput('Told 1 customers.');
        $this->artisan('offers:remind')->expectsOutput('Told 0 customers.');

        $told = Notification::query()->sole();
        $this->assertSame($soon->customer_id, $told->user_id);
        $this->assertSame('Free coffee at Demo Cafe. Use it before 6:00 pm today.', $told->body);
    }

    public function test_nobody_is_told_at_night(): void
    {
        Carbon::setTestNow('2026-12-26 00:30:00'); // 6 am
        $this->offer('2026-12-26 03:20:00');

        $this->artisan('offers:remind')->expectsOutput('Told 0 customers.');
        Carbon::setTestNow('2026-12-26 02:35:00'); // 8:05 am
        $this->artisan('offers:remind')->expectsOutput('Told 1 customers.');
    }
}
