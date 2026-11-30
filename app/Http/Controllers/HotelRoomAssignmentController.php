<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Services\HotelRoomAssignment;
use App\Services\ResortClassificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Hotels Phase 3: the owner gives a confirmed hotel reservation its physical
 * rooms (the tourist only ever booked a room type, and does not see room
 * numbers before check-in — P3-D5). All rules live in HotelRoomAssignment.
 */
class HotelRoomAssignmentController extends Controller
{
    public function __construct(private HotelRoomAssignment $assignments) {}

    /** GET /business-owner/bookings/{booking}/rooms — current rooms and the rooms that could be given. */
    public function show(Request $request, Booking $booking): JsonResponse
    {
        $this->authorizeOwner($request, $booking);

        return $this->successResponse($this->assignments->overview($booking));
    }

    /** PUT /business-owner/bookings/{booking}/rooms — give one room line these rooms (replaces its current ones). */
    public function update(Request $request, Booking $booking): JsonResponse
    {
        $this->authorizeOwner($request, $booking);
        $data = $request->validate([
            'booking_item_id' => ['required', 'integer'],
            'room_ids' => ['required', 'array', 'min:1', 'max:50'],
            'room_ids.*' => ['required', 'integer', 'distinct'],
        ], ['room_ids.required' => 'Choose at least one room.', 'room_ids.*.distinct' => 'Choose each room once.']);

        $this->assignments->assign($booking, (int) $data['booking_item_id'], $data['room_ids'], $request->user());

        return $this->successResponse($this->assignments->overview($booking->fresh()), 'Rooms saved.');
    }

    /** POST /business-owner/bookings/{booking}/rooms/auto — P3-D2: fill the missing rooms, only when asked. */
    public function auto(Request $request, Booking $booking): JsonResponse
    {
        $this->authorizeOwner($request, $booking);
        $given = $this->assignments->autoAssign($booking, $request->user());

        return $this->successResponse($this->assignments->overview($booking->fresh()), $given === 1 ? '1 room given.' : "{$given} rooms given.");
    }

    /** DELETE /business-owner/bookings/{booking}/rooms/{item} — take the line's rooms off its remaining nights. */
    public function destroy(Request $request, Booking $booking, int $item): JsonResponse
    {
        $this->authorizeOwner($request, $booking);
        $this->assignments->unassign($booking, $item);

        return $this->successResponse($this->assignments->overview($booking->fresh()), 'Rooms removed from this reservation.');
    }

    private function authorizeOwner(Request $request, Booking $booking): void
    {
        $booking->loadMissing('business.category');
        abort_if(! $booking->business || (int) $booking->business->owner_id !== (int) $request->user()->id, 403, 'You do not own this business.');
        if (! ResortClassificationService::isHotel($booking->business)) {
            abort(response()->json(['success' => false, 'message' => 'Rooms are given only to hotel reservations.'], 422));
        }
    }
}
