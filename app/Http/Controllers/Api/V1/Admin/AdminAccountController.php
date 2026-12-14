<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Rules\StrongPin;
use App\Services\AuthService;
use App\Support\ApiResponse;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The admin's own sign-in: the mobile number and PIN they log in with.
 * The current PIN is needed for any change, and other devices are signed out.
 */
class AdminAccountController extends Controller
{
    public function __construct(private readonly AuthService $auth) {}

    /** POST /admin/account/sign-in */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'currentPin' => ['required', 'string', 'max:32'],
            'country' => ['nullable', 'string', Phone::countryRule()],
            'mobile' => ['nullable', 'string', 'max:20', 'regex:/^[0-9 +\-]+$/'],
            'newPin' => ['nullable', 'string', 'min:4', 'max:8', 'regex:/^[0-9]+$/', new StrongPin],
        ], ['newPin.regex' => 'Your PIN must be digits only.', 'mobile.regex' => 'Enter the mobile number, digits only.']);

        $phone = null;
        if (filled($data['mobile'] ?? null)) {
            $phone = Phone::normalize($data['country'] ?? null, $data['mobile']);
            if ($phone === null) {
                throw ValidationException::withMessages(['mobile' => ['Enter a valid mobile number for the country picked.']]);
            }
        }

        $user = $this->auth->updateSignIn(
            $request->user(),
            $data['currentPin'],
            $phone,
            $data['newPin'] ?? null,
            $request->user()->currentAccessToken()?->id,
        );

        return ApiResponse::success(data: new UserResource($user), message: 'Sign-in details saved. Other devices were signed out.');
    }
}
