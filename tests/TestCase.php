<?php

namespace Tests;

use App\Models\User;
use App\Services\RegistrationEmailCodeService;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Authenticate a user for API requests.
     *
     * The API routes are guarded by TokenOnlyAuth, which authenticates only via
     * a real Bearer token. The default actingAs() sets the guard user but sends
     * no token, so mint a Sanctum token and attach it to subsequent requests.
     */
    public function be(UserContract $user, $guard = null)
    {
        // actingAs() bypasses the login flow, so a tourist authenticated this
        // way represents an account that completed the required verification.
        if ($user instanceof User && $user->requiresEmailVerification()) {
            $user->markEmailAsVerified();
        }

        parent::be($user, $guard);

        if ($user instanceof User) {
            $this->withToken($user->createToken('test-suite')->plainTextToken);
        }

        return $this;
    }

    /**
     * A valid registration code for the address, as if it had been emailed by
     * /api/auth/registration-code. Every /register call needs one.
     */
    protected function registrationCode(string $email): string
    {
        return app(RegistrationEmailCodeService::class)->issue($email);
    }

    /**
     * A valid SMS code for the number, as if texted by
     * /api/auth/registration-mobile-code (Stage 9). Every /register call
     * needs one as mobile_otp_code.
     */
    protected function mobileCode(string $mobile): string
    {
        return app(\App\Services\MobileVerificationCodeService::class)->issue($mobile);
    }
}
