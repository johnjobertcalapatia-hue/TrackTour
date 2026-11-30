<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\RiderReview;
use App\Models\User;
use App\Notifications\RiderAccountStatusChanged;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Canonical account moderation for business owners and riders, shared by the
 * District Super Admin and the Municipality Tourism Admin. Callers handle
 * authorization and municipality scoping.
 *
 * Decisions: approved | rejected | suspended | reactivated.
 */
class AccountModerationService
{
    public const DECISIONS = ['approved', 'rejected', 'suspended', 'reactivated'];

    public function __construct(private MunicipalScopeService $scope) {}

    public function moderateRider(User $rider, User $actor, string $decision, ?string $remarks = null): User
    {
        $this->assertRole($rider, User::ROLE_RIDER);
        if (in_array($decision, ['approved', 'reactivated'], true)) {
            self::assertRiderVehicleActivatable($rider);
        }
        $rider->update(['account_status' => $this->accountStatusFor($decision)]);

        RiderReview::create([
            'rider_id' => $rider->id,
            'admin_id' => $actor->id,
            'decision' => $decision,
            'remarks' => $remarks,
        ]);

        $description = match ($decision) {
            'approved' => sprintf('Approved rider account (%s).', $rider->email),
            'rejected' => sprintf('Rejected rider account (%s). Remarks: %s', $rider->email, $remarks),
            'suspended' => sprintf('Suspended rider account (%s). Remarks: %s', $rider->email, $remarks),
            'reactivated' => sprintf('Reactivated rider account (%s).', $rider->email),
        };

        ActivityLog::record('rider.'.$decision, $this->scope->auditPrefix($actor).$description, $rider);

        try {
            $rider->notify(new RiderAccountStatusChanged(
                $decision,
                in_array($decision, ['rejected', 'suspended'], true) ? $remarks : null
            ));
        } catch (\Exception $e) {
            // Queue failure is non-blocking
        }

        return $rider->fresh();
    }

    public function moderateBusinessOwner(User $owner, User $actor, string $decision, ?string $remarks = null): User
    {
        $this->assertRole($owner, User::ROLE_BUSINESS_OWNER);
        $owner->update(['account_status' => $this->accountStatusFor($decision)]);

        $owner->approvalRequests()->create([
            'reference_type' => User::class,
            'reference_id' => $owner->id,
            'status' => $decision,
            'remarks' => $remarks ?? ($decision === 'approved' ? 'Account approved by Tourism Office' : null),
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
        ]);

        $verb = ucfirst($decision);
        $description = in_array($decision, ['rejected', 'suspended'], true)
            ? sprintf('%s business owner account (%s). Remarks: %s', $verb, $owner->email, $remarks)
            : sprintf('%s business owner account (%s).', $verb, $owner->email);

        ActivityLog::record('business_owner.'.$decision, $this->scope->auditPrefix($actor).$description, $owner);

        return $owner->fresh();
    }

    /**
     * Registration policy (product owner, 2026-11-30): every path that activates a
     * rider account honours the onboarding activation blocker, not only the
     * onboarding approval. A rider with no service eligibility rows counts as
     * eligible for every service, so a plain account approval would otherwise
     * activate a vehicle whose registration is in process, expired or unverified.
     * Applications from the earlier form have no blocker (unchanged).
     */
    public static function assertRiderVehicleActivatable(User $rider): void
    {
        // Resolved lazily: RiderOnboardingService depends on this service.
        $blocker = app(RiderOnboardingService::class)->activationBlocker($rider->riderDetail()->first());
        if ($blocker !== null) {
            throw ValidationException::withMessages(['vehicle_registration' => $blocker]);
        }
    }

    private function accountStatusFor(string $decision): string
    {
        return match ($decision) {
            'approved', 'reactivated' => User::ACCOUNT_STATUS_APPROVED,
            'rejected' => User::ACCOUNT_STATUS_REJECTED,
            'suspended' => User::ACCOUNT_STATUS_SUSPENDED,
            default => throw new InvalidArgumentException("Unknown moderation decision [{$decision}]."),
        };
    }

    private function assertRole(User $user, string $role): void
    {
        if ($user->role !== $role) {
            throw new InvalidArgumentException("Account {$user->id} is not a {$role}.");
        }
    }
}
