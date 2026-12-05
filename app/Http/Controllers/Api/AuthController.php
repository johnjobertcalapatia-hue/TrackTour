<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Exceptions\TouristEmailVerificationDeliveryException;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Exceptions\OtpDeliveryException;
use App\Models\Barangay;
use App\Models\User;
use App\Services\DeliveryService;
use App\Services\EmailVerificationOtpService;
use App\Services\MobileVerificationCodeService;
use App\Services\RegistrationEmailCodeService;
use App\Services\TouristEmailVerificationLinkService;
use App\Services\UserService;
use App\Support\PhilippineMobile;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(
        private UserService $userService,
        private DeliveryService $deliveryService,
        private RegistrationEmailCodeService $registrationCodes,
        private MobileVerificationCodeService $mobileCodes,
        private EmailVerificationOtpService $emailVerificationOtpService,
        private TouristEmailVerificationLinkService $touristEmailVerificationLinkService,
    ) {}

    /**
     * 429 while the email or the number is locked after too many wrong codes
     * (checked before the codes, and again right after a wrong one: F2).
     */
    private function codeLockout(string $email, string $mobile): ?JsonResponse
    {
        if ($this->registrationCodes->isLockedOut($email)) {
            $seconds = $this->registrationCodes->lockoutSecondsRemaining($email);
            $message = 'Too many failed attempts. Please try again in ';
        } elseif ($this->mobileCodes->isLockedOut($mobile)) {
            $seconds = $this->mobileCodes->lockoutSecondsRemaining($mobile);
            $message = 'Too many failed attempts on the SMS code. Please try again in ';
        } else {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => $message.(int) max(1, ceil($seconds / 60)).' minute(s).',
            'retry_after' => $seconds,
        ], 429);
    }

    public function register(RegisterRequest $request): JsonResponse
    {
        // Every self-registration must prove the email AND the mobile number:
        // the emailed code (/auth/registration-code) and the SMS code
        // (/auth/registration-mobile-code) are both checked here, under both
        // locks, before anything is written. Both are used up only when both
        // are right, so a wrong SMS code never burns the email code. A missing,
        // wrong, expired or already-used code, or a code sent to a different
        // address or number, creates no user, profile or file.
        $email = (string) $request->email;
        $mobile = (string) $request->mobile_number;

        if ($locked = $this->codeLockout($email, $mobile)) {
            return $locked;
        }

        $checked = $this->registrationCodes->withLock($email, fn () => $this->mobileCodes->withLock($mobile, function () use ($email, $mobile, $request) {
            // S9-1: an email code already tied to one number (by the SMS step)
            // cannot finish a sign-up with another number.
            $bound = $this->registrationCodes->boundMobile($email);
            $emailOk = $this->registrationCodes->verify($email, (string) $request->otp_code);
            $mobileOk = ($bound === null || $bound === $mobile)
                && $this->mobileCodes->verify($mobile, (string) $request->mobile_otp_code);

            if ($emailOk && $mobileOk) {
                $this->registrationCodes->forget($email);
                $this->mobileCodes->forget($mobile);
            }

            return [$emailOk, $mobileOk];
        }));

        // null: another request holds a lock (a concurrent attempt) — refuse
        // without counting it as a wrong guess.
        [$emailOk, $mobileOk] = $checked ?? [false, false];

        if (! $emailOk || ! $mobileOk) {
            // F2: when this wrong code is the one that locks the email or the
            // number, say so now instead of "invalid or expired".
            if ($checked !== null && ($locked = $this->codeLockout($email, $mobile))) {
                return $locked;
            }

            $errors = [];
            if (! $emailOk) {
                $errors['otp_code'] = ['The verification code is invalid or has expired. Please request a new code.'];
            }
            if (! $mobileOk && $checked !== null) {
                $errors['mobile_otp_code'] = ['The SMS code is invalid or has expired. Please request a new code.'];
            }

            throw ValidationException::withMessages($errors);
        }

        $storedFiles = [];

        try {
            $user = DB::transaction(function () use ($request, &$storedFiles) {
                $userData = [
                    'email' => $request->email,
                    'password' => Hash::make($request->password),
                    'role' => $request->role,
                    'name' => trim($request->first_name.' '.$request->last_name),
                    // The code above was delivered to this address.
                    'email_verified_at' => now(),
                    // Business owners await document approval; riders complete the
                    // Tourism Office onboarding (appointment, interview, training,
                    // assessment) before activation.
                    'account_status' => in_array($request->role, [User::ROLE_BUSINESS_OWNER, User::ROLE_RIDER], true)
                        ? User::ACCOUNT_STATUS_PENDING
                        : User::ACCOUNT_STATUS_APPROVED,
                ];

                if ($request->role === User::ROLE_RIDER) {
                    $userData['municipality_id'] = (int) $request->municipality_id;
                }

                $user = User::create($userData);

                if ($request->role === User::ROLE_BUSINESS_OWNER) {
                    $barangay = Barangay::where('municipality_id', $request->municipality_id)
                        ->where('name', $request->barangay)
                        ->first();

                    $user->profile()->create([
                        'first_name' => $request->first_name,
                        'middle_name' => $request->middle_name,
                        'last_name' => $request->last_name,
                        'suffix' => $request->suffix,
                        'date_of_birth' => $request->date_of_birth,
                        'sex' => $request->sex,
                        'nationality' => $request->nationality,
                        'mobile_number' => $request->mobile_number,
                        'municipality_id' => $request->municipality_id,
                        'barangay_id' => $barangay?->id,
                        'house_no_street' => $request->house_no_street,
                        'zip_code' => $request->zip_code,
                        'mobile_verified_at' => now(),
                    ]);

                    $store = function (string $field) use ($request, &$storedFiles): ?string {
                        $path = $request->file($field)?->store('ids', 'local');
                        if ($path) {
                            $storedFiles[] = $path;
                        }

                        return $path ?: null;
                    };

                    $user->kyc()->create([
                        'government_id_type' => $request->government_id_type,
                        'government_id_number' => $request->government_id_number,
                        'valid_id_front' => $store('valid_id_front'),
                        'valid_id_back' => $store('valid_id_back'),
                        'selfie_holding_id' => $store('selfie_holding_id'),
                        'tin' => $request->tin,
                        'verification_status' => 'pending',
                    ]);
                } elseif ($request->role === User::ROLE_RIDER) {
                    $user->profile()->create([
                        'first_name' => $request->first_name,
                        'middle_name' => $request->middle_name,
                        'last_name' => $request->last_name,
                        'suffix' => $request->suffix,
                        'date_of_birth' => $request->date_of_birth,
                        'mobile_number' => $request->mobile_number,
                        'municipality_id' => (int) $request->municipality_id,
                        'barangay_id' => (int) $request->barangay_id,
                        'house_no_street' => $request->house_no_street,
                        'zip_code' => $request->zip_code,
                        'mobile_verified_at' => now(),
                    ]);

                    $user->riderDetail()->create([
                        'referral_code' => $request->referral_code,
                        'current_service' => User::SERVICE_FOOD,
                    ]);
                } elseif (in_array($request->role, [User::ROLE_TOURIST, User::ROLE_TOURISM_OFFICE], true)) {
                    $user->profile()->create([
                        'first_name' => $request->first_name,
                        'middle_name' => $request->middle_name,
                        'last_name' => $request->last_name,
                        'date_of_birth' => $request->date_of_birth,
                        'mobile_number' => $request->mobile_number,
                        'mobile_verified_at' => now(),
                    ]);

                    $user->tourist()->create([
                        'first_name' => $request->first_name,
                        'last_name' => $request->last_name,
                        'dob' => $request->date_of_birth,
                        'nationality' => $request->nationality ?? null,
                        'bio' => $request->bio ?? null,
                        'preferences' => $request->preferences ?? null,
                    ]);
                }

                return $user;
            });
        } catch (\Throwable $e) {
            // Nothing was saved: remove ID uploads written before the failure.
            foreach ($storedFiles as $path) {
                Storage::disk('local')->delete($path);
            }

            throw $e;
        }

        event(new Registered($user));

        $token = $user->createToken('api-token')->plainTextToken;

        return $this->createdResponse([
            'user' => UserResource::make($user->load('profile', 'municipality', 'kyc', 'businesses', 'riderDetail')),
            'token' => $token,
        ], 'Registration successful. Your email and mobile number are verified.');
    }

    /**
     * Lightweight, unauthenticated email availability probe used by the
     * registration forms to warn on-type before submit. The authoritative
     * uniqueness check still happens on register (RegisterRequest + DB unique);
     * this endpoint never mutates anything.
     */
    public function checkEmail(Request $request): JsonResponse
    {
        $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);

        // Emails are stored lowercased (RegisterRequest `lowercase` rule).
        $email = Str::lower(trim($request->email));
        $available = ! User::where('email', $email)->exists();

        return response()->json([
            'success' => true,
            'message' => $available ? 'Email is available.' : 'Email is already registered.',
            'data' => [
                'email' => $email,
                'available' => $available,
            ],
        ]);
    }

    /**
     * On-type probe for the sign-up forms (2026-12-05): is this mobile number
     * free? One number, one account: a number already on any account cannot
     * sign up again (same rule as the email-code step, the SMS step and
     * /register). Read-only; the authoritative check still runs later.
     */
    public function checkMobile(Request $request): JsonResponse
    {
        $request->merge(['mobile_number' => PhilippineMobile::normalize((string) $request->input('mobile_number'))]);
        $request->validate([
            'role' => ['required', 'string', Rule::in(User::REGISTRABLE_ROLES)],
            'mobile_number' => ['required', 'string', 'regex:'.PhilippineMobile::PATTERN],
        ], [
            'mobile_number.regex' => PhilippineMobile::FORMAT_MESSAGE,
        ]);

        $mobile = $request->string('mobile_number')->toString();
        $available = ! PhilippineMobile::takenForSignUp($mobile);

        return response()->json([
            'success' => true,
            'message' => $available ? 'Mobile number is available.' : PhilippineMobile::SIGN_UP_TAKEN_MESSAGE,
            'data' => [
                'mobile_number' => $mobile,
                'available' => $available,
                'message' => $available ? null : PhilippineMobile::SIGN_UP_TAKEN_MESSAGE,
            ],
        ]);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $request->authenticate();

        $user = User::where('email', $request->email)->first();

        if (! $user) {
            return $this->unauthorizedResponse('The provided credentials are incorrect.');
        }

        if ($user->requiresEmailVerification()) {
            return response()->json([
                'success' => false,
                'message' => 'Please verify your email address before logging in.',
                'email_verified' => false,
                'requires_verification' => true,
            ], 403);
        }

        // Staff Management Stage 1: a pending, suspended, deactivated or
        // removed staff account gets no token, even with the right password.
        $staffAccess = app(\App\Services\StaffAccess::class);
        if ($reason = $staffAccess->loginBlockReason($user)) {
            return $this->forbiddenResponse($reason);
        }
        if ($staff = $staffAccess->activeStaff($user)) {
            $staff->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->save();
        }

        $token = $user->createToken('api-token')->plainTextToken;

        return $this->successResponse([
            'user' => UserResource::make($user->load('profile', 'municipality', 'kyc', 'businesses', 'riderDetail')),
            'token' => $token,
        ], 'Login successful.');
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user) {
            if ($user->role === User::ROLE_RIDER) {
                // A mid-trip rider must stay online for the WHOLE trip (the
                // toggle's own guard already enforces this). Logging out must
                // never clobber that state: a rider dropped to 'offline' while
                // still bound to a live delivery then logs back in to a grey
                // "Go Online" button whose tap is rejected by the trip guard.
                if (! $this->deliveryService->riderHasActiveTrip($user)) {
                    $user->riderDetail()->updateOrCreate(
                        ['user_id' => $user->id],
                        [
                            'rider_status' => User::RIDER_STATUS_OFFLINE,
                            'rider_status_updated_at' => now(),
                        ]
                    );
                }
            }

            $token = $user->currentAccessToken();
            if ($token) {
                $token->delete();
            } elseif ($request->bearerToken()) {
                \Laravel\Sanctum\PersonalAccessToken::where('token', hash('sha256', $request->bearerToken()))->delete();
            }
        }

        return $this->successResponse(null, 'Logged out successfully.');
    }

    public function user(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return $this->unauthorizedResponse('Unauthenticated.');
        }

        return $this->successResponse(
            UserResource::make($user->load('profile.municipality', 'municipality', 'kyc', 'businesses', 'riderDetail'))
        );
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => 'required|email']);

        $user = User::where('email', $request->email)->first();

        if (! $user) {
            return $this->successResponse(null, 'If an account exists with that email, a password reset link has been sent.');
        }

        $token = Str::random(64);

        \DB::table('password_resets')->updateOrInsert(
            ['email' => $user->email],
            [
                'token' => Hash::make($token),
                'created_at' => now(),
            ]
        );

        $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');
        $resetUrl = $frontendUrl.'/reset-password?token='.$token.'&email='.urlencode($user->email);

        try {
            Mail::to($user->email)->send(new \App\Mail\ResetPasswordMail($user->name ?? 'User', $resetUrl));
        } catch (\Throwable $e) {
            \DB::table('password_resets')->where('email', $user->email)->delete();
            report($e);

            return $this->errorResponse('Password reset email could not be sent. Please try again later.', 503);
        }

        return $this->successResponse(null, 'If an account exists with that email, a password reset link has been sent.');
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'token' => 'required',
            'email' => 'required|email',
            // Same strength policy as registration (AppServiceProvider Password::defaults()).
            'password' => ['required', 'confirmed', \Illuminate\Validation\Rules\Password::defaults()],
        ]);

        $record = \DB::table('password_resets')
            ->where('email', $request->email)
            ->first();

        if (! $record || ! Hash::check($request->token, $record->token)) {
            return $this->errorResponse('Invalid or expired reset token.', 422);
        }

        // Links expire after config('auth.passwords.users.expire') minutes (60).
        // Compare timestamps, not now()->diffInMinutes($created): on Carbon 3
        // that difference is negative for a past time, so links never expired.
        $expiresAt = \Illuminate\Support\Carbon::parse($record->created_at)->addMinutes((int) config('auth.passwords.users.expire', 60));
        if (now()->greaterThan($expiresAt)) {
            \DB::table('password_resets')->where('email', $request->email)->delete();
            return $this->errorResponse('Reset token has expired. Please request a new one.', 422);
        }

        $user = User::where('email', $request->email)->first();
        if (! $user) {
            return $this->errorResponse('User not found.', 422);
        }

        $user->forceFill([
            'password' => Hash::make($request->password),
            'remember_token' => Str::random(60),
        ])->save();

        \DB::table('password_resets')->where('email', $request->email)->delete();

        // Sign the account out everywhere: a token or session issued with the
        // old password must not survive the reset.
        \App\Support\SignOutEverywhere::user($user);

        return $this->successResponse(null, 'Password has been reset successfully.');
    }

    public function sendVerificationEmail(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return $this->successResponse(
                ['retry_after' => 0],
                'Email already verified.',
            );
        }

        if ($this->emailVerificationOtpService->isLockedOut($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Too many failed attempts. Please try again later.',
                'retry_after' => $this->emailVerificationOtpService->lockoutSecondsRemaining($user),
            ], 429);
        }

        try {
            $retryAfter = $this->emailVerificationOtpService->send($user);
        } catch (OtpDeliveryException $e) {
            return $this->errorResponse('The verification code could not be emailed. Please try again later.', 503);
        }

        return $this->successResponse(
            ['retry_after' => $retryAfter],
            $retryAfter > 0
                ? 'A verification code was recently sent. Check your inbox before requesting another.'
                : 'A verification code has been sent to your email address.',
        );
    }

    public function resendTouristVerificationLink(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);
        $email = Str::lower(trim($validated['email']));

        if (str_ends_with($email, '@gmail.com')) {
            $user = User::where('email', $email)
                ->where('role', User::ROLE_TOURIST)
                ->first();

            if ($user && ! $user->hasVerifiedEmail()) {
                try {
                    $this->touristEmailVerificationLinkService->send($user);
                } catch (TouristEmailVerificationDeliveryException) {
                    return $this->errorResponse('The verification link could not be emailed. Please try again later.', 503);
                }
            }
        }

        return $this->successResponse(
            null,
            'If an unverified tourist account exists for that Gmail address, a verification link will be sent.',
        );
    }

    public function verifyTouristEmail(Request $request, int $id, string $hash): RedirectResponse
    {
        $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:3000'), '/');
        $invalidUrl = $frontendUrl.'/verify-email?mode=link&verified=0';

        if (! $request->hasValidSignature()) {
            return redirect()->away($invalidUrl);
        }

        $user = User::find($id);
        if (! $user
            || $user->role !== User::ROLE_TOURIST
            || ! hash_equals(sha1($user->email), $hash)) {
            return redirect()->away($invalidUrl);
        }

        if (! $user->hasVerifiedEmail() && $user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        return redirect()->away($frontendUrl.'/verify-email?mode=link&verified=1');
    }

    public function verifyEmailOtp(Request $request): JsonResponse
    {
        $request->validate([
            'otp_code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ]);

        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return $this->successResponse(null, 'Email already verified.');
        }

        if ($this->emailVerificationOtpService->isLockedOut($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Too many failed attempts. Please try again later.',
                'retry_after' => $this->emailVerificationOtpService->lockoutSecondsRemaining($user),
            ], 429);
        }

        if ($this->emailVerificationOtpService->verifyAndConsume($user, $request->string('otp_code')->toString())) {
            event(new Verified($user));

            return $this->successResponse([
                'email_verified_at' => $user->fresh()->email_verified_at,
            ], 'Email verified successfully.');
        }

        if ($this->emailVerificationOtpService->isLockedOut($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Too many failed attempts. Please try again later.',
                'retry_after' => $this->emailVerificationOtpService->lockoutSecondsRemaining($user),
            ], 429);
        }

        $remaining = $this->emailVerificationOtpService->remainingAttempts($user);

        return response()->json([
            'success' => false,
            'message' => "Invalid or expired verification code. {$remaining} attempt(s) remaining.",
            'attempts_remaining' => $remaining,
        ], 422);
    }

    public function confirmPassword(Request $request): JsonResponse
    {
        $request->validate([
            'password' => 'required',
        ]);

        if (! Hash::check($request->password, $request->user()->password)) {
            return $this->errorResponse('The provided password does not match.', 422);
        }

        return $this->successResponse(null, 'Password confirmed.');
    }
}
