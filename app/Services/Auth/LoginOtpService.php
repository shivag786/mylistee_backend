<?php

namespace App\Services\Auth;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\AuthService;
use App\Services\SettingService;
use App\Services\WhatsApp\WhatsAppEventService;
use App\Services\WhatsApp\WhatsAppSender;
use App\Support\Phone;
use App\Support\SecureCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Customer sign-in with a one-time code on WhatsApp.
 *
 * 1. send: a 6-digit code goes to the number. A new code can be asked for only
 *    after 30 seconds, at most 5 times an hour per number and 30 an hour per
 *    address (every message costs money).
 * 2. verify: the right code signs a customer with a PIN straight in. A new
 *    number, or a customer without a PIN yet, gets a short-lived ticket instead.
 * 3. complete: the ticket, a name (new numbers) and the PIN they choose make
 *    the account and sign them in. A ticket works once, for 15 minutes.
 *
 * Only a keyed hash of each code is kept, for 5 minutes, with 5 tries. Numbers
 * of shop owners, staff and admins never get a code: they sign in with their
 * PIN, and the answer is the same so this cannot be used to find them.
 */
class LoginOtpService
{
    public const RESEND_SECONDS = 30;

    public const TTL_SECONDS = 300;

    private const MAX_TRIES = 5;

    private const NUMBER_SENDS_PER_HOUR = 5;

    private const ADDRESS_SENDS_PER_HOUR = 30;

    /** Wrong codes one address may try in 15 minutes, across all numbers. */
    private const ADDRESS_FAILURES = 30;

    private const TICKET_MINUTES = 15;

    public function __construct(
        private readonly WhatsAppEventService $events,
        private readonly WhatsAppSender $sender,
        private readonly SettingService $settings,
        private readonly AuthService $auth,
    ) {}

    /** Mobile sign-in is on and a login-code template is set. */
    public function available(): bool
    {
        return (bool) $this->settings->get('loginMobile', false) && $this->events->templateFor('otp') !== null;
    }

    /** @return array{resendIn: int, expiresIn: int} */
    public function send(string $phone, ?string $ip): array
    {
        $template = $this->events->templateFor('otp');
        if (! (bool) $this->settings->get('loginMobile', false) || $template === null) {
            throw ValidationException::withMessages(['mobile' => ['Sign-in with a code is not available right now. Use your PIN.']]);
        }

        $entry = SecureCache::store()->get($this->codeKey($phone));
        if (is_array($entry)) {
            $wait = (int) $entry['sentAt'] + self::RESEND_SECONDS - now()->timestamp;
            if ($wait > 0) {
                throw ValidationException::withMessages(['mobile' => ["Wait {$wait} seconds before asking for a new code."]]);
            }
        }

        $numberKey = "login-otp-send:{$phone}";
        $addressKey = 'login-otp-send-ip:'.($ip ?? 'none');
        foreach ([[$numberKey, self::NUMBER_SENDS_PER_HOUR], [$addressKey, self::ADDRESS_SENDS_PER_HOUR]] as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);
                throw ValidationException::withMessages(['mobile' => ["Too many codes asked for. Try again in {$minutes} min, or use your PIN."]]);
            }
        }
        RateLimiter::hit($numberKey, 3600);
        RateLimiter::hit($addressKey, 3600);

        $answer = ['resendIn' => self::RESEND_SECONDS, 'expiresIn' => self::TTL_SECONDS];
        $user = $this->findUser($phone);
        if ($user !== null && $user->role !== UserRole::Customer) {
            return $answer; // same answer, no message
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        SecureCache::store()->put($this->codeKey($phone), [
            'hash' => $this->hash($phone, $code),
            'tries' => 0,
            'sentAt' => now()->timestamp,
            'expiresAt' => now()->addSeconds(self::TTL_SECONDS)->timestamp,
        ], self::TTL_SECONDS);

        $message = $this->sender->send($template, $phone, 'otp', [
            'otp_code' => $code,
            'customer_name' => $user?->name ?: 'there',
        ]);
        if ($message->status === 'failed') {
            SecureCache::store()->forget($this->codeKey($phone));
            throw ValidationException::withMessages(['mobile' => ['We could not send the code on WhatsApp right now. Try again in a minute, or use your PIN.']]);
        }

        return $answer;
    }

    /**
     * @return array{session?: array{user: User, token: string}, ticket?: string, isNew?: bool, name?: string|null}
     */
    public function verify(string $phone, string $code, ?string $ip): array
    {
        $addressKey = 'login-otp-fail-ip:'.($ip ?? 'none');
        if (RateLimiter::tooManyAttempts($addressKey, self::ADDRESS_FAILURES)) {
            $minutes = (int) ceil(RateLimiter::availableIn($addressKey) / 60);
            throw ValidationException::withMessages(['code' => ["Too many wrong codes. Try again in {$minutes} min."]]);
        }

        $key = $this->codeKey($phone);
        $entry = SecureCache::store()->get($key);
        $wrong = function () use ($addressKey): never {
            RateLimiter::hit($addressKey, 900);
            throw ValidationException::withMessages(['code' => ['That code is wrong or has expired. Ask for a new one.']]);
        };

        if (! is_array($entry) || $entry['tries'] >= self::MAX_TRIES || $entry['expiresAt'] < now()->timestamp) {
            $wrong();
        }
        if (! hash_equals($entry['hash'], $this->hash($phone, $code))) {
            $entry['tries']++;
            $left = max(1, $entry['expiresAt'] - now()->timestamp);
            SecureCache::store()->put($key, $entry, $left);
            $wrong();
        }
        SecureCache::store()->forget($key); // a code works once

        $user = $this->findUser($phone);
        if ($user !== null && $user->role !== UserRole::Customer) {
            $wrong();
        }
        RateLimiter::clear("pin-login:{$phone}");

        if ($user !== null && $user->pin !== null) {
            return ['session' => $this->auth->sessionFor($user)];
        }

        $ticket = Str::random(48);
        SecureCache::store()->put($this->ticketKey($ticket), ['phone' => $phone], now()->addMinutes(self::TICKET_MINUTES));

        return ['ticket' => $ticket, 'isNew' => $user === null, 'name' => $user?->name];
    }

    /**
     * Make the account (or give a PIN-less one its PIN) and sign in.
     *
     * @return array{user: User, token: string}
     */
    public function complete(string $ticket, ?string $name, string $pin): array
    {
        $key = $this->ticketKey($ticket);
        $entry = SecureCache::store()->get($key);
        if (! is_array($entry) || ! is_string($entry['phone'] ?? null)) {
            throw ValidationException::withMessages(['ticket' => ['This step has expired. Ask for a new code.']]);
        }
        $phone = $entry['phone'];

        $user = $this->findUser($phone);
        if ($user !== null && $user->role !== UserRole::Customer) {
            SecureCache::store()->forget($key);
            throw ValidationException::withMessages(['ticket' => ['This step has expired. Ask for a new code.']]);
        }
        if ($user === null && mb_strlen(trim((string) $name)) < 2) {
            throw ValidationException::withMessages(['name' => ['Please enter your name.']]);
        }

        SecureCache::store()->forget($key);

        if ($user === null) {
            return DB::transaction(fn () => $this->auth->registerCustomer(trim((string) $name), $phone, $pin));
        }

        $user->forceFill(['pin' => $pin, 'pin_plain' => null])->save();
        if ($user->name === null || trim((string) $user->name) === '') {
            $user->forceFill(['name' => trim((string) $name)])->save();
        }

        return $this->auth->sessionFor($user);
    }

    private function findUser(string $phone): ?User
    {
        return User::query()
            ->whereIn('phone', Phone::variants($phone))
            ->orderByRaw('phone = ? desc', [$phone])
            ->first();
    }

    private function hash(string $phone, string $code): string
    {
        return hash_hmac('sha256', "{$phone}|{$code}", (string) config('app.key'));
    }

    private function codeKey(string $phone): string
    {
        return 'login-otp:'.$phone;
    }

    private function ticketKey(string $ticket): string
    {
        return 'login-otp-ticket:'.hash('sha256', $ticket);
    }
}
