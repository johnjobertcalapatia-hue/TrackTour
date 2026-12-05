<?php

namespace App\Support;

use App\Models\User;
use App\Models\UserProfile;

/**
 * Philippine mobile numbers as registration accepts them: 09XXXXXXXXX or
 * +639XXXXXXXXX (spaces, dashes, dots and brackets allowed while typing).
 * Accepted numbers are stored in one form, 09XXXXXXXXX, so duplicates are
 * caught however the number was typed.
 */
final class PhilippineMobile
{
    /** The stored form, checked after {@see self::normalize()}. */
    public const PATTERN = '/^09\d{9}$/';

    public const FORMAT_MESSAGE = 'Enter a valid Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX).';

    /**
     * 09XXXXXXXXX for a valid number. Anything else comes back with only the
     * separators removed, so it fails {@see self::PATTERN}.
     */
    public static function normalize(?string $number): ?string
    {
        if ($number === null) {
            return null;
        }

        $compact = preg_replace('/[\s\-.()]/', '', trim($number)) ?? '';

        if (preg_match('/^\+639\d{9}$/', $compact)) {
            return '0'.substr($compact, 3);
        }

        return $compact;
    }

    /**
     * Whether a profile already uses this (normalized) number. Stored numbers
     * are compared in normalized form too, because older rows may be saved as
     * +639… or with spaces or dashes. With a role, only accounts with that
     * role count. $ignoreUserId leaves out the account being edited.
     */
    public static function isTaken(string $normalized, ?string $role = null, ?int $ignoreUserId = null): bool
    {
        return UserProfile::query()
            ->when($ignoreUserId !== null, fn ($query) => $query->where('user_id', '!=', $ignoreUserId))
            ->whereRaw(
                "REPLACE(REPLACE(REPLACE(REPLACE(mobile_number, ' ', ''), '-', ''), '.', ''), '+63', '0') = ?",
                [$normalized],
            )
            ->when($role !== null, fn ($query) => $query->whereHas('user', fn ($user) => $user->where('role', $role)))
            ->exists();
    }

    /**
     * Which accounts a number must not be shared with (D3): a rider's number
     * is unique across all accounts (null = every role), a tourist's or
     * business owner's within its own role. false: no duplicate rule has been
     * decided for the role (staff, Tourism Office), so only the format is
     * checked.
     */
    public static function duplicateScope(?string $role): string|false|null
    {
        return match ($role) {
            User::ROLE_RIDER => null,
            User::ROLE_TOURIST, User::ROLE_BUSINESS_OWNER => $role,
            default => false,
        };
    }

    /**
     * Self-registration (user decision 2026-12-05, "one number, one account"):
     * a number already on any account, whatever its role, cannot sign up
     * again. Replaces D3's per-role rule for new sign-ups only; existing
     * accounts that already share a number, and profile edits, are unchanged.
     */
    public static function takenForSignUp(string $normalized): bool
    {
        return self::isTaken($normalized, null);
    }

    public const SIGN_UP_TAKEN_MESSAGE = 'This mobile number is already registered.';

    public static function takenMessage(?string $scope): string
    {
        return match ($scope) {
            User::ROLE_TOURIST => 'This mobile number is already registered to a tourist account.',
            User::ROLE_BUSINESS_OWNER => 'This mobile number is already registered to a business owner account.',
            default => 'This mobile number is already registered.',
        };
    }
}
