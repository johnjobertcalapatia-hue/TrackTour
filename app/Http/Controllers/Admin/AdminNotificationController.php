<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in officer's own inbox, on /admin (Bansud) and /municipal (a
 * town office). Every query goes through the user's own notifications, so
 * one office never reads or marks another's.
 */
class AdminNotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $notifications = $request->user()->notifications()->latest()->paginate(20);

        return $this->paginatedResponse($notifications);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return $this->successResponse([
            'count' => $request->user()->notifications()->whereNull('read_at')->count(),
        ]);
    }

    /** Mark one of the officer's own notifications read (another user's: not found). */
    public function markRead(Request $request, int $id): JsonResponse
    {
        $notification = $request->user()->notifications()->whereKey($id)->first();
        if (! $notification) {
            return $this->notFoundResponse('Notification not found.');
        }
        if ($notification->read_at === null) {
            $notification->update(['read_at' => now()]);
        }

        return $this->successResponse($notification->fresh(), 'Notification marked as read.');
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $request->user()->notifications()->update(['read_at' => now()]);

        return $this->successResponse(null, 'All notifications marked as read.');
    }
}
