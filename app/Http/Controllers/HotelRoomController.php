<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\HotelRoom;
use App\Models\HotelRoomMaintenance;
use App\Models\ResortOffering;
use App\Services\HotelRoomAssignment;
use App\Services\HotelRoomInventory;
use App\Services\ResortAvailabilityService;
use App\Services\ResortClassificationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Hotels Phase 2: the owner's physical rooms (add, edit, activate/deactivate,
 * move between room types, remove) and their maintenance / out-of-order dates.
 * Hotel businesses owned by the caller only. Every change that can lower a room
 * type's capacity goes through HotelRoomInventory::reduce(), which refuses to
 * leave fewer rooms than are already booked on any night.
 *
 * Phase 3: a room given to a reservation can't be deactivated, moved to another
 * room type or put under maintenance on those nights, and a room that ever
 * hosted a stay can't be removed. Each change locks the room row first (after
 * reduce()'s allocation locks), the same row an assignment locks.
 */
class HotelRoomController extends Controller
{
    private const MAX_BULK = 50;

    private const MAX_MAINTENANCE_DAYS = 365;

    public function __construct(private HotelRoomInventory $inventory, private ResortAvailabilityService $availability, private HotelRoomAssignment $assignments) {}

    /** GET …/hotel-rooms — rooms with their room type and current / upcoming maintenance. */
    public function index(Request $request, Business $business): JsonResponse
    {
        $this->authorizeHotel($request, $business);
        $today = $this->availability->today();
        $rooms = HotelRoom::where('business_id', $business->id)
            ->with(['maintenance' => fn ($q) => $q->where('end_date', '>=', $today),
                'nights' => fn ($q) => $q->where('night', '>=', $today)->orderBy('night')->with('booking:id,booking_number,customer_name')])
            ->orderBy('sort_order')->orderBy('identifier_key')->get();
        $types = $this->roomTypes($business)->get();

        return $this->successResponse([
            'today' => $today,
            'rooms' => $rooms->map(fn (HotelRoom $r) => $this->present($r, $today))->values(),
            'room_types' => $types->map(fn (ResortOffering $o) => [
                'id' => $o->id, 'name' => $o->name, 'price' => (float) $o->price, 'max_guests' => $o->max_guests,
                'inventory_quantity' => $o->inventory_quantity, 'is_published' => $o->is_published,
                'rooms' => $rooms->where('resort_offering_id', $o->id)->count(),
                'active_rooms' => $rooms->where('resort_offering_id', $o->id)->where('status', HotelRoom::STATUS_ACTIVE)->count(),
                'in_service_tonight' => $this->inventory->capacityByDate($o, [$today])[$today],
            ])->values(),
        ]);
    }

    /** POST …/hotel-rooms — one room, or several at once ("101, 102, 103"). */
    public function store(Request $request, Business $business): JsonResponse
    {
        $this->authorizeHotel($request, $business);
        $data = $request->validate([
            'resort_offering_id' => ['required', 'integer'],
            'identifiers' => ['required', 'array', 'min:1', 'max:'.self::MAX_BULK],
            'identifiers.*' => ['required', 'string', 'max:30', 'regex:/^[\pL\pN][\pL\pN .\/_-]*$/u'],
            'floor' => ['nullable', 'string', 'max:20'],
            'details' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', Rule::in(HotelRoom::STATUSES)],
        ], [
            'identifiers.required' => 'Enter at least one room number.',
            'identifiers.*.regex' => 'Room numbers use letters, numbers, spaces, ".", "/", "_" or "-", and start with a letter or number.',
        ]);
        $type = $this->roomType($business, (int) $data['resort_offering_id']);
        $identifiers = collect($data['identifiers'])->map(fn ($i) => trim($i))->filter()->values();
        $this->assertUnique($business, $identifiers->all());

        $created = $this->guarded(fn () => DB::transaction(fn () => $this->inventory->reduce([$type], function () use ($business, $type, $identifiers, $data) {
            return $identifiers->map(fn ($identifier) => HotelRoom::create([
                'business_id' => $business->id, 'resort_offering_id' => $type->id,
                'identifier' => $identifier, 'identifier_key' => HotelRoom::keyFor($identifier),
                'floor' => $this->blankToNull($data['floor'] ?? null), 'details' => $this->blankToNull($data['details'] ?? null),
                'status' => $data['status'] ?? HotelRoom::STATUS_ACTIVE,
            ]));
        })));

        $today = $this->availability->today();

        return $this->createdResponse($created->map(fn ($r) => $this->present($r->load('maintenance'), $today))->values(),
            $created->count() === 1 ? 'Room added.' : "{$created->count()} rooms added.");
    }

    /** PUT …/hotel-rooms/{room} — number, floor, details, status, room type. */
    public function update(Request $request, Business $business, HotelRoom $room): JsonResponse
    {
        $this->authorizeHotel($request, $business);
        $this->assertBelongs($business, $room);
        $data = $request->validate([
            'identifier' => ['sometimes', 'required', 'string', 'max:30', 'regex:/^[\pL\pN][\pL\pN .\/_-]*$/u'],
            'resort_offering_id' => ['sometimes', 'required', 'integer'],
            'floor' => ['nullable', 'string', 'max:20'],
            'details' => ['nullable', 'string', 'max:500'],
            'status' => ['sometimes', 'required', Rule::in(HotelRoom::STATUSES)],
        ], ['identifier.regex' => 'Room numbers use letters, numbers, spaces, ".", "/", "_" or "-", and start with a letter or number.']);

        $oldType = $room->roomType;
        $newType = isset($data['resort_offering_id']) ? $this->roomType($business, (int) $data['resort_offering_id']) : $oldType;
        if (isset($data['identifier'])) {
            $this->assertUnique($business, [trim($data['identifier'])], $room->id);
        }

        $this->guarded(fn () => DB::transaction(fn () => $this->inventory->reduce([$oldType, $newType], function () use ($room, $data, $newType) {
            $room = HotelRoom::whereKey($room->id)->lockForUpdate()->firstOrFail();
            $today = $this->availability->today();
            if ($room->isActive() && ($data['status'] ?? $room->status) !== HotelRoom::STATUS_ACTIVE) {
                $this->assignments->assertRoomNotAssigned($room, $today, null, 'deactivate it');
            }
            if ((int) $newType->id !== (int) $room->resort_offering_id) {
                $this->assignments->assertRoomNotAssigned($room, $today, null, 'move it to another room type');
            }
            $room->fill([
                'resort_offering_id' => $newType->id,
                'floor' => array_key_exists('floor', $data) ? $this->blankToNull($data['floor']) : $room->floor,
                'details' => array_key_exists('details', $data) ? $this->blankToNull($data['details']) : $room->details,
                'status' => $data['status'] ?? $room->status,
            ]);
            if (isset($data['identifier'])) {
                $room->identifier = trim($data['identifier']);
                $room->identifier_key = HotelRoom::keyFor($data['identifier']);
            }
            $room->save();
        })));

        return $this->successResponse($this->present($room->fresh()->load('maintenance'), $this->availability->today()), 'Room updated.');
    }

    /** DELETE …/hotel-rooms/{room} — removes the room and its maintenance dates. */
    public function destroy(Request $request, Business $business, HotelRoom $room): JsonResponse
    {
        $this->authorizeHotel($request, $business);
        $this->assertBelongs($business, $room);
        $type = $room->roomType;

        $this->guarded(fn () => DB::transaction(fn () => $this->inventory->reduce([$type], function () use ($room) {
            $locked = HotelRoom::whereKey($room->id)->lockForUpdate()->firstOrFail();
            $this->assignments->assertNeverAssigned($locked);
            $locked->delete();
        })));

        return $this->successResponse(null, "Room {$room->identifier} removed.");
    }

    /** POST …/hotel-rooms/{room}/maintenance — out of service for the nights start … end (inclusive). */
    public function maintenanceStore(Request $request, Business $business, HotelRoom $room): JsonResponse
    {
        $this->authorizeHotel($request, $business);
        $this->assertBelongs($business, $room);
        $today = $this->availability->today();
        $data = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'reason' => ['required', 'string', 'max:255'],
        ], [
            'start_date.after_or_equal' => 'The first night out of service must be today or later.',
            'end_date.after_or_equal' => 'The last night must be on or after the first night.',
            'reason.required' => 'Say why the room is out of service (for example "Aircon repair").',
        ]);
        if (CarbonImmutable::parse($data['start_date'])->diffInDays(CarbonImmutable::parse($data['end_date'])) >= self::MAX_MAINTENANCE_DAYS) {
            throw ValidationException::withMessages(['end_date' => 'Plan at most '.self::MAX_MAINTENANCE_DAYS.' nights at a time; deactivate the room for longer.']);
        }

        $period = $this->guarded(fn () => DB::transaction(fn () => $this->inventory->reduce([$room->roomType], function () use ($room, $data, $request) {
            $locked = HotelRoom::whereKey($room->id)->lockForUpdate()->firstOrFail();
            $this->assignments->assertRoomNotAssigned($locked, $data['start_date'], $data['end_date'], 'take it out of service on those nights');

            return HotelRoomMaintenance::create([
                'hotel_room_id' => $room->id, 'start_date' => $data['start_date'], 'end_date' => $data['end_date'],
                'reason' => trim($data['reason']), 'created_by' => $request->user()->id,
            ]);
        })));

        return $this->createdResponse($this->presentMaintenance($period, $today), "Room {$room->identifier} is out of service for those nights.");
    }

    /** DELETE …/hotel-room-maintenance/{maintenance} — the room is back in service for those nights. */
    public function maintenanceDestroy(Request $request, Business $business, HotelRoomMaintenance $maintenance): JsonResponse
    {
        $this->authorizeHotel($request, $business);
        $room = $maintenance->room;
        $this->assertBelongs($business, $room);
        $maintenance->delete(); // only adds capacity back

        return $this->successResponse(null, "Room {$room->identifier} is back in service for those nights.");
    }

    // ------------------------------------------------------------------ helpers

    private function present(HotelRoom $r, string $today): array
    {
        $current = $r->maintenance->first(fn ($m) => $m->start_date->toDateString() <= $today && $m->end_date->toDateString() >= $today);

        return [
            'id' => $r->id,
            'identifier' => $r->identifier,
            'floor' => $r->floor,
            'details' => $r->details,
            'status' => $r->status,
            'resort_offering_id' => $r->resort_offering_id,
            'room_type' => $r->roomType?->name,
            // What the owner sees: inactive · under maintenance tonight · available.
            'state' => ! $r->isActive() ? 'inactive' : ($current ? 'maintenance' : 'available'),
            'maintenance' => $r->maintenance->filter(fn ($m) => $m->end_date->toDateString() >= $today)
                ->map(fn ($m) => $this->presentMaintenance($m, $today))->values(),
            // Phase 3: reservations this room is given to, tonight and later (owner-only).
            'stays' => $r->relationLoaded('nights') ? $r->nights->groupBy('booking_id')->map(fn ($n) => [
                'booking_id' => $n->first()->booking_id,
                'booking_number' => $n->first()->booking?->booking_number,
                'guest' => $n->first()->booking?->customer_name,
                'first_night' => $n->first()->night->toDateString(),
                'check_out' => $n->last()->night->addDay()->toDateString(),
            ])->values() : [],
        ];
    }

    private function presentMaintenance(HotelRoomMaintenance $m, string $today): array
    {
        return [
            'id' => $m->id,
            'start_date' => $m->start_date->toDateString(),
            'end_date' => $m->end_date->toDateString(),
            'back_in_service' => $m->end_date->addDay()->toDateString(),
            'reason' => $m->reason,
            'current' => $m->start_date->toDateString() <= $today && $m->end_date->toDateString() >= $today,
        ];
    }

    /** The hotel's room types (nightly room offerings), as Phase 1 defines them. */
    private function roomTypes(Business $business)
    {
        return ResortOffering::where('business_id', $business->id)->where('category', 'room')->where('booking_mode', 'overnight')
            ->where('pricing_basis', 'per_night')->where('inventory_mode', 'units')->orderBy('sort_order')->orderBy('id');
    }

    /** A room type of THIS hotel (another hotel's, or anything else, is refused). */
    private function roomType(Business $business, int $id): ResortOffering
    {
        $type = $this->roomTypes($business)->whereKey($id)->first();
        if (! $type) {
            throw ValidationException::withMessages(['resort_offering_id' => 'Choose one of this hotel\'s room types.']);
        }

        return $type;
    }

    /** @param list<string> $identifiers */
    private function assertUnique(Business $business, array $identifiers, ?int $exceptId = null): void
    {
        $keys = array_map(fn ($i) => HotelRoom::keyFor($i), $identifiers);
        $repeated = collect($keys)->duplicates()->unique()->values();
        if ($repeated->isNotEmpty()) {
            throw ValidationException::withMessages(['identifiers' => 'Each room number once: '.$repeated->join(', ').' is repeated.']);
        }
        $taken = HotelRoom::where('business_id', $business->id)->whereIn('identifier_key', $keys)
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->pluck('identifier');
        if ($taken->isNotEmpty()) {
            throw ValidationException::withMessages([$exceptId ? 'identifier' : 'identifiers' => 'This hotel already has room '.$taken->join(', ').'.']);
        }
    }

    /** A race past assertUnique hits the UNIQUE key: same answer. */
    private function guarded(callable $run): mixed
    {
        try {
            return $run();
        } catch (QueryException $e) {
            $message = strtolower($e->getMessage());
            if (str_contains($message, 'unique') || str_contains($message, 'duplicate')) {
                throw ValidationException::withMessages(['identifiers' => 'This hotel already has a room with that number.']);
            }
            throw $e;
        }
    }

    private function blankToNull(?string $v): ?string
    {
        return $v === null || trim($v) === '' ? null : trim($v);
    }

    private function assertBelongs(Business $business, ?HotelRoom $room): void
    {
        abort_if(! $room || (int) $room->business_id !== (int) $business->id, 404);
    }

    private function authorizeHotel(Request $request, Business $business): void
    {
        abort_if((int) $business->owner_id !== (int) $request->user()->id, 403);
        $business->loadMissing('category');
        if (! ResortClassificationService::isHotel($business)) {
            abort(response()->json(['success' => false, 'message' => 'Rooms are for Hotel businesses.'], 422));
        }
    }
}
