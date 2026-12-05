<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Municipality;
use App\Models\RiderDetail;
use App\Models\RiderPayout;
use App\Models\SosAlert;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Inbox alerts for Tourism Office accounts (municipal office plan, Stage 5
 * follow-up): work waiting for an office, sent to the office that handles it.
 *
 * The handling office of a municipality is its own Tourism Office (its approved
 * `tourism_office` accounts). Bansud, an unknown town, or a town without an
 * active office account falls back to the Bansud Tourism Office.
 *
 * Alerts are sent after the surrounding transaction commits and never fail the
 * action that caused them.
 */
class OfficeAlertService
{
    public const TYPE_CASHOUT_REVIEW = 'office_cashout_review';

    public const TYPE_CASHOUT_PAYMENT = 'office_cashout_payment';

    public const TYPE_BUSINESS_APPLICATION = 'office_business_application';

    public const TYPE_RIDER_APPLICATION = 'office_rider_application';

    public const TYPE_SOS_BANSUD = 'office_sos_bansud';

    public function __construct(private InboxNotifier $inbox) {}

    /** A rider asked to cash out: the rider's office reviews it (decision D2). */
    public function cashoutRequested(RiderPayout $payout): void
    {
        $this->later(function () use ($payout) {
            $rider = User::find($payout->rider_id);
            $this->send(
                $this->handlingOffice($rider?->municipality_id),
                self::TYPE_CASHOUT_REVIEW,
                'Cashout to review',
                sprintf('%s asked to cash out ₱%s (%s).', $this->name($rider), $this->money($payout->amount), $payout->payout_number),
                ['payout_id' => $payout->id],
            );
        });
    }

    /** A municipal office approved a cashout: Bansud sends the GCash payment (D2). */
    public function cashoutApproved(RiderPayout $payout, User $approver): void
    {
        if ($approver->role !== User::ROLE_TOURISM_OFFICE) {
            return; // Bansud approved it itself and pays it next.
        }

        $this->later(function () use ($payout, $approver) {
            $rider = User::find($payout->rider_id);
            $office = Municipality::withTrashed()->whereKey($approver->municipality_id)->value('name');
            $this->send(
                $this->bansudOfficers(),
                self::TYPE_CASHOUT_PAYMENT,
                'Cashout ready to pay',
                sprintf(
                    '%s approved %s. Send ₱%s to %s by GCash.',
                    $office ? "The {$office} Tourism Office" : 'A municipal Tourism Office',
                    $payout->payout_number,
                    $this->money($payout->amount),
                    $this->name($rider),
                ),
                ['payout_id' => $payout->id],
            );
        });
    }

    /**
     * A business application needs the office: `registered` (new business),
     * `submitted` (documents sent for review) or `changed` (an approved
     * business changed its details and needs re-approval). One unread alert
     * per business: a later event updates it.
     */
    public function businessApplication(Business $business, string $event): void
    {
        $this->later(function () use ($business, $event) {
            $town = Municipality::withTrashed()->whereKey($business->municipality_id)->value('name');
            $where = $town ? " in {$town}" : '';
            [$title, $message] = match ($event) {
                'submitted' => ['Business application to review', "{$business->business_name}{$where} submitted its application for review."],
                'changed' => ['Business changes to review', "{$business->business_name}{$where} changed its details and needs re-approval."],
                default => ['New business application', "{$business->business_name} registered{$where}. Review it once its documents are in."],
            };
            // Only the business's own town office may review it (2026-12-05). A town
            // with no office account yet falls back to Bansud here, which cannot
            // approve it: say what is needed instead.
            $home = Municipality::withTrashed()->find($business->municipality_id);
            if ($home && ! $home->isHome() && $this->townOfficers($home->id) === []) {
                $message .= " {$home->name} has no Tourism Office account yet, and only its own office can review it: add one under Municipalities → Accounts.";
            }

            $this->send(
                $this->handlingOffice($business->municipality_id),
                self::TYPE_BUSINESS_APPLICATION,
                $title,
                $message,
                ['business_id' => $business->id],
                ['business_id'],
            );
        });
    }

    /** A rider sent (or re-sent) the requirements: the rider's office verifies them. */
    public function riderApplication(User $rider, RiderDetail $detail): void
    {
        $this->later(function () use ($rider, $detail) {
            $this->send(
                $this->handlingOffice($rider->municipality_id),
                self::TYPE_RIDER_APPLICATION,
                'Rider application to review',
                sprintf('%s (%s) sent rider requirements for review.', $this->name($rider), $detail->application_reference),
                ['rider_id' => $rider->id],
                ['rider_id'],
            );
        });
    }

    /**
     * The Bansud Tourism Office acted on a town's SOS (decision D1: Bansud
     * always sees and can take over). The town's office is told.
     *
     * @param  string  $action  verb phrase before the reference: "acknowledged", "sent help for", "resolved"
     */
    public function sosHandledByBansud(SosAlert $alert, User $actor, string $action): void
    {
        if ($actor->role !== User::ROLE_BANSUD_TOURISM_OFFICE || $alert->municipality_id === null) {
            return;
        }
        $town = Municipality::withTrashed()->find($alert->municipality_id);
        if (! $town || $town->isHome()) {
            return;
        }

        $this->later(function () use ($alert, $action, $town) {
            $this->send(
                $this->townOfficers($town->id),
                self::TYPE_SOS_BANSUD,
                'Bansud Tourism Office stepped in on an SOS',
                "The Bansud Tourism Office {$action} {$alert->reference} in {$town->name}.",
                ['sos_id' => $alert->id],
                ['sos_id'],
            );
        });
    }

    /**
     * Accounts of the office that handles a municipality.
     *
     * @return list<int>
     */
    public function handlingOffice(?int $municipalityId): array
    {
        if ($municipalityId !== null) {
            $town = Municipality::find($municipalityId);
            if ($town && $town->isHome()) {
                // Bansud's own items: the Bansud Tourism Office, plus any
                // municipal (`tourism_office`) account assigned to Bansud,
                // whose /municipal portal shows exactly these items.
                return array_values(array_unique([...$this->bansudOfficers(), ...$this->townOfficers($town->id)]));
            }
            if ($town) {
                $officers = $this->townOfficers($town->id);
                if ($officers !== []) {
                    return $officers;
                }
            }
        }

        return $this->bansudOfficers();
    }

    /**
     * Towns (not Bansud, not deleted) that handle their own items: they have
     * an approved `tourism_office` account. Everything else is Bansud's,
     * exactly as handlingOffice() routes it.
     *
     * @return list<int>
     */
    public function townsWithOwnOffice(): array
    {
        $ids = User::query()
            ->where('role', User::ROLE_TOURISM_OFFICE)
            ->where('account_status', User::ACCOUNT_STATUS_APPROVED)
            ->whereNotNull('municipality_id')
            ->distinct()->pluck('municipality_id');

        return Municipality::whereIn('id', $ids)->get()
            ->reject(fn (Municipality $m) => $m->isHome())
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** @return list<int> */
    public function townOfficers(int $municipalityId): array
    {
        return User::query()
            ->where('role', User::ROLE_TOURISM_OFFICE)
            ->where('municipality_id', $municipalityId)
            ->where('account_status', User::ACCOUNT_STATUS_APPROVED)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<int> */
    public function bansudOfficers(): array
    {
        return User::query()
            ->where('role', User::ROLE_BANSUD_TOURISM_OFFICE)
            ->whereNotIn('account_status', [User::ACCOUNT_STATUS_SUSPENDED, User::ACCOUNT_STATUS_REJECTED])
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  list<int>  $userIds
     * @param  array<string, int|string|null>  $data
     * @param  list<string>  $foldOn
     */
    private function send(array $userIds, string $type, string $title, string $message, array $data, array $foldOn = []): void
    {
        foreach ($userIds as $userId) {
            $this->inbox->notify($userId, $type, $title, $message, $data, $foldOn);
        }
    }

    /** After the current transaction commits (now, when there is none); never throws. */
    private function later(callable $send): void
    {
        DB::afterCommit(function () use ($send) {
            try {
                $send();
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    private function name(?User $user): string
    {
        return $user?->name ?: ($user?->email ?? 'A rider');
    }

    private function money(mixed $amount): string
    {
        return number_format((float) $amount, 2);
    }
}
