<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Business;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Owner PIN reset, saved keys encrypted, and sign-ins that end when left unused. */
class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function as(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('api')->plainTextToken);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    private function shop(?User $owner = null): Business
    {
        $owner ??= User::factory()->businessOwner()->create(['phone' => '9000000055', 'pin' => '4816']);

        return Business::factory()->create(['owner_id' => $owner->id]);
    }

    // -------------------------------------------------------- owner PIN

    public function test_an_admin_resets_a_forgotten_owner_pin(): void
    {
        $shop = $this->shop();
        $shop->owner->createToken('old phone');

        $pin = $this->as($this->admin())->postJson("/api/v1/admin/businesses/{$shop->uuid}/reset-owner-pin")
            ->assertOk()->assertJsonPath('data.phone', '9000000055')->json('data.pin');

        $this->assertMatchesRegularExpression('/^\d{6}$/', $pin);
        $this->assertSame(0, $shop->owner->tokens()->count());
        $this->assertStringNotContainsString($pin, json_encode(AuditLog::where('action', 'business.owner_pin_reset')->firstOrFail()));

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/pin-login', ['identifier' => '9000000055', 'pin' => $pin])->assertOk();
        $this->postJson('/api/v1/auth/pin-login', ['identifier' => '9000000055', 'pin' => '4816'])->assertUnprocessable();
    }

    public function test_only_an_admin_resets_an_owner_pin(): void
    {
        $shop = $this->shop();

        $this->as($shop->owner)->postJson("/api/v1/admin/businesses/{$shop->uuid}/reset-owner-pin")->assertForbidden();
    }

    public function test_an_admins_own_pin_cannot_be_reset_through_a_shop(): void
    {
        $admin = $this->admin();
        $shop = $this->shop($admin);

        $this->as($admin)->postJson("/api/v1/admin/businesses/{$shop->uuid}/reset-owner-pin")->assertStatus(422);
    }

    public function test_the_admin_list_has_no_owner_pin(): void
    {
        $this->shop();

        $this->as($this->admin())->getJson('/api/v1/admin/businesses')->assertOk()
            ->assertJsonPath('data.0.ownerMobile', '9000000055')
            ->assertJsonMissingPath('data.0.ownerPin');
    }

    // -------------------------------------------------------- saved keys

    public function test_saved_keys_are_encrypted_in_the_database(): void
    {
        $settings = app(SettingService::class);
        $settings->set(['razorpayKeySecret' => 'rzp-secret', 'brandName' => 'Listee']);

        $this->assertStringNotContainsString('rzp-secret', DB::table('settings')->where('key', 'razorpayKeySecret')->value('value'));
        $this->assertSame('rzp-secret', $settings->get('razorpayKeySecret'));
        $this->assertSame('rzp-secret', $settings->all()['razorpayKeySecret']);
        $this->assertSame('Listee', $settings->get('brandName'));
    }

    public function test_keys_saved_before_encryption_still_work_and_are_encrypted_by_the_migration(): void
    {
        $settings = app(SettingService::class);
        Setting::create(['key' => 'razorpayWebhookSecret', 'value' => ['value' => 'old-plain'], 'group' => 'general']);
        $this->assertSame('old-plain', $settings->get('razorpayWebhookSecret'));

        $migration = require database_path('migrations/2026_12_26_150100_encrypt_saved_secrets.php');
        $raw = fn () => DB::table('settings')->where('key', 'razorpayWebhookSecret')->value('value');

        $migration->up();
        $once = $raw();
        $this->assertStringNotContainsString('old-plain', $once);
        $this->assertSame('old-plain', $settings->get('razorpayWebhookSecret'));

        $migration->up(); // twice changes nothing
        $this->assertSame($once, $raw());

        $migration->down();
        $this->assertStringContainsString('old-plain', $raw());
    }

    public function test_a_key_that_cannot_be_decrypted_reads_as_not_set(): void
    {
        Setting::create(['key' => 'razorpayKeySecret', 'value' => ['value' => 'enc:damaged'], 'group' => 'general']);

        $this->assertSame('', app(SettingService::class)->get('razorpayKeySecret'));
    }

    // -------------------------------------------------------- idle sign-out

    public function test_a_sign_in_left_unused_stops_working(): void
    {
        foreach (['admin' => 7, 'business_owner' => 30, 'staff' => 30, 'customer' => 90] as $role => $days) {
            $user = User::factory()->create(['role' => UserRole::from($role)]);
            $token = $user->createToken('api')->plainTextToken;
            $start = now();

            $this->travelTo($start->copy()->addDays($days)->subHour());
            $this->app['auth']->forgetGuards();
            $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();

            // Used just now, so it lives on: the days count from the last use.
            $this->travelTo($start->copy()->addDays($days * 2)->subHours(3));
            $this->app['auth']->forgetGuards();
            $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();

            $this->travelTo($start->copy()->addDays($days * 4));
            $this->app['auth']->forgetGuards();
            $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();

            $this->travelBack();
        }
    }

    public function test_zero_days_means_never(): void
    {
        config(['sanctum.idle_days.customer' => 0]);
        $token = User::factory()->create(['role' => UserRole::Customer])->createToken('api')->plainTextToken;

        $this->travel(400)->days();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();
    }
}
