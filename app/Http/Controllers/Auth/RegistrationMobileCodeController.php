<?php

namespace App\Http\Controllers\Auth;

use App\Exceptions\SmsRateLimitedException;
use App\Exceptions\SmsUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\GmailAddress;
use App\Services\MobileVerificationCodeService;
use App\Services\RegistrationEmailCodeService;
use App\Support\PhilippineMobile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

/**
 * Step two of every self-registration (Stage 9): text a code to the mobile
 * number. An SMS costs money, so one is sent only after the email code has
 * been confirmed (non-consuming check) and the number passes the format and
 * uniqueness rules for the role. The account is created by /register, and
 * only with both codes.
 */
class RegistrationMobileCodeController extends Controller
{
    public function __construct(
        private MobileVerificationCodeService $mobileCodes,
        private RegistrationEmailCodeService $emailCodes,
    ) {}

    public function send(Request $request): JsonResponse
    {
        $request->merge([
            'email' => RegistrationEmailCodeService::normalize((string) $request->input('email')),
            'mobile_number' => PhilippineMobile::normalize((string) $request->input('mobile_number')),
        ]);
        $role = (string) $request->input('role');

        $emailRules = ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')];
        if ($role === User::ROLE_TOURIST) {
            $emailRules[] = new GmailAddress;
        }

        $request->validate([
            'role' => ['required', 'string', Rule::in(User::REGISTRABLE_ROLES)],
            'email' => $emailRules,
            'otp_code' => ['required', 'string', 'regex:/^\d{6}$/'],
            'mobile_number' => [
                'bail', 'required', 'string', 'regex:'.PhilippineMobile::PATTERN,
                function ($attribute, $value, $fail) use ($role) {
                    $scope = $role === User::ROLE_RIDER ? null : $role;
                    if (PhilippineMobile::isTaken((string) $value, $scope)) {
                        $fail(match ($scope) {
                            User::ROLE_TOURIST => 'This mobile number is already registered to a tourist account.',
                            User::ROLE_BUSINESS_OWNER => 'This mobile number is already registered to a business owner account.',
                            default => 'This mobile number is already registered.',
                        });
                    }
                },
            ],
        ], [
            'email.unique' => 'This email is already registered.',
            'otp_code.regex' => 'Enter the 6-digit code from the email.',
            'mobile_number.regex' => 'Enter a valid Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX).',
        ]);

        $email = $request->string('email')->toString();
        $mobile = $request->string('mobile_number')->toString();

        // The email must be proven first (the code is checked, not used up).
        if ($this->emailCodes->isLockedOut($email)) {
            return $this->tooMany('Too many failed attempts on the email code. Please try again later.', $this->emailCodes->lockoutSecondsRemaining($email));
        }
        if (! $this->emailCodes->hasActiveCode($email) || ! $this->emailCodes->verify($email, $request->string('otp_code')->toString())) {
            // F2: the wrong code that triggers the lock says so at once.
            if ($this->emailCodes->isLockedOut($email)) {
                return $this->tooMany('Too many failed attempts on the email code. Please try again later.', $this->emailCodes->lockoutSecondsRemaining($email));
            }
            $message = 'Your email code is invalid or has expired. Request a new email code.';

            return response()->json(['success' => false, 'message' => $message, 'errors' => ['otp_code' => [$message]]], 422);
        }

        // S9-1: one email code verifies one number. Using another number needs
        // a new email code, so a single code cannot text many numbers.
        $bound = $this->emailCodes->boundMobile($email);
        if ($bound !== null && $bound !== $mobile) {
            return $this->otherNumber();
        }

        if ($this->mobileCodes->isLockedOut($mobile)) {
            return $this->tooMany('Too many failed attempts on this number. Please try again later.', $this->mobileCodes->lockoutSecondsRemaining($mobile));
        }

        $limits = [
            'registration-mobile-code:hour:number:'.hash('sha256', $mobile) => [MobileVerificationCodeService::HOURLY_SENDS_PER_NUMBER, 3600, 'Too many SMS codes requested this hour. Please try again later.'],
            'registration-mobile-code:day:number:'.hash('sha256', $mobile) => [MobileVerificationCodeService::DAILY_SENDS_PER_NUMBER, 86400, 'Too many SMS codes requested today. Please try again later.'],
            'registration-mobile-code:day:email:'.hash('sha256', $email) => [MobileVerificationCodeService::DAILY_SENDS_PER_EMAIL, 86400, 'Too many SMS codes requested for this email today. Please try again later.'],
            'registration-mobile-code:day:ip:'.$request->ip() => [MobileVerificationCodeService::DAILY_SENDS_PER_IP, 86400, 'Too many SMS codes requested today. Please try again later.'],
        ];
        foreach ($limits as $key => [$max, $decay, $message]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return $this->tooMany($message, RateLimiter::availableIn($key));
            }
        }

        // Tie the email code to this number now (atomic), so two parallel
        // requests with different numbers cannot both send.
        if (! $this->emailCodes->bindMobile($email, $mobile)) {
            return $this->otherNumber();
        }

        try {
            $retryAfter = $this->mobileCodes->send($mobile);
        } catch (SmsRateLimitedException $e) {
            $minutes = (int) max(1, ceil($e->retryAfter / 60));

            return $this->tooMany("Many verification texts are being sent right now. Please try again in {$minutes} minute(s).", $e->retryAfter);
        } catch (SmsUnavailableException) {
            return response()->json([
                'success' => false,
                'message' => 'Mobile verification is temporarily unavailable. Please try again later.',
            ], 503);
        }

        if ($retryAfter === 0) {
            foreach ($limits as $key => [$max, $decay]) {
                RateLimiter::hit($key, $decay);
            }
        }

        return response()->json([
            'success' => true,
            'message' => $retryAfter > 0
                ? 'An SMS code was sent recently. Check your messages before requesting another.'
                : 'A 6-digit code was sent by SMS to '.self::masked($mobile).'.',
            'data' => [
                'mobile_number' => self::masked($mobile),
                'retry_after' => $retryAfter > 0 ? $retryAfter : MobileVerificationCodeService::RESEND_COOLDOWN_SECONDS,
                'expires_in_minutes' => MobileVerificationCodeService::TTL_MINUTES,
            ],
        ]);
    }

    /** Non-consuming check; /register uses the code up. */
    public function verify(Request $request): JsonResponse
    {
        $request->merge(['mobile_number' => PhilippineMobile::normalize((string) $request->input('mobile_number'))]);
        $request->validate([
            'mobile_number' => ['required', 'string', 'regex:'.PhilippineMobile::PATTERN],
            'mobile_otp_code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ], [
            'mobile_otp_code.regex' => 'Enter the 6-digit code from the SMS.',
        ]);

        $mobile = $request->string('mobile_number')->toString();

        if ($this->mobileCodes->isLockedOut($mobile)) {
            return $this->tooMany('Too many failed attempts on this number. Please try again later.', $this->mobileCodes->lockoutSecondsRemaining($mobile));
        }

        if (! $this->mobileCodes->hasActiveCode($mobile)) {
            $message = 'This SMS code has expired or was never sent. Request a new code.';

            return response()->json(['success' => false, 'message' => $message, 'errors' => ['mobile_otp_code' => [$message]]], 422);
        }

        if (! $this->mobileCodes->verify($mobile, $request->string('mobile_otp_code')->toString())) {
            if ($this->mobileCodes->isLockedOut($mobile)) {
                return $this->tooMany('Too many failed attempts on this number. Please try again later.', $this->mobileCodes->lockoutSecondsRemaining($mobile));
            }
            $remaining = $this->mobileCodes->remainingAttempts($mobile);
            $message = "Invalid or expired SMS code. {$remaining} attempt(s) remaining.";

            return response()->json([
                'success' => false,
                'message' => $message,
                'errors' => ['mobile_otp_code' => [$message]],
                'attempts_remaining' => $remaining,
            ], 422);
        }

        return response()->json(['success' => true, 'message' => 'Mobile number verified. You can finish creating your account.']);
    }

    /** 0917•••4567: enough for the person to recognise the number. */
    public static function masked(string $mobile): string
    {
        return substr($mobile, 0, 4).'•••'.substr($mobile, -4);
    }

    /** 422 on otp_code: the forms then ask for a new email code (S9-1). */
    private function otherNumber(): JsonResponse
    {
        $message = 'This email code was already used for a different mobile number. To use a new number, request a new email code.';

        return response()->json(['success' => false, 'message' => $message, 'errors' => ['otp_code' => [$message]]], 422);
    }

    private function tooMany(string $message, int $seconds): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, 'retry_after' => $seconds], 429);
    }
}
