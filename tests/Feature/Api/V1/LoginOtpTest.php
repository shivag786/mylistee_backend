<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Services\SettingService;
use App\Services\WhatsApp\WhatsAppSettings;
use App\Services\WhatsApp\WhatsAppWalletService;
use App\Support\Phone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Customer sign-in with a WhatsApp code or a PIN, numbers with a country code,
 * and the admin's own sign-in mobile and PIN.
 */
class LoginOtpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.'.Str::random(12)]]])]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function enable(): void
    {
        app(SettingService::class)->set(['loginMobile' => true]);
        $otp = WhatsAppTemplate::create([
            'name' => 'listee_login_code',
            'language' => 'en',
            'category' => 'AUTHENTICATION',
            'status' => 'APPROVED',
            'body' => '{{1}} is your verification code.',
            'variables' => ['header' => null, 'body' => [['source' => 'otp_code']], 'buttons' => []],
        ]);
        app(WhatsAppSettings::class)->update([
            'enabled' => true,
            'autoMessages' => false,
            'token' => 'meta-token',
            'appSecret' => 'secret',
            'phoneNumberId' => '1383430401525653',
            'wabaId' => '1080452131420166',
            'appId' => '1660845965369167',
            'events' => ['otp' => $otp->uuid],
        ]);
        app(WhatsAppWalletService::class)->add(500, 'topup', null, null);
    }

    /** @return list<array<string, mixed>> */
    private function sends(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/messages'))
            ->map(fn ($pair) => $pair[0]->data())->values()->all();
    }

    private function lastCode(): string
    {
        $sent = $this->sends();
        $body = collect(end($sent)['template']['components'])->firstWhere('type', 'body');

        return $body['parameters'][0]['text'];
    }

    public function test_phone_numbers_are_checked_per_country(): void
    {
        $this->assertSame('9876543210', Phone::normalize('IN', '98765 43210'));
        $this->assertSame('9876543210', Phone::normalize(null, '+91 98765-43210'));
        $this->assertSame('9876543210', Phone::normalize('IN', '09876543210'));
        $this->assertNull(Phone::normalize('IN', '1234567890'));
        $this->assertSame('+971501234567', Phone::normalize('AE', '050 123 4567'));
        $this->assertNull(Phone::normalize('AE', '98765'));
        $this->assertNull(Phone::normalize('XX', '9876543210'));
        $this->assertNull(Phone::normalize('IN', "9876543210' OR '1'='1"));
        $this->assertSame('971501234567', Phone::international('+971501234567'));
    }

    public function test_a_new_customer_signs_up_with_a_code_and_makes_a_pin(): void
    {
        $this->enable();
        $this->getJson('/api/v1/config')->assertJsonPath('data.auth.otp', true);

        $this->postJson('/api/v1/auth/otp/send', ['country' => 'IN', 'mobile' => '98765 43210'])
            ->assertOk()
            ->assertJsonPath('data.resendIn', 30);
        $this->assertSame('919876543210', $this->sends()[0]['to']);
        $code = $this->lastCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        $this->postJson('/api/v1/auth/otp/verify', ['mobile' => '9876543210', 'code' => $wrong])->assertStatus(422);
        $ticket = $this->postJson('/api/v1/auth/otp/verify', ['mobile' => '9876543210', 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.needsPin', true)
            ->assertJsonPath('data.isNew', true)
            ->json('data.ticket');
        // The code works once.
        $this->postJson('/api/v1/auth/otp/verify', ['mobile' => '9876543210', 'code' => $code])->assertStatus(422);

        $this->postJson('/api/v1/auth/otp/complete', ['ticket' => $ticket, 'name' => 'Asha', 'pin' => '1234'])->assertStatus(422); // weak PIN
        $this->postJson('/api/v1/auth/otp/complete', ['ticket' => $ticket, 'name' => 'Asha', 'pin' => '7391'])
            ->assertOk()
            ->assertJsonPath('data.user.name', 'Asha')
            ->assertJsonStructure(['data' => ['token']]);
        // The ticket works once.
        $this->postJson('/api/v1/auth/otp/complete', ['ticket' => $ticket, 'name' => 'Asha', 'pin' => '7391'])->assertStatus(422);

        $user = User::where('phone', '9876543210')->firstOrFail();
        $this->assertSame(UserRole::Customer, $user->role);
        $this->assertNull($user->pin_plain);

        // Both ways in afterwards: PIN, or a code.
        $this->postJson('/api/v1/auth/pin-login', ['country' => 'IN', 'identifier' => '+91 98765 43210', 'pin' => '7391'])->assertOk();
        Carbon::setTestNow(now()->addSeconds(31));
        $this->postJson('/api/v1/auth/otp/send', ['mobile' => '9876543210'])->assertOk();
        $this->postJson('/api/v1/auth/otp/verify', ['mobile' => '9876543210', 'code' => $this->lastCode()])
            ->assertOk()
            ->assertJsonPath('data.user.name', 'Asha')
            ->assertJsonStructure(['data' => ['token']]);
    }

    public function test_a_new_code_waits_30_seconds_and_wrong_codes_run_out(): void
    {
        $this->enable();
        $this->postJson('/api/v1/auth/otp/send', ['mobile' => '9876543210'])->assertOk();
        $this->postJson('/api/v1/auth/otp/send', ['mobile' => '9876543210'])
            ->assertStatus(422)
            ->assertJsonPath('errors.mobile.0', 'Wait 30 seconds before asking for a new code.');
        $this->assertCount(1, $this->sends());

        Carbon::setTestNow(now()->addSeconds(31));
        $this->postJson('/api/v1/auth/otp/send', ['mobile' => '9876543210'])->assertOk();
        $code = $this->lastCode();
        $wrong = $code === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/otp/verify', ['mobile' => '9876543210', 'code' => $wrong])->assertStatus(422);
        }
        // Five wrong tries and even the right code is dead.
        $this->postJson('/api/v1/auth/otp/verify', ['mobile' => '9876543210', 'code' => $code])->assertStatus(422);

        // And it expires after 5 minutes.
        Carbon::setTestNow(now()->addSeconds(31));
        $this->postJson('/api/v1/auth/otp/send', ['mobile' => '9876543210'])->assertOk();
        $code = $this->lastCode();
        Carbon::setTestNow(now()->addMinutes(6));
        $this->postJson('/api/v1/auth/otp/verify', ['mobile' => '9876543210', 'code' => $code])->assertStatus(422);
    }

    public function test_owner_and_admin_numbers_never_get_a_code(): void
    {
        $this->enable();
        User::factory()->admin()->create(['phone' => '9000000001', 'pin' => '7391']);
        User::factory()->businessOwner()->create(['phone' => '9000000002', 'pin' => '7391']);

        $this->postJson('/api/v1/auth/otp/send', ['mobile' => '9000000001'])->assertOk()->assertJsonPath('data.resendIn', 30);
        $this->postJson('/api/v1/auth/otp/send', ['mobile' => '9000000002'])->assertOk();
        $this->assertSame([], $this->sends());
        $this->postJson('/api/v1/auth/otp/verify', ['mobile' => '9000000001', 'code' => '123456'])->assertStatus(422);
    }

    public function test_codes_go_abroad_with_the_country_code(): void
    {
        $this->enable();
        $this->postJson('/api/v1/auth/otp/send', ['country' => 'AE', 'mobile' => '050 123 4567'])->assertOk();
        $this->assertSame('971501234567', $this->sends()[0]['to']);

        $ticket = $this->postJson('/api/v1/auth/otp/verify', ['country' => 'AE', 'mobile' => '501234567', 'code' => $this->lastCode()])
            ->assertOk()->json('data.ticket');
        $this->postJson('/api/v1/auth/otp/complete', ['ticket' => $ticket, 'name' => 'Omar', 'pin' => '7391'])->assertOk();
        $this->assertTrue(User::where('phone', '+971501234567')->exists());

        $this->postJson('/api/v1/auth/pin-login', ['country' => 'AE', 'identifier' => '501234567', 'pin' => '7391'])->assertOk();
        // Same digits as an Indian number is a different account.
        $this->postJson('/api/v1/auth/pin-login', ['country' => 'IN', 'identifier' => '501234567', 'pin' => '7391'])->assertStatus(422);
    }

    public function test_tricks_in_the_fields_get_nowhere(): void
    {
        $this->enable();
        // Many tries in a row: the per-minute cap would answer 429 before the checks under test.
        $this->withoutMiddleware(ThrottleRequests::class);
        $customer = User::factory()->create(['role' => UserRole::Customer, 'status' => UserStatus::Active, 'phone' => '9876543210', 'pin' => '7391']);

        foreach (["' OR '1'='1", "9876543210' --", '9876543210; DROP TABLE users', '" OR 1=1 #'] as $evil) {
            $this->postJson('/api/v1/auth/otp/send', ['mobile' => $evil])->assertStatus(422);
            $this->postJson('/api/v1/auth/pin-login', ['identifier' => $evil, 'pin' => '7391'])->assertStatus(422);
            $this->postJson('/api/v1/auth/pin-login', ['identifier' => '9876543210', 'pin' => $evil])->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/otp/verify', ['mobile' => '9876543210', 'code' => "1' OR '1"])->assertStatus(422);
        $this->postJson('/api/v1/auth/otp/send', ['country' => "IN' OR 1=1", 'mobile' => '9876543210'])->assertStatus(422);
        $this->postJson('/api/v1/auth/otp/complete', ['ticket' => str_repeat("' OR 1=1 ", 6), 'pin' => '7391'])->assertStatus(422);
        $this->postJson('/api/v1/auth/otp/complete', ['ticket' => Str::random(48), 'pin' => '7391'])->assertStatus(422);

        $this->assertTrue(User::whereKey($customer->id)->exists());
        $this->assertSame([], $this->sends());
    }

    public function test_codes_work_when_the_default_cache_forgets_everything(): void
    {
        // Production runs CACHE_STORE=null; codes must still be kept somewhere real.
        config(['cache.default' => 'null']);
        $this->enable();
        $this->postJson('/api/v1/auth/otp/send', ['mobile' => '9876543210'])->assertOk();
        $this->postJson('/api/v1/auth/otp/verify', ['mobile' => '9876543210', 'code' => $this->lastCode()])
            ->assertOk()
            ->assertJsonPath('data.needsPin', true);
    }

    public function test_the_code_is_off_until_mobile_login_and_a_template_are_set(): void
    {
        $this->getJson('/api/v1/config')->assertJsonPath('data.auth.otp', false);
        $this->postJson('/api/v1/auth/otp/send', ['mobile' => '9876543210'])->assertStatus(422);
    }

    public function test_an_admin_changes_their_sign_in_mobile_and_pin(): void
    {
        $admin = User::factory()->admin()->create(['phone' => '9000000001', 'pin' => '7391']);
        User::factory()->create(['phone' => '9111111111']);
        $other = $admin->createToken('other-device')->plainTextToken;
        $token = $admin->createToken('api')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/admin/account/sign-in', ['currentPin' => '0000', 'mobile' => '9222222222'])
            ->assertStatus(422)->assertJsonValidationErrors('currentPin');
        $this->withToken($token)->postJson('/api/v1/admin/account/sign-in', ['currentPin' => '7391', 'mobile' => '9111111111'])
            ->assertStatus(422)->assertJsonValidationErrors('mobile');
        $this->withToken($token)->postJson('/api/v1/admin/account/sign-in', ['currentPin' => '7391', 'newPin' => '1111'])
            ->assertStatus(422)->assertJsonValidationErrors('newPin');

        $this->withToken($token)->postJson('/api/v1/admin/account/sign-in', [
            'currentPin' => '7391', 'country' => 'IN', 'mobile' => '92222 22222', 'newPin' => '4826',
        ])->assertOk()->assertJsonPath('data.phone', '9222222222');

        $this->assertSame(1, $admin->tokens()->count()); // the other device is signed out
        $this->app['auth']->forgetGuards();
        $this->withToken($other)->getJson('/api/v1/auth/me')->assertUnauthorized();

        $this->postJson('/api/v1/auth/pin-login', ['identifier' => '9000000001', 'pin' => '7391'])->assertStatus(422);
        $this->postJson('/api/v1/auth/pin-login', ['country' => 'IN', 'identifier' => '9222222222', 'pin' => '4826'])
            ->assertOk()->assertJsonPath('data.user.role', 'admin');

        // Only admins.
        $customer = User::factory()->create(['pin' => '7391']);
        $this->app['auth']->forgetGuards();
        $this->withToken($customer->createToken('api')->plainTextToken)
            ->postJson('/api/v1/admin/account/sign-in', ['currentPin' => '7391', 'newPin' => '4826'])
            ->assertForbidden();
    }
}
