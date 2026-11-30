<?php

namespace App\Services;

use App\Models\HotelRoom;
use App\Models\HotelRoomMaintenance;
use App\Models\ResortOffering;
use App\Models\ResortOfferingAllocation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Hotels Phase 2: nightly inventory of a hotel room type from its physical rooms.
 *
 * - A room type with physical rooms: a night's capacity = its `active` rooms
 *   minus the distinct active rooms under maintenance that night (overlapping
 *   periods of one room count once). Its inventory_quantity is kept equal to
 *   the active room count, so the type and its rooms never disagree.
 * - A room type without physical rooms (Phase 1) keeps its typed count.
 * - Resort offerings never have rooms here: always their typed count.
 *
 * Changes that lower capacity (deactivate, delete, move a room, add
 * maintenance) go through reduce(), which refuses a change that would leave
 * fewer rooms than are already reserved on any night. It locks the room type's
 * future allocation rows first (the same rows a reservation locks), then the
 * rooms: the order every reservation uses, so the two never interleave.
 */
class HotelRoomInventory
{
    /** True when the room type's inventory comes from physical rooms. */
    public function managesRooms(ResortOffering $offering): bool
    {
        return HotelRoom::where('resort_offering_id', $offering->id)->exists();
    }

    /**
     * Capacity of one room type for each night (Y-m-d => rooms).
     * $lock: read rooms and maintenance with a shared lock (inside a reservation's
     * transaction), so a capacity change committed meanwhile is seen.
     *
     * @param  list<string>  $dates
     * @return array<string, int>
     */
    public function capacityByDate(ResortOffering $offering, array $dates, bool $lock = false): array
    {
        $typed = array_fill_keys($dates, (int) $offering->inventory_quantity);
        if ($dates === []) {
            return [];
        }

        $rooms = HotelRoom::where('resort_offering_id', $offering->id)->when($lock, fn ($q) => $q->sharedLock())->get(['id', 'status']);
        if ($rooms->isEmpty()) {
            return $typed;
        }
        $activeIds = $rooms->where('status', HotelRoom::STATUS_ACTIVE)->pluck('id')->all();
        $maintenance = $activeIds === [] ? collect() : HotelRoomMaintenance::whereIn('hotel_room_id', $activeIds)
            ->overlapping(min($dates), max($dates))
            ->when($lock, fn ($q) => $q->sharedLock())
            ->get(['hotel_room_id', 'start_date', 'end_date']);

        $capacity = [];
        foreach ($dates as $date) {
            $down = $maintenance->filter(fn ($m) => $m->start_date->toDateString() <= $date && $m->end_date->toDateString() >= $date)
                ->pluck('hotel_room_id')->unique()->count();
            $capacity[$date] = max(0, count($activeIds) - $down);
        }

        return $capacity;
    }

    /** Keep the room type's count equal to its active rooms (only once it has rooms). */
    public function syncInventory(ResortOffering $offering): void
    {
        if (! $this->managesRooms($offering)) {
            return;
        }
        $active = HotelRoom::where('resort_offering_id', $offering->id)->where('status', HotelRoom::STATUS_ACTIVE)->count();
        if ((int) $offering->inventory_quantity !== $active) {
            $offering->forceFill(['inventory_quantity' => $active])->save();
        }
    }

    /**
     * Run a change to rooms or maintenance of these room types, then check every
     * future night: if any would have fewer rooms than are reserved, undo the
     * change and refuse it. Must run inside the caller's transaction.
     *
     * @param  list<ResortOffering>  $offerings
     */
    public function reduce(array $offerings, callable $change): mixed
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Room inventory changes only inside a database transaction.');
        }
        $offerings = collect($offerings)->filter()->unique('id')->sortBy('id')->values();
        $today = CarbonImmutable::now(ResortAvailabilityService::TZ)->toDateString();

        // 1. The room types' future allocation rows (and the gaps between them), locked
        //    in a fixed order: a reservation for these nights waits for this change.
        $reserved = [];
        foreach ($offerings as $o) {
            $reserved[$o->id] = ResortOfferingAllocation::where('resort_offering_id', $o->id)
                ->where('date', '>=', $today)->orderBy('date')->lockForUpdate()->get()
                ->filter(fn ($a) => $a->reserved_quantity > 0)
                ->mapWithKeys(fn ($a) => [$a->date->toDateString() => (int) $a->reserved_quantity]);
        }

        // 2. The change itself.
        $result = $change();

        // 3. Every night that has reservations must still have enough rooms.
        $problems = [];
        foreach ($offerings as $o) {
            $o->refresh();
            $this->syncInventory($o);
            $nights = $reserved[$o->id]->keys()->all();
            foreach ($this->capacityByDate($o, $nights) as $night => $rooms) {
                if ($reserved[$o->id][$night] > $rooms) {
                    $problems[] = sprintf('%s: %d booked on %s, only %d room%s would be left',
                        $o->name, $reserved[$o->id][$night], CarbonImmutable::parse($night)->format('M j, Y'), $rooms, $rooms === 1 ? '' : 's');
                }
            }
        }
        if ($problems !== []) {
            throw ValidationException::withMessages(['rooms' => 'This would leave fewer rooms than are already booked. '
                .implode('; ', array_slice($problems, 0, 5)).(count($problems) > 5 ? ' (and '.(count($problems) - 5).' more nights)' : '').'.']);
        }

        return $result;
    }
}
