<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\OtpDeliveryException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\GmailAddress;
use App\Services\RegistrationEmailCodeService;
use App\Support\PhilippineMobile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

/**
 * Step one of every self-registration: email a code to the address the
 * applicant typed. The account itself is only created by /register, and only
 * with a correct code ({@see \App\Http\Controllers\Api\AuthController::register()}).
 */
class RegistrationCodeController extends Controller
{
    public function __construct(private RegistrationEmailCodeService $codes) {}

    public function send(Request $request): JsonResponse
    {
        $request->merge(['email' => RegistrationEmailCodeService::normalize((string) $request->input('email'))]);
        if ($request->filled('mobile_number')) {
            $request->merge(['mobile_number' => PhilippineMobile::normalize((string) $request->input('mobile_number'))]);
        }
        $role = (string) $request->input('role');

        $emailRules = ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')];
        if ($role === User::ROLE_TOURIST) {
            $emailRules[] = new GmailAddress;
        }

        $request->validate([
            'role' => ['required', 'string', Rule::in(User::REGISTRABLE_ROLES)],
            'email' => $emailRules,
            // The form's mobile number, when sent (2026-12-05): a number that is
            // already taken is reported here, on the form, before any code goes
            // out, instead of only at the SMS step after the email code.
            'mobile_number' => [
                'bail', 'nullable', 'string', 'regex:'.PhilippineMobile::PATTERN,
                function ($attribute, $value, $fail) {
                    // One number, one account (2026-12-05).
                    if (PhilippineMobile::takenForSignUp((string) $value)) {
                        $fail(PhilippineMobile::SIGN_UP_TAKEN_MESSAGE);
                    }
                },
            ],
        ], [
            'email.unique' => 'This email is already registered.',
            'mobile_number.regex' => PhilippineMobile::FORMAT_MESSAGE,
        ]);

        $email = $request->string('email')->toString();

        if ($this->codes->isLockedOut($email)) {
            return $this->lockedOut($email);
        }

        // Daily caps on top of the per-minute route throttle and the 60-second
        // resend cooldown: they protect the mailbox owner from repeated mail
        // and the sending account from being run out of its daily quota.
        $dailyLimits = [
            'registration-code:day:ip:'.$request->ip() => RegistrationEmailCodeService::DAILY_SENDS_PER_IP,
            'registration-code:day:email:'.hash('sha256', $email) => RegistrationEmailCodeService::DAILY_SENDS_PER_EMAIL,
        ];
        foreach ($dailyLimits as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $seconds = RateLimiter::availableIn($key);

                return response()->json([
                    'success' => false,
                    'message' => 'Too many verification codes requested today. Please try again in '.$this->wait($seconds).'.',
                    'retry_after' => $seconds,
                ], 429);
            }
        }

        try {
            $retryAfter = $this->codes->send($email);
        } catch (OtpDeliveryException) {
            return response()->json([
                'success' => false,
                'message' => "We couldn't email the verification code to {$email} right now. Check the address or try again later.",
            ], 503);
        }

        if ($retryAfter === 0) {
            foreach (array_keys($dailyLimits) as $key) {
                RateLimiter::hit($key, 86400);
            }
        }

        return response()->json([
            'success' => true,
            'message' => $retryAfter > 0
                ? 'A code was sent recently. Check your inbox and spam folder before requesting another.'
                : "A 6-digit verification code was sent to {$email}.",
            'data' => [
                'email' => $email,
                'retry_after' => $retryAfter > 0 ? $retryAfter : RegistrationEmailCodeService::RESEND_COOLDOWN_SECONDS,
                'expires_in_minutes' => RegistrationEmailCodeService::TTL_MINUTES,
            ],
        ]);
    }

    /**
     * Non-consuming check so the form can confirm the code before the final
     * submit; /register consumes it.
     */
    public function verify(Request $request): JsonResponse
    {
        $request->merge(['email' => RegistrationEmailCodeService::normalize((string) $request->input('email'))]);
        $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'otp_code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ], [
            'otp_code.regex' => 'Enter the 6-digit code from the email.',
        ]);

        $email = $request->string('email')->toString();

        if ($this->codes->isLockedOut($email)) {
            return $this->lockedOut($email);
        }

        // No live code (never sent, expired or already used): say so, and do
        // not count it as a failed attempt.
        if (! $this->codes->hasActiveCode($email)) {
            $message = 'This code has expired or was never sent. Request a new code.';

            return response()->json([
                'success' => false,
                'message' => $message,
                'errors' => ['otp_code' => [$message]],
            ], 422);
        }

        if (! $this->codes->verify($email, $request->string('otp_code')->toString())) {
            if ($this->codes->isLockedOut($email)) {
                return $this->lockedOut($email);
            }

            $remaining = $this->codes->remainingAttempts($email);

            return response()->json([
                'success' => false,
                'message' => "Invalid or expired code. {$remaining} attempt(s) remaining.",
                'errors' => ['otp_code' => ["Invalid or expired code. {$remaining} attempt(s) remaining."]],
                'attempts_remaining' => $remaining,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Email verified. You can finish creating your account.',
        ]);
    }

    private function wait(int $seconds): string
    {
        if ($seconds >= 3600) {
            $hours = (int) ceil($seconds / 3600);

            return $hours.' hour'.($hours === 1 ? '' : 's');
        }
        $minutes = (int) max(1, ceil($seconds / 60));

        return $minutes.' minute'.($minutes === 1 ? '' : 's');
    }

    private function lockedOut(string $email): JsonResponse
    {
        $seconds = $this->codes->lockoutSecondsRemaining($email);
        $minutes = (int) max(1, ceil($seconds / 60));

        return response()->json([
            'success' => false,
            'message' => "Too many failed attempts. Please try again in {$minutes} minute(s).",
            'retry_after' => $seconds,
        ], 429);
    }
}
