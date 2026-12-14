<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Rules\StrongPin;
use App\Services\Auth\LoginOtpService;
use App\Support\ApiResponse;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Customer sign-in with a one-time code on WhatsApp, then a PIN of their own.
 * See LoginOtpService for the limits.
 */
class LoginOtpController extends Controller
{
    public function __construct(private readonly LoginOtpService $otp) {}

    /** POST /auth/otp/send */
    public function send(Request $request): JsonResponse
    {
        $phone = $this->phone($request);

        return ApiResponse::success(
            data: $this->otp->send($phone, $request->ip()),
            message: 'A code is on its way on WhatsApp.',
        );
    }

    /** POST /auth/otp/verify */
    public function verify(Request $request): JsonResponse
    {
        $phone = $this->phone($request);
        $request->validate(['code' => ['required', 'string', 'digits:6']], ['code.digits' => 'Enter the 6-digit code from WhatsApp.']);

        $result = $this->otp->verify($phone, (string) $request->input('code'), $request->ip());
        if (isset($result['session'])) {
            return ApiResponse::success(
                data: ['token' => $result['session']['token'], 'user' => new UserResource($result['session']['user'])],
                message: 'Signed in successfully.',
            );
        }

        return ApiResponse::success(
            data: ['needsPin' => true, 'ticket' => $result['ticket'], 'isNew' => $result['isNew'], 'name' => $result['name']],
            message: 'Code checked. Now choose your PIN.',
        );
    }

    /** POST /auth/otp/complete */
    public function complete(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ticket' => ['required', 'string', 'size:48', 'alpha_num'],
            'name' => ['nullable', 'string', 'max:120'],
            'pin' => ['required', 'string', 'min:4', 'max:8', 'regex:/^[0-9]+$/', new StrongPin],
        ], ['pin.regex' => 'Your PIN must be digits only.']);

        $session = $this->otp->complete($data['ticket'], $data['name'] ?? null, $data['pin']);

        return ApiResponse::success(
            data: ['token' => $session['token'], 'user' => new UserResource($session['user'])],
            message: 'You are signed in.',
        );
    }

    private function phone(Request $request): string
    {
        $data = $request->validate([
            'country' => ['nullable', 'string', Phone::countryRule()],
            'mobile' => ['required', 'string', 'max:20', 'regex:/^[0-9 +\-]+$/'],
        ], ['mobile.regex' => 'Enter your mobile number, digits only.', 'country.in' => 'Pick your country.']);

        $phone = Phone::normalize($data['country'] ?? null, $data['mobile']);
        if ($phone === null) {
            throw ValidationException::withMessages(['mobile' => ['Enter a valid mobile number for the country picked.']]);
        }

        return $phone;
    }
}
