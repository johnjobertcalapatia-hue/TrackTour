<?php

namespace App\Services;

use App\Exceptions\OtpDeliveryException;
use App\Mail\EmailVerificationOtpMail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/**
 * The emailed code every self-registration (tourist, business owner, rider)
 * must enter before an account is created. The code is bound to the email
 * address it was sent to, so a correct code proves the applicant can read
 * that inbox: no user row, profile or uploaded ID is written until then.
 *
 * Codes are six digits, stored hashed in the cache and never returned by the
 * API. {@see self::verifyAndConsume()} is the single-use boundary that
 * registration goes through; {@see self::verify()} is a non-consuming check
 * the forms use to confirm the code before the final submit.
 */
class RegistrationEmailCodeService
{
    public const TTL_MINUTES = 10;

    public const RESEND_COOLDOWN_SECONDS = 60;

    public const MAX_ATTEMPTS = 5;

    public const LOCKOUT_MINUTES = 15;

    /** Codes one email address may receive per day. */
    public const DAILY_SENDS_PER_EMAIL = 5;

    /** Codes one IP address may request per day (any email). */
    public const DAILY_SENDS_PER_IP = 20;

    /**
     * Email a new code when the resend window is open. Returns 0 when a code
     * was sent, otherwise the seconds until another may be requested.
     *
     * @throws OtpDeliveryException when the mail transport refuses the message
     */
    public function send(string $email): int
    {
        $email = self::normalize($email);
        $cooldownKey = $this->key($email, 'resend');
        $cooldownLock = Cache::lock($cooldownKey.':lock', 10);

        if (! $cooldownLock->get()) {
            return 1;
        }

        try {
            if ($this->isLockedOut($email)) {
                return $this->lockoutSecondsRemaining($email);
            }

            $sentAt = Cache::get($cooldownKey);
            if (is_numeric($sentAt) && (int) $sentAt - now()->timestamp > 0) {
                return (int) $sentAt - now()->timestamp;
            }

            $code = $this->issue($email);

            try {
                Mail::to($email)->send(new EmailVerificationOtpMail($code));
            } catch (\Throwable $e) {
                // The code never reached the inbox: discard it so it cannot be
                // guessed, and let the caller answer with a clear message.
                Cache::forget($this->key($email));
                report($e);

                throw new OtpDeliveryException('The verification code could not be emailed.', 0, $e);
            }

            Cache::put(
                $cooldownKey,
                now()->addSeconds(self::RESEND_COOLDOWN_SECONDS)->timestamp,
                now()->addSeconds(self::RESEND_COOLDOWN_SECONDS),
            );

            return 0;
        } finally {
            $cooldownLock->release();
        }
    }

    /**
     * Store a fresh code for the address and return it, without mailing it.
     * {@see self::send()} is the only production caller; tests use it to get
     * a known code.
     */
    public function issue(string $email): string
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $email = self::normalize($email);
        Cache::put($this->key($email), Hash::make($code), now()->addMinutes(self::TTL_MINUTES));
        // A new code is a new challenge: it may be used with a new number.
        Cache::forget($this->key($email, 'mobile'));

        // A new code deliberately leaves the failed-attempt counter alone, so
        // requesting codes cannot be used to reset the attempt limit.
        return $code;
    }

    /**
     * Tie this address's current code to the mobile number the first SMS goes
     * to (Stage 9 follow-up, S9-1). True when the code is now tied to $mobile
     * or already was; false when it is tied to another number, so one email
     * code cannot be used to text many numbers. Atomic (Cache::add), so two
     * requests with different numbers cannot both win. A new email code
     * ({@see self::issue()}) clears the tie.
     */
    public function bindMobile(string $email, string $mobile): bool
    {
        $key = $this->key(self::normalize($email), 'mobile');

        if (Cache::add($key, $mobile, now()->addMinutes(self::TTL_MINUTES))) {
            return true;
        }

        return Cache::get($key) === $mobile;
    }

    /** The number this address's current code is tied to, if any. */
    public function boundMobile(string $email): ?string
    {
        $bound = Cache::get($this->key(self::normalize($email), 'mobile'));

        return is_string($bound) ? $bound : null;
    }

    /** Whether a code was issued for this address and is still live. */
    public function hasActiveCode(string $email): bool
    {
        return is_string(Cache::get($this->key(self::normalize($email))));
    }

    /**
     * Check a code without consuming it. A wrong code counts as a failed
     * attempt, but only while a code is live: guesses against an address that
     * has no code cannot lock it, so nobody can block someone else's sign-up
     * before they have even asked for a code.
     */
    public function verify(string $email, string $code): bool
    {
        $email = self::normalize($email);

        if ($this->isLockedOut($email)) {
            return false;
        }

        $stored = Cache::get($this->key($email));

        if (! is_string($stored)) {
            return false;
        }

        if (! preg_match('/^\d{6}$/', $code) || ! Hash::check($code, $stored)) {
            $this->recordFailure($email);

            return false;
        }

        Cache::forget($this->key($email, 'attempts'));

        return true;
    }

    /**
     * Check a code and remove it, so it cannot be used for a second account.
     */
    public function verifyAndConsume(string $email, string $code): bool
    {
        $email = self::normalize($email);
        $lock = Cache::lock($this->key($email).':lock', 10);

        if (! $lock->get()) {
            return false;
        }

        try {
            if (! $this->verify($email, $code)) {
                return false;
            }

            $this->forget($email);

            return true;
        } finally {
            $lock->release();
        }
    }

    /** Remove the code once used, with its attempt count, cooldown and number. */
    public function forget(string $email): void
    {
        $email = self::normalize($email);
        Cache::forget($this->key($email));
        Cache::forget($this->key($email, 'attempts'));
        Cache::forget($this->key($email, 'resend'));
        Cache::forget($this->key($email, 'mobile'));
    }

    /**
     * Run $callback while holding this address's code lock (the same lock
     * verifyAndConsume() uses); null when another request holds it.
     */
    public function withLock(string $email, \Closure $callback): mixed
    {
        $lock = Cache::lock($this->key(self::normalize($email)).':lock', 10);

        if (! $lock->get()) {
            return null;
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    public function isLockedOut(string $email): bool
    {
        return Cache::has($this->key(self::normalize($email), 'lockout'));
    }

    public function lockoutSecondsRemaining(string $email): int
    {
        $until = Cache::get($this->key(self::normalize($email), 'lockout'));

        return is_numeric($until) ? max(0, (int) $until - now()->timestamp) : 0;
    }

    public function remainingAttempts(string $email): int
    {
        $email = self::normalize($email);

        if ($this->isLockedOut($email)) {
            return 0;
        }

        return max(0, self::MAX_ATTEMPTS - (int) Cache::get($this->key($email, 'attempts'), 0));
    }

    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private function recordFailure(string $email): void
    {
        $attemptsKey = $this->key($email, 'attempts');
        $attempts = (int) Cache::get($attemptsKey, 0) + 1;

        if ($attempts >= self::MAX_ATTEMPTS) {
            $until = now()->addMinutes(self::LOCKOUT_MINUTES);
            Cache::put($this->key($email, 'lockout'), $until->timestamp, $until);
            Cache::forget($attemptsKey);
            // Invalidate the code too, so the lockout cannot be waited out
            // with the same code still live.
            Cache::forget($this->key($email));
            Cache::forget($this->key($email, 'mobile'));

            return;
        }

        Cache::put($attemptsKey, $attempts, now()->addMinutes(self::LOCKOUT_MINUTES));
    }

    private function key(string $email, ?string $suffix = null): string
    {
        // Hash the address so raw emails never appear as cache keys.
        $base = 'registration-code:'.hash('sha256', $email);

        return $suffix === null ? $base : "{$base}:{$suffix}";
    }
}
