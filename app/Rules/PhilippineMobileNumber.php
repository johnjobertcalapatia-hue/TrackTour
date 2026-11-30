<?php

namespace App\Rules;

use App\Models\User;
use App\Support\PhilippineMobile;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A mobile number typed on a profile or account form (Stage 9 follow-up,
 * S9-2): the registration format (09XXXXXXXXX or +639XXXXXXXXX) and the D3
 * duplicate rule for the account's role, leaving out the account itself.
 *
 * A number that is unchanged (same digits as the one stored) passes as is,
 * so an older account with a legacy or shared number can still save its other
 * details; D3 forbids changing those accounts automatically. Store the value
 * through {@see PhilippineMobile::normalize()}.
 */
final class PhilippineMobileNumber implements ValidationRule
{
    public function __construct(
        private ?string $role,
        private ?int $ignoreUserId = null,
        private ?string $current = null,
    ) {}

    /** For an existing account: its role, its own row ignored, its current number. */
    public static function forUser(User $user): self
    {
        return new self($user->role, $user->id, $user->profile?->mobile_number);
    }

    /** For an account being created with this role. */
    public static function forNewAccount(string $role): self
    {
        return new self($role);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $normalized = (string) PhilippineMobile::normalize((string) $value);

        if ($this->current !== null && $normalized === PhilippineMobile::normalize($this->current)) {
            return;
        }

        if (! preg_match(PhilippineMobile::PATTERN, $normalized)) {
            $fail(PhilippineMobile::FORMAT_MESSAGE);

            return;
        }

        $scope = PhilippineMobile::duplicateScope($this->role);
        if ($scope !== false && PhilippineMobile::isTaken($normalized, $scope, $this->ignoreUserId)) {
            $fail(PhilippineMobile::takenMessage($scope));
        }
    }
}
