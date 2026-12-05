<?php

namespace App\Services;

use App\Exceptions\BusinessReviewScopeException;
use App\Exceptions\ModerationException;
use App\Models\ActivityLog;
use App\Models\Business;
use App\Models\BusinessDocument;
use App\Models\BusinessStatusLog;
use App\Models\Municipality;
use App\Models\RequiredDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Canonical business approval workflow, shared by the District Super Admin
 * (/admin/businesses) and the Municipality Tourism Admin (/municipal/businesses).
 * Callers are responsible for authorization and municipality scoping.
 *
 * Who reviews an application (2026-12-05): only the Tourism Office of the town
 * the business is in. A Gloria business is approved, rejected and has its
 * documents checked by the Gloria Tourism Office; the Bansud Tourism Office
 * (District Super Admin) reviews Bansud's businesses only. Enforced here, so
 * every caller gets it. Suspending an approved business stays district-wide.
 */
class BusinessModerationService
{
    public function __construct(private MunicipalScopeService $scope) {}

    /**
     * Statuses an approval may start from: a submitted application ('pending',
     * which is also where an approved business goes after the owner edits it)
     * and a suspended business being reinstated. A draft ('under_review', never
     * submitted) or a rejected application (the owner must resubmit) cannot be
     * approved directly.
     */
    public const APPROVABLE_STATUSES = ['pending', 'suspended'];

    /**
     * Whether $actor may review (approve, reject, check documents of) the
     * business: its own town's Tourism Office only.
     */
    public function canReview(?User $actor, Business $business): bool
    {
        return match ($actor?->role) {
            User::ROLE_BANSUD_TOURISM_OFFICE => (bool) $this->town($business)?->isHome(),
            User::ROLE_TOURISM_OFFICE => $this->scope->coversBusiness($actor, $business),
            default => false,
        };
    }

    /** "Gloria Tourism Office": the office that reviews this business. */
    public function reviewingOffice(Business $business): string
    {
        $name = $this->town($business)?->name;

        return $name ? "{$name} Tourism Office" : 'the Tourism Office of its town';
    }

    /** @throws BusinessReviewScopeException */
    public function assertCanReview(User $actor, Business $business): void
    {
        if (! $this->canReview($actor, $business)) {
            $town = $this->town($business)?->name;
            throw new BusinessReviewScopeException($town
                ? "Only the {$town} Tourism Office can review businesses located in {$town}."
                : 'Only the Tourism Office of the town the business is in can review it.');
        }
    }

    private function town(Business $business): ?Municipality
    {
        return $business->relationLoaded('municipality')
            ? $business->municipality
            : Municipality::find($business->municipality_id);
    }

    /**
     * Document types the business's category requires today: required, active
     * and not archived. A category with none configured requires nothing.
     *
     * @return Collection<int, RequiredDocument>
     */
    public function requiredDocuments(Business $business): Collection
    {
        if (! $business->business_category_id) {
            return new Collection;
        }

        return RequiredDocument::query()
            ->where('business_category_id', $business->business_category_id)
            ->where('is_required', true)
            ->active()
            ->orderBy('sort_order')
            ->get();
    }

    /**
     * Required document types with no usable upload. With $verifiedOnly the
     * upload must also be verified by the office (approval); without it any
     * upload that was not sent back ('flagged') counts (submission).
     *
     * @return Collection<int, RequiredDocument>
     */
    public function missingRequiredDocuments(Business $business, bool $verifiedOnly): Collection
    {
        $required = $this->requiredDocuments($business);
        if ($required->isEmpty()) {
            return $required;
        }

        $covered = BusinessDocument::where('business_id', $business->id)
            ->whereIn('required_document_id', $required->pluck('id'))
            ->when(
                $verifiedOnly,
                fn ($q) => $q->where('verification_status', 'verified'),
                fn ($q) => $q->where('verification_status', '!=', 'flagged'),
            )
            ->pluck('required_document_id')
            ->unique();

        return $required->reject(fn (RequiredDocument $doc) => $covered->contains($doc->id))->values();
    }

    public function unverifiedDocumentCount(Business $business): int
    {
        return BusinessDocument::where('business_id', $business->id)
            ->where('verification_status', '!=', 'verified')
            ->count();
    }

    /**
     * @throws BusinessReviewScopeException when $actor is not the business's town office.
     * @throws ModerationException when the business was not submitted, a
     *         required document is missing or unverified, or any uploaded
     *         document is not yet verified.
     */
    public function approve(Business $business, User $actor, ?string $remarks = null): Business
    {
        $this->assertCanReview($actor, $business);

        if (! in_array($business->status, self::APPROVABLE_STATUSES, true)) {
            throw new ModerationException(match ($business->status) {
                'under_review' => 'This application is still a draft. The owner must submit it for review before it can be approved.',
                'approved' => 'This business is already approved.',
                'rejected' => 'This application was rejected. The owner must correct it and submit it again before it can be approved.',
                default => 'This business cannot be approved from its current status ('.$business->status.').',
            });
        }

        $missing = $this->missingRequiredDocuments($business, verifiedOnly: true);
        if ($missing->isNotEmpty()) {
            throw new ModerationException(
                'Every required document must be uploaded and approved first. Missing or not yet approved: '
                .$missing->pluck('document_name')->implode(', ').'.'
            );
        }

        $unverified = $this->unverifiedDocumentCount($business);
        if ($unverified > 0) {
            throw new ModerationException(
                'All documents must be approved before the business can be approved. '.$unverified.' document(s) still pending or rejected.'
            );
        }

        $business->update(['status' => 'approved']);

        BusinessStatusLog::create([
            'business_id' => $business->id,
            'status' => 'approved',
            'remarks' => $remarks ?? 'Business approved by Tourism Office',
            'reviewed_by' => $actor->id,
        ]);

        $business->syncModulesFromCategory();
        Cache::forget("business_{$business->id}_modules");

        ActivityLog::record(
            'business.approved',
            $this->scope->auditPrefix($actor).sprintf('Approved business "%s".', $business->business_name),
            $business
        );

        return $business;
    }

    /** @throws BusinessReviewScopeException when $actor is not the business's town office. */
    public function reject(Business $business, User $actor, string $remarks): Business
    {
        $this->assertCanReview($actor, $business);

        return $this->setStatus($business, $actor, 'rejected', $remarks, 'Rejected');
    }

    public function suspend(Business $business, User $actor, string $remarks): Business
    {
        return $this->setStatus($business, $actor, 'suspended', $remarks, 'Suspended');
    }

    public function reviewDocument(
        Business $business,
        BusinessDocument $document,
        User $actor,
        string $status,
        ?string $remarks = null
    ): BusinessDocument {
        $this->assertCanReview($actor, $business);

        $document->update([
            'verification_status' => $status,
            'admin_remarks' => $remarks ?? $document->admin_remarks,
            'verified_by' => $actor->id,
            'verified_at' => now(),
        ]);

        $document->load('requiredDocument');

        ActivityLog::record(
            'business_document.reviewed',
            $this->scope->auditPrefix($actor).sprintf(
                'Reviewed document "%s" for business "%s" → %s.',
                $document->requiredDocument?->document_name ?? $document->id,
                $business->business_name,
                $status
            ),
            $business
        );

        return $document;
    }

    private function setStatus(Business $business, User $actor, string $status, string $remarks, string $verb): Business
    {
        $business->update(['status' => $status]);

        BusinessStatusLog::create([
            'business_id' => $business->id,
            'status' => $status,
            'remarks' => $remarks,
            'reviewed_by' => $actor->id,
        ]);

        ActivityLog::record(
            'business.'.$status,
            $this->scope->auditPrefix($actor).sprintf('%s business "%s". Remarks: %s', $verb, $business->business_name, $remarks),
            $business
        );

        return $business;
    }
}
