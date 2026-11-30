<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\BookingRoomNight;
use App\Models\HotelRoom;
use App\Models\HotelRoomMaintenance;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Hotels Phase 3 (docs/hotels-phase0-audit.md §11.3–11.4): physical rooms for
 * confirmed hotel reservations. The tourist books a room TYPE; the hotel gives
 * each booked unit a room. Selling capacity stays per type (Phase 2), so this
 * never changes availability.
 *
 * Rules: confirmed reservations only (P3-D3), stay not over; a room must be of
 * this hotel and the item's room type, active, with no maintenance and no other
 * reservation on ANY of the nights it is given for (P3-D1: no split stays — the
 * conflicting reservations are named instead). Changing rooms validates the new
 * room before the old nights are released, in one transaction. Once a stay has
 * begun, only tonight and later nights change; past nights stay as history.
 * Auto-assign runs only when the owner asks (P3-D2).
 *
 * Lock order (with Phase 2 and the reservation engine, so no cycle forms):
 *   assign / auto-assign / unassign: reservation → rooms (by id) → room nights
 *   Phase 2 room changes:            allocations → room → room nights
 *   reservation creation:            allocations → rooms (shared)
 *   status changes:                  reservation → allocations → room nights
 * Reads that decide (maintenance, other reservations' nights) use locking reads,
 * so they see what was committed while waiting, not an older snapshot.
 */
class HotelRoomAssignment
{
    public function __construct(private ResortAvailabilityService $availability) {}

    // ------------------------------------------------------------------ reading

    /**
     * What the owner's Rooms panel shows for one reservation.
     *
     * @return array<string, mixed>
     */
    public function overview(Booking $booking): array
    {
        $booking->loadMissing('items.resortOffering');
        $today = $this->availability->today();
        $editable = $this->canAssign($booking);
        $items = [];

        foreach ($this->roomItems($booking) as $item) {
            $nights = $this->nightsOf($item);
            $open = $this->openNights($item, $today);
            $shown = $open !== [] ? $open : $nights; // after the stay: what it used
            $assigned = $this->roomsOn($item, $shown[0] ?? null);
            $candidates = collect();
            if ($editable && $open !== []) {
                $rooms = HotelRoom::where('business_id', $booking->business_id)->where('resort_offering_id', $item->resort_offering_id)
                    ->orderBy('sort_order')->orderBy('identifier_key')->get();
                $blockers = $this->blockers($rooms->pluck('id')->all(), $open, $item->id, false);
                $candidates = $rooms->map(fn (HotelRoom $r) => [
                    'id' => $r->id, 'identifier' => $r->identifier, 'floor' => $r->floor,
                    'assigned' => $assigned->contains('id', $r->id),
                    'free' => $r->isActive() && ($blockers[$r->id] ?? []) === [],
                    'reasons' => array_values(array_merge($r->isActive() ? [] : ['Inactive'], $blockers[$r->id] ?? [])),
                ])->values();
            }

            $items[] = [
                'id' => $item->id,
                'room_type_id' => $item->resort_offering_id,
                'room_type' => $item->description ?: $item->resortOffering?->name,
                'units' => $this->unitsOf($item),
                'check_in' => $nights[0],
                'check_out' => CarbonImmutable::parse(end($nights))->addDay()->toDateString(),
                'changes_from' => $open[0] ?? null,
                'rooms' => $assigned->map(fn (HotelRoom $r) => ['id' => $r->id, 'identifier' => $r->identifier, 'floor' => $r->floor])->values(),
                'complete' => $assigned->count() >= $this->unitsOf($item),
                'type_has_rooms' => HotelRoom::where('resort_offering_id', $item->resort_offering_id)->exists(),
                'candidates' => $candidates,
            ];
        }

        return [
            'can_assign' => $editable,
            'needs_room' => $editable && collect($items)->contains(fn ($i) => ! $i['complete']),
            'reason' => $editable ? null : $this->whyNot($booking),
            'items' => $items,
        ];
    }

    /**
     * Room numbers and "needs a room" for a page of reservations (owner list), in
     * two queries. Only confirmed hotel reservations whose stay is not over need rooms.
     *
     * @param  Collection<int, Booking>  $bookings  with items loaded
     * @return array<int, array{rooms: list<string>, needs_room: bool}>
     */
    public function summaries(Collection $bookings): array
    {
        $hotel = $bookings->filter(fn (Booking $b) => $b->business && ResortClassificationService::isHotel($b->business->loadMissing('category')));
        if ($hotel->isEmpty()) {
            return [];
        }
        $today = $this->availability->today();
        $rows = BookingRoomNight::whereIn('booking_id', $hotel->pluck('id'))->with('room:id,identifier,sort_order')->get(['booking_id', 'booking_item_id', 'hotel_room_id', 'night']);
        $out = [];
        foreach ($hotel as $b) {
            $mine = $rows->where('booking_id', $b->id);
            $needs = false;
            if ($this->canAssign($b)) {
                foreach ($this->roomItems($b) as $item) {
                    $first = $this->openNights($item, $today)[0] ?? null;
                    if ($first && $mine->where('booking_item_id', $item->id)->filter(fn ($n) => $n->night->toDateString() === $first)->count() < $this->unitsOf($item)) {
                        $needs = true;
                    }
                }
            }
            $out[$b->id] = [
                'rooms' => $mine->sortBy(fn ($n) => [$n->room?->sort_order, $n->room?->identifier])->map(fn ($n) => $n->room?->identifier)->filter()->unique()->values()->all(),
                'needs_room' => $needs,
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------ changing

    /**
     * Give an item exactly these rooms (1 … its units, all different) for its
     * remaining nights. Replaces its current rooms only after the new ones pass.
     *
     * @param  list<int>  $roomIds
     */
    public function assign(Booking $booking, int $itemId, array $roomIds, User $actor): void
    {
        $roomIds = array_values(array_unique(array_map('intval', $roomIds)));
        DB::transaction(function () use ($booking, $itemId, $roomIds, $actor) {
            $locked = $this->lockReservation($booking);
            $item = $this->item($locked, $itemId);
            if ($roomIds === []) {
                throw ValidationException::withMessages(['rooms' => 'Choose at least one room.']);
            }
            if (count($roomIds) > $this->unitsOf($item)) {
                throw ValidationException::withMessages(['rooms' => "This reservation booked {$this->unitsOf($item)} ".str('room')->plural($this->unitsOf($item)).' of this type; choose at most that many.']);
            }
            $open = $this->openNights($item, $this->availability->today());
            if ($open === []) {
                throw ValidationException::withMessages(['rooms' => 'This stay is over.']);
            }
            $current = $this->roomsOn($item, $open[0])->pluck('id')->all();

            // Lock every room involved (old and new) in id order, then decide on fresh data.
            $rooms = HotelRoom::whereIn('id', array_merge($current, $roomIds))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $this->validateRooms($locked, $item, $roomIds, $rooms, $open);

            $this->write($locked, $item, $roomIds, $open, $actor);
        });
    }

    /**
     * P3-D2: on request only, fill every item's missing rooms with free rooms of its
     * type (lowest sort order / number first). All or nothing.
     *
     * @return int rooms given
     */
    public function autoAssign(Booking $booking, User $actor): int
    {
        return DB::transaction(function () use ($booking, $actor) {
            $locked = $this->lockReservation($booking);
            $today = $this->availability->today();
            $given = 0;
            $problems = [];

            foreach ($this->roomItems($locked) as $item) {
                $open = $this->openNights($item, $today);
                if ($open === []) {
                    continue;
                }
                $current = $this->roomsOn($item, $open[0])->pluck('id')->all();
                $missing = $this->unitsOf($item) - count($current);
                if ($missing <= 0) {
                    continue;
                }
                $rooms = HotelRoom::where('business_id', $locked->business_id)->where('resort_offering_id', $item->resort_offering_id)
                    ->orderBy('id')->lockForUpdate()->get();
                if ($rooms->isEmpty()) {
                    $problems[] = "{$this->typeName($item)} has no rooms yet. Add them on Rooms first.";

                    continue;
                }
                $blockers = $this->blockers($rooms->pluck('id')->all(), $open, $item->id, true);
                $free = $rooms->filter(fn (HotelRoom $r) => $r->isActive() && ! in_array($r->id, $current, true) && ($blockers[$r->id] ?? []) === [])
                    ->sortBy([['sort_order', 'asc'], ['identifier_key', 'asc']])->values();
                if ($free->count() < $missing) {
                    $problems[] = $this->notEnough($item, $missing, $free->count(), $rooms, $blockers);

                    continue;
                }
                $this->write($locked, $item, array_merge($current, $free->take($missing)->pluck('id')->all()), $open, $actor);
                $given += $missing;
            }

            if ($problems !== []) {
                throw ValidationException::withMessages(['rooms' => implode(' ', $problems)]);
            }
            if ($given === 0) {
                throw ValidationException::withMessages(['rooms' => 'Every booked room already has a room.']);
            }

            return $given;
        });
    }

    /** Take an item's rooms off its remaining nights (past nights stay as history). */
    public function unassign(Booking $booking, int $itemId): void
    {
        DB::transaction(function () use ($booking, $itemId) {
            $locked = $this->lockReservation($booking);
            $item = $this->item($locked, $itemId);
            $open = $this->openNights($item, $this->availability->today());
            BookingRoomNight::where('booking_item_id', $item->id)->whereIn('night', $open)->delete();
        });
    }

    /**
     * Cancel, reject, no-show, expiry: the reservation's rooms are free again. Called
     * by ResortReservationService inside the status change's transaction, after the
     * allocations are released. Resorts have no rows, so nothing changes for them.
     */
    public function releaseFor(Booking $booking): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Room nights are released only inside the status change transaction.');
        }
        BookingRoomNight::where('booking_id', $booking->id)->delete();
    }

    /**
     * Phase 2 room changes respect assignments: refuse while the (locked) room is given
     * to a reservation on any night in [from, to] (to = null: any later night).
     */
    public function assertRoomNotAssigned(HotelRoom $room, string $from, ?string $to, string $doing): void
    {
        $nights = BookingRoomNight::where('hotel_room_id', $room->id)->where('night', '>=', $from)
            ->when($to, fn ($q) => $q->where('night', '<=', $to))
            ->sharedLock()->with('booking:id,booking_number')->orderBy('night')->get();
        if ($nights->isEmpty()) {
            return;
        }
        $stays = $nights->groupBy('booking_id')->map(fn ($n) => $n->first()->booking?->booking_number.' on '.$this->range($n->pluck('night')->map->toDateString()->all()))->values();

        throw ValidationException::withMessages(['rooms' => "Room {$room->identifier} is given to ".$stays->join('; ').". Move that guest to another room before you {$doing}."]);
    }

    /** A room that ever hosted a stay is kept (deactivate it instead). */
    public function assertNeverAssigned(HotelRoom $room): void
    {
        if (BookingRoomNight::where('hotel_room_id', $room->id)->sharedLock()->exists()) {
            throw ValidationException::withMessages(['rooms' => "Room {$room->identifier} has reservations on record, so it can't be removed. Deactivate it instead."]);
        }
    }

    // ------------------------------------------------------------------ internals

    /** Confirmed hotel reservation whose stay is not over. */
    public function canAssign(Booking $booking): bool
    {
        return $this->whyNot($booking) === null;
    }

    private function whyNot(Booking $booking): ?string
    {
        $booking->loadMissing('business.category');
        if (! $booking->isResortReservation() || ! $booking->business || ! ResortClassificationService::isHotel($booking->business)) {
            return 'Rooms are given only to hotel reservations.';
        }
        if ($booking->status === Booking::STATUS_PENDING) {
            return 'Confirm the reservation before choosing rooms.';
        }
        if ($booking->status !== Booking::STATUS_CONFIRMED) {
            return 'This reservation is '.str_replace('_', '-', $booking->status).', so it has no rooms to give.';
        }
        if ($booking->check_out_date && $this->availability->today() >= $booking->check_out_date->toDateString()) {
            return 'This stay is over.';
        }

        return null;
    }

    private function lockReservation(Booking $booking): Booking
    {
        /** @var Booking $locked */
        $locked = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
        if ($why = $this->whyNot($locked)) {
            throw ValidationException::withMessages(['rooms' => $why]);
        }

        return $locked;
    }

    /** The reservation's room-type lines (overnight, by units). */
    private function roomItems(Booking $booking): Collection
    {
        $items = $booking->relationLoaded('items') ? $booking->items : $booking->items()->get();

        return $items->filter(fn (BookingItem $i) => $i->resort_offering_id && $i->booking_mode === 'overnight' && $i->end_date
            && $this->unitsOf($i) > 0 && $this->nightsOf($i) !== [])->sortBy('id')->values();
    }

    private function item(Booking $booking, int $itemId): BookingItem
    {
        $item = $this->roomItems($booking)->firstWhere('id', $itemId);
        if (! $item) {
            throw ValidationException::withMessages(['booking_item_id' => 'Choose a room line of this reservation.']);
        }

        return $item;
    }

    private function unitsOf(BookingItem $item): int
    {
        return (int) ($item->allocated_quantity ?: $item->units ?: 0);
    }

    /** @return list<string> occupied nights: check-in … the night before check-out */
    private function nightsOf(BookingItem $item): array
    {
        $nights = [];
        $end = CarbonImmutable::parse($item->end_date);
        for ($d = CarbonImmutable::parse($item->start_date); $d->lt($end); $d = $d->addDay()) {
            $nights[] = $d->toDateString();
        }

        return $nights;
    }

    /** @return list<string> the nights that can still change (tonight and later) */
    private function openNights(BookingItem $item, string $today): array
    {
        return array_values(array_filter($this->nightsOf($item), fn ($n) => $n >= $today));
    }

    /** Rooms an item uses on one night. */
    private function roomsOn(BookingItem $item, ?string $night): Collection
    {
        if (! $night) {
            return collect();
        }
        $ids = BookingRoomNight::where('booking_item_id', $item->id)->where('night', $night)->pluck('hotel_room_id');

        return HotelRoom::whereIn('id', $ids)->orderBy('sort_order')->orderBy('identifier_key')->get();
    }

    /**
     * Why each room can't take these nights: maintenance, or another reservation.
     *
     * @param  list<int>  $roomIds
     * @param  list<string>  $nights
     * @return array<int, list<string>>
     */
    private function blockers(array $roomIds, array $nights, int $exceptItemId, bool $lock): array
    {
        if ($roomIds === [] || $nights === []) {
            return [];
        }
        $out = [];
        $from = min($nights);
        $to = max($nights);
        $maintenance = HotelRoomMaintenance::whereIn('hotel_room_id', $roomIds)->overlapping($from, $to)
            ->when($lock, fn ($q) => $q->sharedLock())->orderBy('start_date')->get();
        foreach ($maintenance as $m) {
            $out[$m->hotel_room_id][] = 'Maintenance '.$this->range([max($from, $m->start_date->toDateString()), min($to, $m->end_date->toDateString())]).($m->reason ? " ({$m->reason})" : '');
        }
        $taken = BookingRoomNight::whereIn('hotel_room_id', $roomIds)->whereBetween('night', [$from, $to])
            ->where('booking_item_id', '!=', $exceptItemId)
            ->when($lock, fn ($q) => $q->sharedLock())->with('booking:id,booking_number')->orderBy('night')->get();
        foreach ($taken->groupBy(fn ($n) => $n->hotel_room_id.'|'.$n->booking_id) as $group) {
            $first = $group->first();
            $out[$first->hotel_room_id][] = 'Given to '.$first->booking?->booking_number.' on '.$this->range($group->pluck('night')->map->toDateString()->all());
        }

        return $out;
    }

    /**
     * @param  list<int>  $roomIds
     * @param  Collection<int, HotelRoom>  $rooms  locked, keyed by id
     * @param  list<string>  $open
     */
    private function validateRooms(Booking $booking, BookingItem $item, array $roomIds, Collection $rooms, array $open): void
    {
        $problems = [];
        $blockers = $this->blockers($roomIds, $open, $item->id, true);
        foreach ($roomIds as $id) {
            /** @var HotelRoom|null $room */
            $room = $rooms->get($id);
            if (! $room || (int) $room->business_id !== (int) $booking->business_id) {
                $problems[] = 'Choose rooms of this hotel.';

                continue;
            }
            if ((int) $room->resort_offering_id !== (int) $item->resort_offering_id) {
                $problems[] = "Room {$room->identifier} is not a {$this->typeName($item)}.";

                continue;
            }
            if (! $room->isActive()) {
                $problems[] = "Room {$room->identifier} is inactive.";

                continue;
            }
            if ($blockers[$id] ?? []) {
                $problems[] = "Room {$room->identifier} is not free every night of this stay: ".implode('; ', $blockers[$id]).'.';
            }
        }
        if ($problems !== []) {
            throw ValidationException::withMessages(['rooms' => implode(' ', array_unique($problems))]);
        }
    }

    /**
     * Replace the item's rooms on its open nights. The UNIQUE(room, night) key is the
     * backstop: a race that slips past the checks gets the same answer, never a 500.
     *
     * @param  list<int>  $roomIds
     * @param  list<string>  $open
     */
    private function write(Booking $booking, BookingItem $item, array $roomIds, array $open, User $actor): void
    {
        BookingRoomNight::where('booking_item_id', $item->id)->whereIn('night', $open)->delete();
        $now = now();
        $rows = [];
        foreach ($roomIds as $roomId) {
            foreach ($open as $night) {
                $rows[] = ['booking_id' => $booking->id, 'booking_item_id' => $item->id, 'hotel_room_id' => $roomId, 'night' => $night,
                    'assigned_by' => $actor->id, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        try {
            foreach (array_chunk($rows, 500) as $chunk) {
                BookingRoomNight::insert($chunk);
            }
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000' || str_contains(strtolower($e->getMessage()), 'unique')) {
                throw ValidationException::withMessages(['rooms' => 'That room was just given to another reservation for one of these nights. Choose another room.']);
            }
            throw $e;
        }
    }

    /** @param  Collection<int, HotelRoom>  $rooms */
    private function notEnough(BookingItem $item, int $missing, int $free, Collection $rooms, array $blockers): string
    {
        $why = $rooms->map(fn (HotelRoom $r) => ! $r->isActive() ? "{$r->identifier}: inactive" : (($blockers[$r->id] ?? []) ? "{$r->identifier}: ".implode('; ', $blockers[$r->id]) : null))
            ->filter()->values();

        return "{$this->typeName($item)}: {$missing} ".str('room')->plural($missing)." needed for every night of the stay, {$free} free"
            .($why->isNotEmpty() ? ' ('.$why->join(' · ').')' : '').'. Move a guest to another room first, or choose rooms yourself.';
    }

    private function typeName(BookingItem $item): string
    {
        return $item->description ?: ($item->resortOffering?->name ?? 'room type');
    }

    /** @param  list<string>  $dates  ascending Y-m-d */
    private function range(array $dates): string
    {
        $first = CarbonImmutable::parse(min($dates));
        $last = CarbonImmutable::parse(max($dates));

        return $first->equalTo($last) ? $first->format('M j') : $first->format('M j').'–'.$last->format($first->month === $last->month ? 'j' : 'M j');
    }
}
