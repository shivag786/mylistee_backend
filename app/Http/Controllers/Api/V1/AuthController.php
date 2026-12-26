<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\GoogleLoginRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Rules\StrongPin;
use App\Services\AuthService;
use App\Services\SettingService;
use App\Services\StaffService;
use App\Support\ApiResponse;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly SettingService $settings,
    ) {}

    /**
     * Exchange a Google/Firebase ID token for a Sanctum session.
     * POST /api/v1/auth/google (public, throttled).
     */
    public function google(GoogleLoginRequest $request): JsonResponse
    {
        $session = $this->auth->loginWithGoogle($request->string('idToken')->value());

        return ApiResponse::success(
            data: $this->sessionPayload($session),
            message: 'Signed in successfully.',
        );
    }

    /**
     * Mobile/email + PIN sign-in for owners & admins.
     * POST /api/v1/auth/pin-login (public, throttled).
     */
    public function pinLogin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // A mobile number (digits, spaces, + - and brackets) or an email; anything else is turned away.
            'identifier' => ['required', 'string', 'max:120', function (string $attribute, mixed $value, \Closure $fail): void {
                $ok = str_contains((string) $value, '@')
                    ? filter_var($value, FILTER_VALIDATE_EMAIL) !== false
                    : preg_match('/^[0-9 +\-()]{6,20}$/', (string) $value) === 1;
                if (! $ok) {
                    $fail('Enter a valid mobile number.');
                }
            }],
            'pin' => ['required', 'string', 'max:32'],
            // Country of the mobile number (ISO code); India when left out.
            'country' => ['nullable', 'string', Phone::countryRule()],
        ]);

        $session = $this->auth->loginWithPin($validated['identifier'], $validated['pin'], $request->ip(), $validated['country'] ?? null);

        return ApiResponse::success(
            data: $this->sessionPayload($session),
            message: 'Signed in successfully.',
        );
    }

    /**
     * Staff sign-in: shop code + mobile + PIN. POST /api/v1/auth/staff-login
     */
    public function staffLogin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'shopCode' => ['required', 'string', 'max:8'],
            'mobile' => ['required', 'string', 'max:16'],
            'pin' => ['required', 'string', 'max:8'],
        ]);

        $session = app(StaffService::class)->login($validated['shopCode'], $validated['mobile'], $validated['pin']);

        return ApiResponse::success(
            data: $this->sessionPayload($session),
            message: 'Signed in successfully.',
        );
    }

    /**
     * Staff sign-in on the web panel: mobile, PIN and today's code from the
     * owner. POST /api/v1/auth/staff-web-login (public, throttled).
     */
    public function staffWebLogin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'mobile' => ['required', 'string', 'max:16'],
            'pin' => ['required', 'string', 'max:8'],
            'code' => ['required', 'string', 'digits:6'],
        ], ['code.digits' => 'Today\'s code has 6 digits.']);

        $session = app(StaffService::class)->webLogin($validated['mobile'], $validated['pin'], $validated['code']);

        return ApiResponse::success(
            data: $this->sessionPayload($session),
            message: 'Signed in successfully.',
        );
    }

    /**
     * Public business-owner sign-up (mobile + PIN).
     * POST /api/v1/auth/register-owner (public, throttled).
     */
    public function registerOwner(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'mobile' => ['required', 'string', 'digits:10', 'unique:users,phone'],
            'pin' => ['required', 'string', 'min:4', 'max:8', 'regex:/^[0-9]+$/'],
        ], [
            'mobile.digits' => 'Enter a valid 10-digit mobile number.',
            'mobile.unique' => 'An account with this mobile number already exists. Please sign in.',
            'pin.regex' => 'Your PIN must be digits only.',
        ]);

        $session = $this->auth->registerOwner(
            name: $validated['name'],
            phone: $validated['mobile'],
            pin: $validated['pin'],
        );

        return ApiResponse::success(
            data: $this->sessionPayload($session),
            message: 'Account created.',
            status: 201,
        );
    }

    /**
     * Customer sign-up with mobile + PIN.
     * POST /api/v1/auth/register-customer (public, throttled).
     *
     * Refused while an admin has mobile login switched off. Hiding the form is
     * not enough on its own -- anyone can still call the API -- so the server
     * enforces it too.
     */
    public function registerCustomer(Request $request): JsonResponse
    {
        if (! (bool) $this->settings->get('loginMobile', false)) {
            return ApiResponse::error('Sign-up with a mobile number is not available right now.', status: 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'mobile' => ['required', 'string', 'digits:10', 'unique:users,phone'],
            'pin' => ['required', 'string', 'min:4', 'max:8', 'regex:/^[0-9]+$/'],
        ], [
            'mobile.digits' => 'Enter a valid 10-digit mobile number.',
            'mobile.unique' => 'An account with this mobile number already exists. Please sign in.',
            'pin.regex' => 'Your PIN must be digits only.',
        ]);

        $session = $this->auth->registerCustomer(
            name: $validated['name'],
            phone: $validated['mobile'],
            pin: $validated['pin'],
        );

        return ApiResponse::success(
            data: $this->sessionPayload($session),
            message: 'Account created.',
            status: 201,
        );
    }

    /**
     * Upgrade the signed-in customer into a business owner so they can list a
     * business without a separate account. POST /api/v1/auth/become-owner
     * (auth:sanctum + active). Scoped to the caller — no token change needed.
     */
    public function becomeOwner(Request $request): JsonResponse
    {
        $user = $this->auth->becomeOwner($request->user());

        return ApiResponse::success(
            data: new UserResource($user),
            message: 'You can now list your business.',
        );
    }

    /**
     * Change the caller's own PIN. POST /api/v1/auth/change-pin
     * (auth:sanctum + active, throttled). The current PIN is verified in the
     * service; tokens are untouched so the caller stays signed in.
     */
    public function changePin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'currentPin' => ['required', 'string', 'max:32'],
            // Any digits will do for a customer or a shop; an admin's PIN opens the whole site.
            'newPin' => ['required', 'string', 'min:4', 'max:8', 'regex:/^[0-9]+$/', ...($request->user()->hasRole(UserRole::Admin) ? [new StrongPin] : [])],
        ], [
            'newPin.regex' => 'Your PIN must be digits only.',
        ]);

        $this->auth->changePin($request->user(), $validated['currentPin'], $validated['newPin']);

        return ApiResponse::success(message: 'PIN updated.');
    }

    /**
     * The authenticated user. GET /api/v1/auth/me (auth:sanctum).
     */
    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success(
            data: new UserResource($request->user()),
            message: 'Authenticated user.',
        );
    }

    /**
     * Revoke the current access token. POST /api/v1/auth/logout (auth:sanctum).
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return ApiResponse::success(message: 'Signed out successfully.');
    }

    /**
     * Local-only login shortcut for verifying the app without Firebase creds.
     * POST /api/v1/auth/dev-login — disabled in production.
     */
    public function devLogin(Request $request): JsonResponse
    {
        abort_if(App::environment('production'), 404);

        $validated = $request->validate([
            'email' => ['required', 'email'],
            'name' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', Rule::enum(UserRole::class)],
        ]);

        $session = $this->auth->devLogin(
            email: $validated['email'],
            name: $validated['name'] ?? null,
            role: isset($validated['role']) ? UserRole::from($validated['role']) : UserRole::Customer,
        );

        return ApiResponse::success(
            data: $this->sessionPayload($session),
            message: 'Signed in (dev).',
        );
    }

    /**
     * @param  array{user: User, token: string}  $session
     * @return array<string, mixed>
     */
    private function sessionPayload(array $session): array
    {
        return [
            'token' => $session['token'],
            'user' => new UserResource($session['user']),
        ];
    }
}
