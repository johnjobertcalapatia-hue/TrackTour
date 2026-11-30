<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Municipality;
use App\Models\Notification;
use App\Models\SystemNotice;
use App\Models\User;
use App\Services\MunicipalScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * System maintenance notices (admin = Bansud Tourism Office). Sending one
 * notifies every user in the audience (System tab of their notifications) and
 * shows a banner in their portal until the maintenance window ends.
 */
class AdminSystemNoticeController extends Controller
{
    public function __construct(private MunicipalScopeService $scope) {}

    /*
     * Municipal Office plan Stage 5 (decision D4): the same actions serve
     * /municipal/*, where `municipal.scope` puts the officer's municipality on
     * the request. A municipal office sees Bansud's notices and its own, and
     * publishes local notices to its own business owners, staff and riders.
     * Bansud (no municipality) sees, sends and can cancel every notice.
     */
    private function officeMunicipality(Request $request): ?Municipality
    {
        return $request->attributes->get('municipality');
    }

    public function index(Request $request): JsonResponse
    {
        $town = $this->officeMunicipality($request);
        $page = SystemNotice::with('municipality:id,name')
            ->when($town, fn ($q) => $q->where(fn ($w) => $w->whereNull('municipality_id')->orWhere('municipality_id', $town->id)))
            ->latest()->latest('id')->paginate(20);

        return response()->json([
            'success' => true,
            'message' => 'Success',
            'data' => collect($page->items())->map(fn (SystemNotice $n) => $n->toSummary())->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $town = $this->officeMunicipality($request);
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'message' => ['required', 'string', 'max:2000'],
            // A municipal office reaches only its own business owners, staff and riders.
            'audience' => ['required', Rule::in($town ? SystemNotice::LOCAL_AUDIENCES : array_keys(SystemNotice::AUDIENCE_ROLES))],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
        ]);

        // A time without an offset is Philippine time (the admin's clock).
        $startsAt = Carbon::parse($validated['starts_at'], 'Asia/Manila')->utc();
        $endsAt = Carbon::parse($validated['ends_at'], 'Asia/Manila')->utc();
        if ($endsAt->lte(now())) {
            throw \Illuminate\Validation\ValidationException::withMessages(['ends_at' => $town ? 'The notice must end in the future.' : 'The maintenance must end in the future.']);
        }

        $notice = DB::transaction(function () use ($validated, $request, $startsAt, $endsAt, $town) {
            $notice = SystemNotice::create([
                ...$validated,
                'municipality_id' => $town?->id,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'created_by' => $request->user()->id,
            ]);

            $sent = 0;
            $start = $notice->starts_at->copy()->timezone('Asia/Manila')->format('M j, Y g:i A');
            $end = $notice->ends_at->copy()->timezone('Asia/Manila')->format('M j, Y g:i A');
            $now = now();
            if ($town) {
                // A local notice is not maintenance: it is the town office speaking.
                $title = "{$town->name} Tourism Office: {$notice->title}";
                $body = "{$notice->message}\n\nNotice period: {$start} to {$end} (Philippine time).";
                $type = 'local_notice';
                $recipients = $this->scope->noticeRecipients($town->id, $notice->audience);
            } else {
                $title = "Scheduled maintenance: {$notice->title}";
                $body = "{$notice->message}\n\nMaintenance window: {$start} to {$end} (Philippine time).";
                $type = 'system_maintenance';
                $recipients = User::whereIn('role', SystemNotice::AUDIENCE_ROLES[$notice->audience]);
            }

            $recipients
                ->select('users.id')
                ->chunkById(500, function ($users) use ($notice, $title, $body, $type, $now, &$sent) {
                    Notification::insert($users->map(fn ($u) => [
                        'user_id' => $u->id,
                        'title' => $title,
                        'message' => $body,
                        'type' => $type,
                        'data' => json_encode(['notice_id' => $notice->id]),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all());
                    $sent += $users->count();
                });

            $notice->update(['recipients_count' => $sent]);

            return $notice;
        });

        return $this->createdResponse($notice->fresh()->toSummary(), "Notice sent to {$notice->fresh()->recipients_count} users.");
    }

    public function cancel(Request $request, SystemNotice $notice): JsonResponse
    {
        // A municipal office cancels only its own local notices (Bansud's or another town's: not found).
        $town = $this->officeMunicipality($request);
        if ($town && (int) $notice->municipality_id !== (int) $town->id) {
            return $this->notFoundResponse('Notice not found.');
        }
        if ($notice->cancelled_at) {
            return $this->errorResponse('This notice is already cancelled.', 422);
        }
        if ($notice->ends_at->isPast()) {
            return $this->errorResponse('This maintenance window has already ended.', 422);
        }

        $notice->update(['cancelled_at' => now(), 'cancelled_by' => $request->user()->id]);

        return $this->successResponse($notice->fresh()->toSummary(), 'Notice cancelled. The banner is removed.');
    }

    /**
     * GET /system-notices/active: notices for the signed-in user's role that have
     * not ended — Bansud's network notices, plus local notices of the towns the
     * user belongs to (Plan Stage 5).
     */
    public function active(Request $request): JsonResponse
    {
        $user = $request->user();
        $audiences = SystemNotice::audiencesFor((string) $user->role);
        $towns = $this->scope->municipalityIdsFor($user);

        return $this->successResponse(
            SystemNotice::active()->with('municipality:id,name')->whereIn('audience', $audiences)
                ->where(fn ($q) => $q->whereNull('municipality_id')->orWhereIn('municipality_id', $towns))
                ->orderBy('starts_at')->get()
                ->map(fn (SystemNotice $n) => $n->toSummary())->values()->all()
        );
    }
}
