<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingRoomNight;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\HotelRoom;
use App\Models\Municipality;
use App\Models\ResortOffering;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Hotels Phase 3 (docs/hotels-phase0-audit.md §11.3–11.4): physical rooms for
 * confirmed hotel reservations — validation, change / unassign, auto-assign on
 * request, release with the reservation, Phase 2 room changes respecting
 * assignments, the database backstops, and resorts untouched.
 */
class HotelRoomAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $tourist;

    private Business $hotel;

    private ResortOffering $deluxe;

    private ResortOffering $family;

    private int $ref = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Tuesday 1 Dec 2026, 9 AM Philippine time.
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'Asia/Manila'));
        $this->owner = $this->user('owner@example.com', 'business_owner');
        $this->tourist = $this->user('ana@example.com', 'tourist');
        $this->hotel = $this->business($this->owner, 'Bansud Bay Hotel', 'Hotel');
        $this->deluxe = $this->roomType($this->hotel, 'Deluxe Queen', 1);
        $this->family = $this->roomType($this->hotel, 'Family Suite', 1);
        $this->addRooms($this->deluxe, ['101', '102', '103']);
        $this->addRooms($this->family, ['201']);
    }

    // ------------------------------------------------------------ fixtures

    private function user(string $email, string $role): User
    {
        return User::create(['email' => $email, 'name' => Str::before($email, '@'), 'password' => Hash::make('x'), 'role' => $role, 'account_status' => 'approved']);
    }

    private function business(User $owner, string $name, string $category): Business
    {
        return Business::create([
            'owner_id' => $owner->id, 'business_category_id' => BusinessCategory::firstOrCreate(['name' => $category])->id,
            'municipality_id' => Municipality::firstOrCreate(['name' => 'Bansud'], ['district' => '2', 'province' => 'Oriental Mindoro'])->id,
            'business_name' => $name, 'status' => 'approved',
        ]);
    }

    private function roomType(Business $b, string $name, int $count): ResortOffering
    {
        return ResortOffering::create([
            'business_id' => $b->id, 'category' => 'room', 'name' => $name, 'booking_mode' => 'overnight', 'pricing_basis' => 'per_night',
            'price' => 2000, 'inventory_mode' => 'units', 'inventory_quantity' => $count, 'max_guests' => 4, 'min_quantity' => 1,
            'is_published' => true, 'bookable_independently' => true,
        ]);
    }

    private function addRooms(ResortOffering $type, array $identifiers, ?User $owner = null): void
    {
        $this->actingAs($owner ?? $this->owner, 'sanctum')->postJson("/api/business-owner/businesses/{$type->business_id}/hotel-rooms", [
            'resort_offering_id' => $type->id, 'identifiers' => $identifiers,
        ])->assertCreated();
    }

    private function room(string $identifier, ?Business $b = null): HotelRoom
    {
        return HotelRoom::where('business_id', ($b ?? $this->hotel)->id)->where('identifier_key', HotelRoom::keyFor($identifier))->firstOrFail();
    }

    /** A pending reservation (pay at the hotel). */
    private function reserve(ResortOffering $type, int $rooms, string $in, string $out, ?Business $b = null): Booking
    {
        $id = $this->actingAs($this->tourist, 'sanctum')->postJson('/api/tourist/resorts/'.($b ?? $this->hotel)->id.'/reservations', [
            'check_in' => $in, 'check_out' => $out, 'guests' => $rooms * 2, 'lines' => [['offering_id' => $type->id, 'quantity' => $rooms, 'guests' => $rooms * 2]],
            'customer_name' => 'Ana', 'customer_phone' => '09171234567', 'client_reference' => 'r'.(++$this->ref),
        ])->assertCreated()->json('data.id');

        return Booking::findOrFail($id);
    }

    private function confirmed(ResortOffering $type, int $rooms, string $in, string $out): Booking
    {
        $b = $this->reserve($type, $rooms, $in, $out);
        $this->setStatus($b, 'confirmed')->assertOk();

        return $b->fresh();
    }

    private function setStatus(Booking $b, string $status, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner, 'sanctum')->patchJson("/api/business-owner/bookings/{$b->id}/status", ['status' => $status, 'reason' => 'Owner reason']);
    }

    private function itemId(Booking $b): int
    {
        return (int) $b->items()->value('id');
    }

    private function assign(Booking $b, array $identifiers, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner, 'sanctum')->putJson("/api/business-owner/bookings/{$b->id}/rooms", [
            'booking_item_id' => $this->itemId($b), 'room_ids' => array_map(fn ($i) => $this->room($i)->id, $identifiers),
        ]);
    }

    /** @return array<string, list<string>> night => room numbers */
    private function nights(Booking $b): array
    {
        return BookingRoomNight::where('booking_id', $b->id)->with('room')->orderBy('night')->get()
            ->groupBy(fn ($n) => $n->night->toDateString())->map(fn ($g) => $g->map(fn ($n) => $n->room->identifier)->sort()->values()->all())->all();
    }

    private function roomsError($response): string
    {
        return (string) $response->assertStatus(422)->json('errors.rooms.0');
    }

    // ------------------------------------------------------------ assigning

    public function test_the_owner_gives_a_confirmed_stay_a_room_for_every_night_but_the_check_out_day(): void
    {
        $b = $this->confirmed($this->deluxe, 1, '2026-12-05', '2026-12-08');

        $this->assign($b, ['102'])->assertOk()->assertJsonPath('data.items.0.rooms.0.identifier', '102')->assertJsonPath('data.items.0.complete', true)
            ->assertJsonPath('data.needs_room', false);
        $this->assertSame(['2026-12-05' => ['102'], '2026-12-06' => ['102'], '2026-12-07' => ['102']], $this->nights($b));

        // Owner list: the room number; overview: candidates with why the others are (not) free.
        $row = collect($this->actingAs($this->owner, 'sanctum')->getJson('/api/business-owner/bookings')->assertOk()->json('data'))->firstWhere('id', $b->id);
        $this->assertSame(['rooms' => ['102'], 'needs_room' => false], $row['room_assignment']);
        $candidates = collect($this->actingAs($this->owner, 'sanctum')->getJson("/api/business-owner/bookings/{$b->id}/rooms")->assertOk()->json('data.items.0.candidates'));
        $this->assertSame(['101', '102', '103'], $candidates->pluck('identifier')->all());
        $this->assertTrue($candidates->firstWhere('identifier', '102')['assigned']);

        // P3-D5: the tourist never sees the room number before check-in (Phase 4).
        $tourist = $this->actingAs($this->tourist, 'sanctum')->getJson("/api/tourist/reservations/{$b->id}")->assertOk();
        $this->assertStringNotContainsString('"102"', $tourist->getContent());
        $this->assertArrayNotHasKey('room_assignment', $tourist->json('data'));
    }

    public function test_an_unassigned_confirmed_stay_needs_a_room_and_pending_or_ended_reservations_cannot_get_one(): void
    {
        $pending = $this->reserve($this->deluxe, 1, '2026-12-05', '2026-12-06');
        $this->assertSame('Confirm the reservation before choosing rooms.', $this->roomsError($this->assign($pending, ['101'])));

        $confirmed = $this->confirmed($this->deluxe, 1, '2026-12-10', '2026-12-11');
        $row = collect($this->actingAs($this->owner, 'sanctum')->getJson('/api/business-owner/bookings')->json('data'))->firstWhere('id', $confirmed->id);
        $this->assertTrue($row['room_assignment']['needs_room']);
        $this->actingAs($this->owner, 'sanctum')->getJson("/api/business-owner/bookings/{$confirmed->id}/rooms")
            ->assertJsonPath('data.needs_room', true)->assertJsonPath('data.can_assign', true);

        $this->setStatus($confirmed, 'cancelled')->assertOk();
        $this->assertStringContainsString('cancelled', $this->roomsError($this->assign($confirmed, ['101'])));

        // Another owner: forbidden; a resort reservation: not a hotel.
        $other = $this->user('other@example.com', 'business_owner');
        $b = $this->confirmed($this->deluxe, 1, '2026-12-12', '2026-12-13');
        $this->assign($b, ['101'], $other)->assertForbidden();
        $resortOwner = $this->user('resort@example.com', 'business_owner');
        $resort = $this->business($resortOwner, 'Sunset Resort', 'Resort');
        $cottage = $this->roomType($resort, 'Garden Room', 2);
        $rb = $this->reserve($cottage, 1, '2026-12-05', '2026-12-06', $resort);
        $this->actingAs($resortOwner, 'sanctum')->getJson("/api/business-owner/bookings/{$rb->id}/rooms")->assertStatus(422)
            ->assertJsonPath('message', 'Rooms are given only to hotel reservations.');
    }

    public function test_a_room_must_be_of_this_hotel_and_room_type_active_and_out_of_maintenance_every_night(): void
    {
        $b = $this->confirmed($this->deluxe, 1, '2026-12-05', '2026-12-08');

        $this->assertSame('Room 201 is not a Deluxe Queen.', $this->roomsError($this->assign($b, ['201'])));

        $otherOwner = $this->user('o2@example.com', 'business_owner');
        $other = $this->business($otherOwner, 'Other Hotel', 'Hotel');
        $this->addRooms($this->roomType($other, 'Deluxe Queen', 1), ['101'], $otherOwner);
        $this->actingAs($this->owner, 'sanctum')->putJson("/api/business-owner/bookings/{$b->id}/rooms", [
            'booking_item_id' => $this->itemId($b), 'room_ids' => [$this->room('101', $other)->id],
        ])->assertStatus(422)->assertJsonPath('errors.rooms.0', 'Choose rooms of this hotel.');

        $this->actingAs($this->owner, 'sanctum')->putJson("/api/business-owner/businesses/{$this->hotel->id}/hotel-rooms/{$this->room('103')->id}", ['status' => 'inactive'])->assertOk();
        $this->assertSame('Room 103 is inactive.', $this->roomsError($this->assign($b, ['103'])));

        // Maintenance on the last night only: refused (every night), named.
        $this->actingAs($this->owner, 'sanctum')->postJson("/api/business-owner/businesses/{$this->hotel->id}/hotel-rooms/{$this->room('101')->id}/maintenance", [
            'start_date' => '2026-12-07', 'end_date' => '2026-12-09', 'reason' => 'Aircon repair',
        ])->assertCreated();
        $this->assertSame('Room 101 is not free every night of this stay: Maintenance Dec 7 (Aircon repair).', $this->roomsError($this->assign($b, ['101'])));
        $this->assertSame([], $this->nights($b));
    }

    public function test_one_room_never_goes_to_two_overlapping_stays_but_check_out_day_is_free_for_the_next_guest(): void
    {
        $first = $this->confirmed($this->deluxe, 1, '2026-12-05', '2026-12-08');
        $this->assign($first, ['101'])->assertOk();

        $overlap = $this->confirmed($this->deluxe, 1, '2026-12-07', '2026-12-09');
        $this->assertSame("Room 101 is not free every night of this stay: Given to {$first->booking_number} on Dec 7.", $this->roomsError($this->assign($overlap, ['101'])));

        $next = $this->confirmed($this->deluxe, 1, '2026-12-08', '2026-12-10'); // arrives the day the first leaves
        $this->assign($next, ['101'])->assertOk();
        $this->assertSame(['2026-12-08' => ['101'], '2026-12-09' => ['101']], $this->nights($next));
    }

    public function test_a_stay_of_two_rooms_gets_two_different_rooms_and_never_more_than_it_booked(): void
    {
        $b = $this->confirmed($this->deluxe, 2, '2026-12-05', '2026-12-07');

        $this->assign($b, ['101'])->assertOk()->assertJsonPath('data.items.0.complete', false)->assertJsonPath('data.needs_room', true);
        $this->assign($b, ['101', '102'])->assertOk()->assertJsonPath('data.items.0.complete', true);
        $this->assertSame(['2026-12-05' => ['101', '102'], '2026-12-06' => ['101', '102']], $this->nights($b));

        $this->assertStringContainsString('choose at most that many', $this->roomsError($this->assign($b, ['101', '102', '103'])));
        $this->actingAs($this->owner, 'sanctum')->putJson("/api/business-owner/bookings/{$b->id}/rooms", [
            'booking_item_id' => $this->itemId($b), 'room_ids' => [$this->room('101')->id, $this->room('101')->id],
        ])->assertStatus(422)->assertJsonValidationErrors('room_ids.0');
    }

    public function test_changing_rooms_checks_the_new_room_before_the_old_one_is_let_go(): void
    {
        $a = $this->confirmed($this->deluxe, 1, '2026-12-05', '2026-12-08');
        $b = $this->confirmed($this->deluxe, 1, '2026-12-06', '2026-12-07');
        $this->assign($a, ['101'])->assertOk();
        $this->assign($b, ['102'])->assertOk();

        // 102 is taken on Dec 6: refused, and A keeps 101 on every night.
        $this->roomsError($this->assign($a, ['102']));
        $this->assertSame(['2026-12-05' => ['101'], '2026-12-06' => ['101'], '2026-12-07' => ['101']], $this->nights($a));

        $this->assign($a, ['103'])->assertOk();
        $this->assertSame(['2026-12-05' => ['103'], '2026-12-06' => ['103'], '2026-12-07' => ['103']], $this->nights($a));

        // Unassign: the stay needs a room again.
        $this->actingAs($this->owner, 'sanctum')->deleteJson("/api/business-owner/bookings/{$a->id}/rooms/{$this->itemId($a)}")->assertOk()
            ->assertJsonPath('data.needs_room', true);
        $this->assertSame([], $this->nights($a));
    }

    public function test_after_the_stay_begins_only_tonight_and_later_change_and_past_nights_stay_as_history(): void
    {
        $b = $this->confirmed($this->deluxe, 1, '2026-12-05', '2026-12-08');
        $this->assign($b, ['101'])->assertOk();

        $this->travelTo(CarbonImmutable::parse('2026-12-06 15:00', 'Asia/Manila'));
        $this->assign($b, ['102'])->assertOk()->assertJsonPath('data.items.0.changes_from', '2026-12-06');
        $this->assertSame(['2026-12-05' => ['101'], '2026-12-06' => ['102'], '2026-12-07' => ['102']], $this->nights($b));

        $this->travelTo(CarbonImmutable::parse('2026-12-08 09:00', 'Asia/Manila'));
        $this->assertSame('This stay is over.', $this->roomsError($this->assign($b, ['103'])));
    }

    // ------------------------------------------------------------ auto-assign (P3-D2, P3-D1)

    public function test_auto_assign_fills_missing_rooms_only_when_asked_and_names_the_blocking_stays_when_no_room_is_free_all_stay(): void
    {
        $b = $this->confirmed($this->deluxe, 2, '2026-12-05', '2026-12-07');
        $this->assertSame([], $this->nights($b)); // confirming never assigns by itself

        $this->actingAs($this->owner, 'sanctum')->postJson("/api/business-owner/bookings/{$b->id}/rooms/auto")->assertOk()
            ->assertJsonPath('message', '2 rooms given.');
        $this->assertSame(['2026-12-05' => ['101', '102'], '2026-12-06' => ['101', '102']], $this->nights($b));
        $this->assertSame('Every booked room already has a room.', $this->roomsError($this->actingAs($this->owner, 'sanctum')->postJson("/api/business-owner/bookings/{$b->id}/rooms/auto")));

        // P3-D1: every night has a free room, but no ONE room is free both nights → refuse, never split.
        $this->setStatus($b, 'cancelled')->assertOk(); // frees 101 and 102
        $x = $this->confirmed($this->deluxe, 1, '2026-12-05', '2026-12-06');
        $w = $this->confirmed($this->deluxe, 1, '2026-12-05', '2026-12-06');
        $y = $this->confirmed($this->deluxe, 1, '2026-12-06', '2026-12-07');
        $this->assign($x, ['101'])->assertOk();
        $this->assign($w, ['103'])->assertOk();
        $this->assign($y, ['102'])->assertOk();
        $d = $this->confirmed($this->deluxe, 1, '2026-12-05', '2026-12-07'); // 2 sold on Dec 5, 1 on Dec 6: bookable

        $message = $this->roomsError($this->actingAs($this->owner, 'sanctum')->postJson("/api/business-owner/bookings/{$d->id}/rooms/auto"));
        $this->assertStringContainsString('Deluxe Queen: 1 room needed for every night of the stay, 0 free', $message);
        $this->assertStringContainsString("101: Given to {$x->booking_number} on Dec 5", $message);
        $this->assertStringContainsString("102: Given to {$y->booking_number} on Dec 6", $message);
        $this->assertStringContainsString("103: Given to {$w->booking_number} on Dec 5", $message);
        $this->assertStringContainsString('Move a guest to another room first', $message);
        $this->assertSame([], $this->nights($d));

        // The owner moves W from 103 to 102? No — 102 is Y's on Dec 6 only, so W (Dec 5) fits 102; then 103 is free all stay.
        $this->assign($w, ['102'])->assertOk();
        $this->actingAs($this->owner, 'sanctum')->postJson("/api/business-owner/bookings/{$d->id}/rooms/auto")->assertOk()->assertJsonPath('message', '1 room given.');
        $this->assertSame(['2026-12-05' => ['103'], '2026-12-06' => ['103']], $this->nights($d));
    }

    public function test_auto_assign_says_so_when_a_room_type_has_no_rooms_yet(): void
    {
        $suite = $this->roomType($this->hotel, 'Penthouse', 1); // Phase 1 typed count, no rooms
        $b = $this->confirmed($suite, 1, '2026-12-05', '2026-12-06');
        $this->assertSame('Penthouse has no rooms yet. Add them on Rooms first.', $this->roomsError($this->actingAs($this->owner, 'sanctum')->postJson("/api/business-owner/bookings/{$b->id}/rooms/auto")));
        $this->actingAs($this->owner, 'sanctum')->getJson("/api/business-owner/bookings/{$b->id}/rooms")->assertJsonPath('data.items.0.type_has_rooms', false);
    }

    // ------------------------------------------------------------ lifecycle release

    public function test_cancel_no_show_and_tourist_cancel_free_the_rooms_and_a_completed_stay_keeps_them(): void
    {
        $owner = $this->confirmed($this->deluxe, 1, '2026-12-05', '2026-12-07');
        $this->assign($owner, ['101'])->assertOk();
        $this->setStatus($owner, 'cancelled')->assertOk();
        $this->assertSame([], $this->nights($owner));

        $tourist = $this->confirmed($this->deluxe, 1, '2026-12-05', '2026-12-07');
        $this->assign($tourist, ['101'])->assertOk(); // free again
        $this->actingAs($this->tourist, 'sanctum')->postJson("/api/tourist/reservations/{$tourist->id}/cancel", ['reason' => 'Plans changed'])->assertOk();
        $this->assertSame([], $this->nights($tourist));

        $noShow = $this->confirmed($this->deluxe, 1, '2026-12-02', '2026-12-04');
        $done = $this->confirmed($this->deluxe, 1, '2026-12-02', '2026-12-03');
        $this->assign($noShow, ['102'])->assertOk();
        $this->assign($done, ['103'])->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00', 'Asia/Manila'));
        $this->setStatus($noShow, 'no_show')->assertOk();
        $this->setStatus($done, 'completed')->assertOk();
        $this->assertSame([], $this->nights($noShow));
        $this->assertSame(['2026-12-02' => ['103']], $this->nights($done));
    }

    // ------------------------------------------------------------ Phase 2 changes respect assignments

    public function test_an_assigned_room_cannot_be_deactivated_moved_put_under_maintenance_or_removed(): void
    {
        $b = $this->confirmed($this->deluxe, 1, '2026-12-05', '2026-12-07');
        $this->assign($b, ['101'])->assertOk();
        $room = $this->room('101');
        $url = "/api/business-owner/businesses/{$this->hotel->id}/hotel-rooms/{$room->id}";
        $given = "Room 101 is given to {$b->booking_number} on Dec 5–6.";

        $this->assertSame("{$given} Move that guest to another room before you deactivate it.", $this->roomsError($this->actingAs($this->owner, 'sanctum')->putJson($url, ['status' => 'inactive'])));
        $this->assertSame("{$given} Move that guest to another room before you move it to another room type.", $this->roomsError($this->actingAs($this->owner, 'sanctum')->putJson($url, ['resort_offering_id' => $this->family->id])));
        $this->assertStringContainsString('before you take it out of service on those nights', $this->roomsError(
            $this->actingAs($this->owner, 'sanctum')->postJson("{$url}/maintenance", ['start_date' => '2026-12-06', 'end_date' => '2026-12-06', 'reason' => 'Paint'])));
        $this->actingAs($this->owner, 'sanctum')->postJson("{$url}/maintenance", ['start_date' => '2026-12-07', 'end_date' => '2026-12-08', 'reason' => 'Paint'])->assertCreated(); // check-out day on
        $this->assertSame("Room 101 has reservations on record, so it can't be removed. Deactivate it instead.", $this->roomsError($this->actingAs($this->owner, 'sanctum')->deleteJson($url)));

        // Renaming / details are fine; and after the stay moves to 102, 101 can be deactivated.
        $this->actingAs($this->owner, 'sanctum')->putJson($url, ['details' => 'Sea view'])->assertOk();
        $this->assign($b, ['102'])->assertOk();
        $this->actingAs($this->owner, 'sanctum')->putJson($url, ['status' => 'inactive'])->assertOk();
        $this->assertSame('inactive', $room->fresh()->status);
    }

    // ------------------------------------------------------------ database backstops

    public function test_the_database_refuses_a_room_under_another_hotels_room_type_and_a_room_twice_on_one_night(): void
    {
        $otherOwner = $this->user('o3@example.com', 'business_owner');
        $other = $this->business($otherOwner, 'Other Hotel', 'Hotel');
        $theirType = $this->roomType($other, 'Standard', 1);

        // P3-D4: composite FK (resort_offering_id, business_id) → resort_offerings (id, business_id).
        HotelRoom::create(['business_id' => $other->id, 'resort_offering_id' => $theirType->id, 'identifier' => 'S1', 'identifier_key' => 's1']); // same hotel: fine
        try {
            HotelRoom::create(['business_id' => $this->hotel->id, 'resort_offering_id' => $theirType->id, 'identifier' => 'X1', 'identifier_key' => 'x1']);
            $this->fail('A room under another hotel\'s room type was stored.');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('foreign', $e->getMessage());
        }

        $a = $this->confirmed($this->deluxe, 1, '2026-12-05', '2026-12-06');
        $b = $this->confirmed($this->deluxe, 1, '2026-12-05', '2026-12-06');
        BookingRoomNight::create(['booking_id' => $a->id, 'booking_item_id' => $this->itemId($a), 'hotel_room_id' => $this->room('101')->id, 'night' => '2026-12-05']);
        $this->expectException(QueryException::class);
        BookingRoomNight::create(['booking_id' => $b->id, 'booking_item_id' => $this->itemId($b), 'hotel_room_id' => $this->room('101')->id, 'night' => '2026-12-05']);
    }

    // ------------------------------------------------------------ resorts untouched

    public function test_resort_reservations_keep_their_count_based_flow_and_never_get_room_nights(): void
    {
        $resortOwner = $this->user('resort2@example.com', 'business_owner');
        $resort = $this->business($resortOwner, 'Sunset Resort', 'Resort');
        $room = $this->roomType($resort, 'Garden Room', 1);

        $first = $this->reserve($room, 1, '2026-12-05', '2026-12-06', $resort);
        $this->actingAs($this->tourist, 'sanctum')->postJson("/api/tourist/resorts/{$resort->id}/reservations", [
            'check_in' => '2026-12-05', 'check_out' => '2026-12-06', 'guests' => 2, 'lines' => [['offering_id' => $room->id, 'quantity' => 1, 'guests' => 2]],
            'customer_name' => 'Ana', 'customer_phone' => '09171234567', 'client_reference' => 'resort-full',
        ])->assertStatus(422); // the typed count of 1 is used up
        $this->setStatus($first, 'confirmed', $resortOwner)->assertOk();
        $this->setStatus($first, 'cancelled', $resortOwner)->assertOk();
        $this->reserve($room, 1, '2026-12-05', '2026-12-06', $resort); // released: bookable again
        $this->assertSame(0, BookingRoomNight::count());
        $this->assertSame(0, HotelRoom::where('business_id', $resort->id)->count());
    }
}
