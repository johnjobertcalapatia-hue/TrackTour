<?php

namespace App\Services;

use App\Exceptions\SmsUnavailableException;
use App\Services\Sms\SmsSender;
use App\Support\PhilippineMobile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

/**
 * The SMS code every self-registration must enter, after its email code
 * (Stage 9). The code is bound to the number it was sent to, so a correct
 * code proves the applicant holds that phone. No account is saved before both
 * the email and the SMS code are right.
 *
 * Same shape and rules as {@see RegistrationEmailCodeService}, so Stage 10 can
 * merge both into one purpose-based code service: six digits, stored hashed,
 * single use, guesses only count while a code is live, five wrong guesses lock
 * the number for 15 minutes and discard its code.
 */
class MobileVerificationCodeService
{
    public const PURPOSE = 'registration';

    public const TTL_MINUTES = 5;

    public const RESEND_COOLDOWN_SECONDS = 60;

    public const HOURLY_SENDS_PER_NUMBER = 3;

    public const DAILY_SENDS_PER_NUMBER = 5;

    public const DAILY_SENDS_PER_IP = 10;

    /** SMS one email address may trigger per day, any number (S9-1). */
    public const DAILY_SENDS_PER_EMAIL = 3;

    public const MAX_ATTEMPTS = 5;

    public const LOCKOUT_MINUTES = 15;

    public function __construct(private SmsSender $sms) {}

    /**
     * Text a new code when the resend window is open. Returns 0 when sent,
     * otherwise the seconds until another may be requested.
     *
     * @throws SmsUnavailableException when the SMS cannot be sent (no code is kept)
     */
    public function send(string $mobile): int
    {
        $mobile = self::normalize($mobile);
        $cooldownKey = $this->key($mobile, 'resend');
        $cooldownLock = Cache::lock($cooldownKey.':lock', 10);

        if (! $cooldownLock->get()) {
            return 1;
        }

        try {
            if ($this->isLockedOut($mobile)) {
                return $this->lockoutSecondsRemaining($mobile);
            }

            $sentAt = Cache::get($cooldownKey);
            if (is_numeric($sentAt) && (int) $sentAt - now()->timestamp > 0) {
                return (int) $sentAt - now()->timestamp;
            }

            $code = $this->issue($mobile);

            try {
                $this->sms->send('registration_mobile_code', $mobile, self::message($code));
            } catch (SmsUnavailableException $e) {
                Cache::forget($this->key($mobile));

                throw $e;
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

    /** The SMS text: plain, under 160 characters, no link. */
    public static function message(string $code): string
    {
        return "TrackTour code: {$code}. Valid for ".self::TTL_MINUTES.' minutes. Do not share this code.';
    }

    /** Store a fresh code without sending it (send() and tests use this). */
    public function issue(string $mobile): string
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put($this->key(self::normalize($mobile)), Hash::make($code), now()->addMinutes(self::TTL_MINUTES));

        return $code;
    }

    public function hasActiveCode(string $mobile): bool
    {
        return is_string(Cache::get($this->key(self::normalize($mobile))));
    }

    /**
     * Check a code without consuming it. Wrong guesses count only while a code
     * is live.
     */
    public function verify(string $mobile, string $code): bool
    {
        $mobile = self::normalize($mobile);

        if ($this->isLockedOut($mobile)) {
            return false;
        }

        $stored = Cache::get($this->key($mobile));

        if (! is_string($stored)) {
            return false;
        }

        if (! preg_match('/^\d{6}$/', $code) || ! Hash::check($code, $stored)) {
            $this->recordFailure($mobile);

            return false;
        }

        Cache::forget($this->key($mobile, 'attempts'));

        return true;
    }

    /** Remove the code once used, with its attempt count and cooldown. */
    public function forget(string $mobile): void
    {
        $mobile = self::normalize($mobile);
        Cache::forget($this->key($mobile));
        Cache::forget($this->key($mobile, 'attempts'));
        Cache::forget($this->key($mobile, 'resend'));
    }

    /**
     * Run $callback while holding this number's code lock; null when another
     * request holds it.
     */
    public function withLock(string $mobile, \Closure $callback): mixed
    {
        $lock = Cache::lock($this->key(self::normalize($mobile)).':lock', 10);

        if (! $lock->get()) {
            return null;
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    public function isLockedOut(string $mobile): bool
    {
        return Cache::has($this->key(self::normalize($mobile), 'lockout'));
    }

    public function lockoutSecondsRemaining(string $mobile): int
    {
        $until = Cache::get($this->key(self::normalize($mobile), 'lockout'));

        return is_numeric($until) ? max(0, (int) $until - now()->timestamp) : 0;
    }

    public function remainingAttempts(string $mobile): int
    {
        $mobile = self::normalize($mobile);

        if ($this->isLockedOut($mobile)) {
            return 0;
        }

        return max(0, self::MAX_ATTEMPTS - (int) Cache::get($this->key($mobile, 'attempts'), 0));
    }

    public static function normalize(string $mobile): string
    {
        return (string) PhilippineMobile::normalize($mobile);
    }

    private function recordFailure(string $mobile): void
    {
        $attemptsKey = $this->key($mobile, 'attempts');
        $attempts = (int) Cache::get($attemptsKey, 0) + 1;

        if ($attempts >= self::MAX_ATTEMPTS) {
            $until = now()->addMinutes(self::LOCKOUT_MINUTES);
            Cache::put($this->key($mobile, 'lockout'), $until->timestamp, $until);
            Cache::forget($attemptsKey);
            Cache::forget($this->key($mobile));

            return;
        }

        Cache::put($attemptsKey, $attempts, now()->addMinutes(self::LOCKOUT_MINUTES));
    }

    private function key(string $mobile, ?string $suffix = null): string
    {
        $base = 'registration-mobile-code:'.hash('sha256', $mobile);

        return $suffix === null ? $base : "{$base}:{$suffix}";
    }
}
