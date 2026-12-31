<?php

namespace App\Services;

use App\Enums\CoinSource;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Rules\StrongPin;
use App\Support\Phone;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Owns the authentication flow (document/phase/12 §Firebase Login Flow).
 *
 * Backend is the source of truth: a Google ID token minted on the client is
 * verified here against Firebase, then mapped to a local user (find-or-create).
 * A Sanctum personal access token is issued for subsequent API calls.
 */
class AuthService
{
    public function __construct(
        private readonly FirebaseService $firebase,
        private readonly LoyaltyService $loyalty,
    ) {}

    /**
     * Exchange a verified Firebase ID token for a local session.
     *
     * @return array{user: User, token: string}
     *
     * @throws ValidationException when the token cannot be verified
     * @throws HttpException when suspended
     */
    public function loginWithGoogle(string $idToken): array
    {
        $claims = $this->firebase->verifyIdToken($idToken);

        if ($claims === null || empty($claims['sub'])) {
            throw ValidationException::withMessages([
                'idToken' => ['We could not verify your Google sign-in. Please try again.'],
            ]);
        }

        $user = $this->findOrCreateFromClaims($claims);

        return $this->issueSession($user);
    }

    /**
     * Mobile/email + PIN sign-in for business owners and admins (customers use
     * Google). The identifier matches a phone number or email; the PIN is checked
     * against the stored hash. A generic error avoids revealing which accounts exist.
     *
     * @return array{user: User, token: string}
     *
     * @throws ValidationException on bad credentials
     * @throws HttpException when suspended
     */
    public function loginWithPin(string $identifier, string $pin, ?string $ip = null, ?string $country = null): array
    {
        $identifier = trim($identifier);
        $isEmail = str_contains($identifier, '@');
        // The number as it is stored (country code included), so "98765 43210",
        // "+91 98765 43210" and "09876543210" are all the same account.
        $phone = $isEmail ? null : Phone::normalize($country, $identifier);

        // Per-account lockout: 5 failed attempts locks that identifier for 15
        // minutes (brute-force protection — flagged in SECURITY_AUDIT.md).
        $key = 'pin-login:'.mb_strtolower($phone ?? $identifier);

        // Per-address cap on failures. The per-account lockout above never trips
        // for one guess tried against many numbers, which is how common PINs are
        // sprayed. Generous on purpose: mobile carriers put thousands of people
        // behind one address, and no real person fails fifty times in a row.
        $ipKey = $ip !== null ? 'pin-login-ip:'.$ip : null;

        if ($ipKey !== null && RateLimiter::tooManyAttempts($ipKey, self::PIN_IP_MAX_FAILURES)) {
            throw ValidationException::withMessages([
                'pin' => [$this->lockoutMessage(RateLimiter::availableIn($ipKey))],
            ]);
        }

        if (RateLimiter::tooManyAttempts($key, self::PIN_MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'pin' => [$this->lockoutMessage(RateLimiter::availableIn($key))],
            ]);
        }

        // Bound parameters only; the input never becomes part of the SQL.
        $user = match (true) {
            $isEmail => User::where('email', $identifier)->first(),
            $phone !== null => User::whereIn('phone', Phone::variants($phone))
                ->orderByRaw('phone = ? desc', [$phone])
                ->first(),
            default => User::where('phone', $identifier)->first(),
        };

        if ($user === null || $user->pin === null || ! Hash::check($pin, $user->pin)) {
            RateLimiter::hit($key, self::PIN_DECAY_SECONDS);
            if ($ipKey !== null) {
                RateLimiter::hit($ipKey, self::PIN_DECAY_SECONDS);
            }

            throw ValidationException::withMessages([
                'pin' => ['Invalid mobile number or PIN.'],
            ]);
        }

        RateLimiter::clear($key);

        // PINs set before the lighter hash cost: re-hash once, now that we
        // have the PIN, so every later sign-in is quick.
        if ($user->pinNeedsRehash()) {
            $user->forceFill(['pin' => $pin])->saveQuietly();
        }

        return $this->issueSession($user);
    }

    /**
     * Change the signed-in user's PIN. The current PIN is verified first, and
     * the same per-account lockout as sign-in applies so this endpoint cannot
     * be used to brute-force it. Existing tokens are left alone — the caller
     * stays signed in on this device.
     *
     * @throws ValidationException when the current PIN is wrong or locked out
     */
    public function changePin(User $user, string $currentPin, string $newPin): void
    {
        $key = 'pin-change:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, self::PIN_MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'currentPin' => [$this->lockoutMessage(RateLimiter::availableIn($key))],
            ]);
        }

        if ($user->pin === null || ! Hash::check($currentPin, $user->pin)) {
            RateLimiter::hit($key, self::PIN_DECAY_SECONDS);

            throw ValidationException::withMessages([
                'currentPin' => ['That is not your current PIN.'],
            ]);
        }

        if (Hash::check($newPin, $user->pin)) {
            throw ValidationException::withMessages([
                'newPin' => ['Your new PIN must be different from the current one.'],
            ]);
        }

        RateLimiter::clear($key);

        $user->forceFill(['pin' => $newPin])->save();
    }

    /**
     * Ask for the login PIN again before something that moves money. Shares the
     * lockout of changing the PIN, so it can not be used to guess it.
     *
     * @throws ValidationException when the PIN is wrong, missing or locked out
     */
    public function confirmPin(User $user, string $pin): void
    {
        $key = 'pin-change:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::PIN_MAX_ATTEMPTS)) {
            throw ValidationException::withMessages(['pin' => [$this->lockoutMessage(RateLimiter::availableIn($key))]]);
        }
        if ($user->pin === null) {
            throw ValidationException::withMessages(['pin' => ['Set a login PIN for your account first.']]);
        }
        if ($pin === '') {
            throw ValidationException::withMessages(['pin' => ['Enter your login PIN to change the UPI ID.']]);
        }
        if (! Hash::check($pin, $user->pin)) {
            RateLimiter::hit($key, self::PIN_DECAY_SECONDS);

            throw ValidationException::withMessages(['pin' => ['That is not your login PIN.']]);
        }
        RateLimiter::clear($key);
    }

    /**
     * A new random PIN for someone locked out, set by an admin who has checked
     * it is really them. The PIN is only ever in the return value: the server
     * keeps the hash. Every session is signed out, so whoever held the account
     * before the reset loses it.
     */
    public function resetPin(User $user): string
    {
        do {
            $pin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        } while (Validator::make(['pin' => $pin], ['pin' => [new StrongPin]])->fails());

        $user->forceFill(['pin' => $pin])->save();
        $user->tokens()->delete();

        // Lift any lockout their failed guesses left, so the new PIN works now.
        RateLimiter::clear('pin-login:'.mb_strtolower(trim((string) $user->phone)));

        return $pin;
    }

    private const PIN_MAX_ATTEMPTS = 5;

    private const PIN_DECAY_SECONDS = 900;

    /** Failed PIN sign-ins one address may make within PIN_DECAY_SECONDS. */
    private const PIN_IP_MAX_FAILURES = 50;

    private function lockoutMessage(int $seconds): string
    {
        $minutes = (int) ceil($seconds / 60);

        return $minutes > 1
            ? "Too many attempts. Please try again in {$minutes} minutes."
            : 'Too many attempts. Please try again in a minute.';
    }

    /**
     * Public business-owner sign-up (mobile + PIN). Creates an active owner
     * account and signs them in, so they can go straight to registering their
     * business.
     *
     * @return array{user: User, token: string}
     */
    /**
     * Customer sign-up with mobile + PIN, for when an admin has turned mobile
     * login on. There is no OTP: the PIN is what stops someone who merely knows
     * a number from walking into that account, its wallet and its orders.
     *
     * @return array{user: User, token: string}
     */
    public function registerCustomer(string $name, string $phone, string $pin): array
    {
        $user = User::create([
            'name' => $name,
            'phone' => $phone,
            'pin' => $pin,
            'role' => UserRole::Customer,
            'status' => UserStatus::Active,
            'provider' => 'pin',
        ]);

        return $this->issueSession($user);
    }

    public function registerOwner(string $name, string $phone, string $pin): array
    {
        $user = User::create([
            'name' => $name,
            'phone' => $phone,
            'pin' => $pin,
            'role' => UserRole::BusinessOwner,
            'status' => UserStatus::Active,
            'provider' => 'pin',
        ]);

        return $this->issueSession($user);
    }

    /**
     * Upgrade the authenticated customer into a business owner so they can list a
     * business without creating a separate PIN account (document/phase/07 §Owner
     * Onboarding). Self-service and scoped to the caller: it only ever mutates the
     * passed-in user, and only a `customer` may upgrade — an admin is never
     * silently downgraded, and an existing owner is a no-op (idempotent).
     *
     * @throws HttpException when the role is not upgradeable
     */
    public function becomeOwner(User $user): User
    {
        if ($user->role === UserRole::BusinessOwner) {
            return $user; // already an owner — nothing to do
        }

        abort_if($user->role !== UserRole::Customer, 403, 'This account cannot be converted to a business owner.');

        $user->forceFill(['role' => UserRole::BusinessOwner])->save();

        return $user;
    }

    /**
     * Local-only shortcut so the app can be exercised before Firebase creds are
     * wired up. Guarded to non-production by the controller/route.
     *
     * @return array{user: User, token: string}
     */
    public function devLogin(string $email, ?string $name = null, UserRole $role = UserRole::Customer): array
    {
        $user = User::withTrashed()->firstOrNew(['email' => $email]);

        if ($user->trashed()) {
            $user->restore();
        }

        $user->fill([
            'name' => $name ?? $user->name ?? 'Dev User',
            'provider' => 'dev',
            'status' => UserStatus::Active,
        ]);

        if (! $user->exists) {
            $user->role = $role;
        }

        $user->save();

        return $this->issueSession($user);
    }

    /**
     * Match an existing user by firebase_uid (or email) or create a new one.
     *
     * @param  array<string, mixed>  $claims
     */
    private function findOrCreateFromClaims(array $claims): User
    {
        $firebaseUid = (string) $claims['sub'];
        $email = isset($claims['email']) ? (string) $claims['email'] : null;

        $user = User::withTrashed()
            ->where('firebase_uid', $firebaseUid)
            ->when($email !== null, fn ($q) => $q->orWhere('email', $email))
            ->first();

        if ($user === null) {
            $user = new User;
            $user->role = UserRole::default();
            $user->status = UserStatus::Active;
        }

        if ($user->trashed()) {
            $user->restore();
        }

        $user->fill([
            'firebase_uid' => $firebaseUid,
            'email' => $email ?? $user->email,
            'name' => $claims['name'] ?? $user->name ?? 'Listee User',
            'avatar_url' => $claims['picture'] ?? $user->avatar_url,
            'provider' => 'google',
        ]);

        if (! empty($claims['email_verified']) && $user->email_verified_at === null) {
            $user->email_verified_at = now();
        }

        $user->save();

        return $user;
    }

    /**
     * Mark the login and mint a fresh Sanctum token.
     *
     * @return array{user: User, token: string}
     */
    /**
     * Change the signed-in user's sign-in mobile and/or PIN. The current PIN is
     * checked first (same lockout as changing the PIN), the number must not be
     * anyone else's, and every other device is signed out.
     */
    public function updateSignIn(User $user, string $currentPin, ?string $phone, ?string $newPin, ?int $keepTokenId): User
    {
        $key = 'pin-change:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::PIN_MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'currentPin' => [$this->lockoutMessage(RateLimiter::availableIn($key))],
            ]);
        }
        if ($user->pin === null || ! Hash::check($currentPin, $user->pin)) {
            RateLimiter::hit($key, self::PIN_DECAY_SECONDS);
            throw ValidationException::withMessages(['currentPin' => ['That is not your current PIN.']]);
        }
        RateLimiter::clear($key);

        $changes = [];
        if ($phone !== null && $phone !== $user->phone) {
            $taken = User::whereIn('phone', Phone::variants($phone))->where('id', '!=', $user->id)->exists();
            if ($taken) {
                throw ValidationException::withMessages(['mobile' => ['Another account already uses this mobile number.']]);
            }
            $changes['phone'] = $phone;
        }
        if ($newPin !== null) {
            if (Hash::check($newPin, $user->pin)) {
                throw ValidationException::withMessages(['newPin' => ['Your new PIN must be different from the current one.']]);
            }
            $changes['pin'] = $newPin;
        }
        if ($changes === []) {
            throw ValidationException::withMessages(['mobile' => ['Nothing to change.']]);
        }

        $user->forceFill($changes)->save();
        $user->tokens()->when($keepTokenId !== null, fn ($q) => $q->where('id', '!=', $keepTokenId))->delete();

        return $user->refresh();
    }

    /**
     * A new session for a user whose identity was proven some other way (a
     * one-time code).
     *
     * @return array{user: User, token: string}
     */
    public function sessionFor(User $user): array
    {
        return $this->issueSession($user);
    }

    private function issueSession(User $user): array
    {
        abort_if(! $user->isActive(), 403, 'Your account has been suspended.');

        $user->forceFill(['last_login_at' => now()])->save();

        // One-time welcome coins for customers, granted on their first session.
        if ($user->role === UserRole::Customer) {
            $this->loyalty->awardOnce($user, CoinSource::Welcome);
        }

        $token = $user->createToken('api')->plainTextToken;

        return ['user' => $user, 'token' => $token];
    }
}
