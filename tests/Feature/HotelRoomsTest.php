<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\HotelRoom;
use App\Models\HotelRoomMaintenance;
use App\Models\Municipality;
use App\Models\ResortOffering;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Hotels Phase 2 (docs/hotels-phase0-audit.md): physical rooms under room types,
 * maintenance / out-of-order dates, and nightly inventory from them. Tourists
 * still book room types; rooms are not assigned to reservations yet (Phase 3).
 */
class HotelRoomsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $tourist;

    private Business $hotel;

    private ResortOffering $deluxe;   // Phase 1 typed count: 2

    private ResortOffering $family;   // Phase 1 typed count: 1, never given rooms here

    private int $ref = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Tuesday 1 Dec 2026, 9 AM Philippine time.
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'Asia/Manila'));
        $this->owner = $this->user('owner@example.com', 'business_owner');
        $this->tourist = $this->user('ana@example.com', 'tourist');
        $this->hotel = $this->hotelFor($this->owner, 'Bansud Bay Hotel');
        $this->deluxe = $this->roomType($this->hotel, 'Deluxe Queen', 2, 2);
        $this->family = $this->roomType($this->hotel, 'Family Suite', 1, 4);
    }

    private function user(string $email, string $role): User
    {
        return User::create(['email' => $email, 'name' => Str::before($email, '@'), 'password' => Hash::make('x'), 'role' => $role, 'account_status' => 'approved']);
    }

    private function hotelFor(User $owner, string $name): Business
    {
        return Business::create([
            'owner_id' => $owner->id, 'business_category_id' => BusinessCategory::firstOrCreate(['name' => 'Hotel'])->id,
            'municipality_id' => Municipality::firstOrCreate(['name' => 'Bansud'], ['district' => '2', 'province' => 'Oriental Mindoro'])->id,
            'business_name' => $name, 'status' => 'approved',
        ]);
    }

    private function roomType(Business $hotel, string $name, int $rooms, int $guests): ResortOffering
    {
        return ResortOffering::create([
            'business_id' => $hotel->id, 'category' => 'room', 'name' => $name, 'booking_mode' => 'overnight', 'pricing_basis' => 'per_night',
            'price' => 2000, 'inventory_mode' => 'units', 'inventory_quantity' => $rooms, 'max_guests' => $guests, 'min_quantity' => 1,
            'is_published' => true, 'bookable_independently' => true,
        ]);
    }

    private function url(string $suffix = '', ?Business $b = null): string
    {
        return '/api/business-owner/businesses/'.($b ?? $this->hotel)->id.'/hotel-rooms'.$suffix;
    }

    private function owner()
    {
        return $this->actingAs($this->owner, 'sanctum');
    }

    private function addRooms(array $identifiers, ?ResortOffering $type = null, array $extra = [])
    {
        return $this->owner()->postJson($this->url(), $extra + ['resort_offering_id' => ($type ?? $this->deluxe)->id, 'identifiers' => $identifiers]);
    }

    private function room(string $identifier): HotelRoom
    {
        return HotelRoom::where('business_id', $this->hotel->id)->where('identifier_key', HotelRoom::keyFor($identifier))->firstOrFail();
    }

    private function reserve(ResortOffering $type, int $rooms, string $in, string $out)
    {
        return $this->actingAs($this->tourist, 'sanctum')->postJson("/api/tourist/resorts/{$this->hotel->id}/reservations", [
            'check_in' => $in, 'check_out' => $out, 'guests' => $rooms * 2, 'lines' => [['offering_id' => $type->id, 'quantity' => $rooms, 'guests' => $rooms * 2]],
            'customer_name' => 'Ana', 'customer_phone' => '09171234567', 'client_reference' => 'r'.(++$this->ref),
        ]);
    }

    /** @return array<string, int> capacity per night of the room type (tourist calendar) */
    private function capacity(ResortOffering $type, string $from, string $to): array
    {
        $o = collect($this->getJson("/api/tourist/resorts/{$this->hotel->id}/availability?from={$from}&to={$to}")->assertOk()->json('data.offerings'))->firstWhere('id', $type->id);

        return collect($o['dates'])->mapWithKeys(fn ($d) => [$d['date'] => $d['capacity']])->all();
    }

    private function maintenance(string $identifier, string $start, string $end, string $reason = 'Aircon repair')
    {
        return $this->owner()->postJson($this->url('/'.$this->room($identifier)->id.'/maintenance'), ['start_date' => $start, 'end_date' => $end, 'reason' => $reason]);
    }

    // ------------------------------------------------------------ rooms

    public function test_the_owner_adds_rooms_one_or_many_and_the_room_type_counts_them(): void
    {
        $this->addRooms(['101', '102', '103'], extra: ['floor' => '1', 'details' => 'Sea view'])->assertCreated()
            ->assertJsonPath('message', '3 rooms added.')->assertJsonPath('data.0.state', 'available');
        $this->assertSame(3, $this->deluxe->fresh()->inventory_quantity, 'the rooms are the inventory now');
        $this->addRooms([' 104 '])->assertCreated()->assertJsonPath('data.0.identifier', '104');
        $this->assertSame(4, $this->deluxe->fresh()->inventory_quantity);

        $index = $this->owner()->getJson($this->url())->assertOk()->json('data');
        $this->assertCount(4, $index['rooms']);
        $this->assertSame('Sea view', collect($index['rooms'])->firstWhere('identifier', '101')['details']);
        $type = collect($index['room_types'])->firstWhere('id', $this->deluxe->id);
        $this->assertSame([4, 4, 4], [$type['rooms'], $type['active_rooms'], $type['in_service_tonight']]);
        $this->assertSame(['2026-12-05' => 4], $this->capacity($this->deluxe, '2026-12-05', '2026-12-05'));

        // The owner's room-type list says how many rooms each type has.
        $types = collect($this->owner()->getJson("/api/business-owner/businesses/{$this->hotel->id}/resort-offerings")->json('data.offerings'))->keyBy('id');
        $this->assertSame(['total' => 4, 'active' => 4], $types[$this->deluxe->id]['physical_rooms']);
        $this->assertSame(['total' => 0, 'active' => 0], $types[$this->family->id]['physical_rooms']);
    }

    public function test_room_numbers_are_unique_per_hotel_ignoring_case_and_spaces(): void
    {
        $this->addRooms(['A-1'])->assertCreated();
        $this->addRooms(['a-1 '])->assertStatus(422)->assertJsonValidationErrors(['identifiers' => 'This hotel already has room A-1.']);
        $this->addRooms(['201', '201'])->assertStatus(422)->assertJsonValidationErrors('identifiers');
        $this->addRooms(['!bad'])->assertStatus(422);
        $this->assertSame(1, HotelRoom::count());

        $this->addRooms(['B-1'])->assertCreated();
        $this->owner()->putJson($this->url('/'.$this->room('B-1')->id), ['identifier' => 'A-1'])->assertStatus(422)->assertJsonValidationErrors('identifier');
        $this->owner()->putJson($this->url('/'.$this->room('B-1')->id), ['identifier' => 'B-2', 'floor' => '2'])->assertOk()->assertJsonPath('data.identifier', 'B-2');

        // Another hotel may use the same numbers.
        $other = $this->hotelFor($this->owner, 'Second Hotel');
        $otherType = $this->roomType($other, 'Standard', 1, 2);
        $this->owner()->postJson($this->url('', $other), ['resort_offering_id' => $otherType->id, 'identifiers' => ['A-1']])->assertCreated();
    }

    public function test_rooms_belong_to_this_hotels_own_room_types_only(): void
    {
        $other = $this->hotelFor($this->user('other@example.com', 'business_owner'), 'Other Hotel');
        $otherType = $this->roomType($other, 'Standard', 1, 2);

        $this->addRooms(['101'], $otherType)->assertStatus(422)->assertJsonValidationErrors('resort_offering_id');
        $cottage = ResortOffering::create(['business_id' => $this->hotel->id, 'category' => 'cottage', 'name' => 'Old cottage', 'booking_mode' => 'day_use', 'pricing_basis' => 'per_unit', 'price' => 1, 'inventory_mode' => 'units', 'inventory_quantity' => 1, 'min_quantity' => 1, 'is_published' => true, 'bookable_independently' => true]);
        $this->addRooms(['101'], $cottage)->assertStatus(422)->assertJsonValidationErrors('resort_offering_id');

        // Another owner, another hotel's room, and a resort are all refused.
        $this->actingAs($other->owner, 'sanctum')->getJson($this->url())->assertForbidden();
        $this->addRooms(['101'])->assertCreated();
        $theirRoom = HotelRoom::create(['business_id' => $other->id, 'resort_offering_id' => $otherType->id, 'identifier' => '9', 'identifier_key' => '9', 'status' => 'active']);
        $this->owner()->putJson($this->url('/'.$theirRoom->id), ['floor' => '3'])->assertNotFound();
        $this->owner()->deleteJson($this->url('/'.$theirRoom->id))->assertNotFound();
        $this->owner()->putJson($this->url('/'.$this->room('101')->id), ['resort_offering_id' => $otherType->id])->assertStatus(422);

        $resort = Business::create(['owner_id' => $this->owner->id, 'business_category_id' => BusinessCategory::create(['name' => 'Resort'])->id, 'business_name' => 'RJM Resort', 'status' => 'approved']);
        $this->owner()->getJson($this->url('', $resort))->assertStatus(422)->assertJsonPath('message', 'Rooms are for Hotel businesses.');
    }

    public function test_inactive_rooms_do_not_count_and_a_change_that_would_overbook_is_refused(): void
    {
        $this->addRooms(['101', '102', '103'])->assertCreated();
        $this->reserve($this->deluxe, 2, '2026-12-05', '2026-12-07')->assertCreated();

        $this->owner()->putJson($this->url('/'.$this->room('103')->id), ['status' => 'inactive'])->assertOk()->assertJsonPath('data.state', 'inactive');
        $this->assertSame(2, $this->deluxe->fresh()->inventory_quantity);
        $this->assertSame(['2026-12-05' => 2, '2026-12-06' => 2], $this->capacity($this->deluxe, '2026-12-05', '2026-12-06'));

        // Two are booked on the 5th and 6th: a second room cannot go.
        $this->owner()->putJson($this->url('/'.$this->room('102')->id), ['status' => 'inactive'])->assertStatus(422)
            ->assertJsonValidationErrors(['rooms' => 'This would leave fewer rooms than are already booked.']);
        $this->owner()->deleteJson($this->url('/'.$this->room('101')->id))->assertStatus(422);
        $this->assertSame('active', $this->room('102')->status);
        $this->assertSame(2, HotelRoom::where('status', 'active')->count());
        $this->assertSame(2, $this->deluxe->fresh()->inventory_quantity);

        // Back in service: counted again; an unbooked room can be removed.
        $this->owner()->putJson($this->url('/'.$this->room('103')->id), ['status' => 'active'])->assertOk();
        $this->assertSame(3, $this->deluxe->fresh()->inventory_quantity);
        $this->owner()->deleteJson($this->url('/'.$this->room('103')->id))->assertOk();
        $this->assertSame(2, $this->deluxe->fresh()->inventory_quantity);
    }

    public function test_the_first_rooms_cannot_leave_fewer_rooms_than_are_booked(): void
    {
        // Phase 1 typed count 2, both booked on the 5th.
        $this->reserve($this->deluxe, 2, '2026-12-05', '2026-12-06')->assertCreated();

        $this->addRooms(['101'])->assertStatus(422)->assertJsonValidationErrors('rooms');
        $this->assertSame(0, HotelRoom::count());
        $this->assertSame(2, $this->deluxe->fresh()->inventory_quantity, 'nothing changed');

        $this->addRooms(['101', '102'])->assertCreated();
        $this->assertSame(2, $this->deluxe->fresh()->inventory_quantity);
    }

    public function test_a_room_type_without_rooms_keeps_its_phase_1_count(): void
    {
        $this->addRooms(['101', '102', '103'])->assertCreated();

        $this->assertSame(1, $this->family->fresh()->inventory_quantity);
        $this->assertSame(['2026-12-05' => 1], $this->capacity($this->family, '2026-12-05', '2026-12-05'));
        $this->reserve($this->family, 1, '2026-12-05', '2026-12-06')->assertCreated();
        $this->reserve($this->family, 1, '2026-12-05', '2026-12-06')->assertStatus(422);
    }

    public function test_moving_a_room_updates_both_room_types_and_is_refused_if_it_overbooks(): void
    {
        $this->addRooms(['101', '102'])->assertCreated();
        $this->addRooms(['201'], $this->family)->assertCreated();

        $this->owner()->putJson($this->url('/'.$this->room('102')->id), ['resort_offering_id' => $this->family->id])->assertOk()->assertJsonPath('data.room_type', 'Family Suite');
        $this->assertSame(1, $this->deluxe->fresh()->inventory_quantity);
        $this->assertSame(2, $this->family->fresh()->inventory_quantity);

        $this->reserve($this->family, 2, '2026-12-05', '2026-12-06')->assertCreated();
        $this->owner()->putJson($this->url('/'.$this->room('102')->id), ['resort_offering_id' => $this->deluxe->id])->assertStatus(422);
        $this->assertSame($this->family->id, $this->room('102')->resort_offering_id);
    }

    public function test_a_room_type_with_rooms_keeps_them_and_counts_them(): void
    {
        $this->addRooms(['101', '102'])->assertCreated();

        $this->owner()->deleteJson("/api/business-owner/businesses/{$this->hotel->id}/resort-offerings/{$this->deluxe->id}")
            ->assertStatus(422)->assertJsonPath('message', 'This room type still has rooms. Move them to another room type or remove them first.');
        $this->owner()->putJson("/api/business-owner/businesses/{$this->hotel->id}/resort-offerings/{$this->deluxe->id}", [
            'name' => 'Deluxe Queen', 'price' => 2100, 'inventory_quantity' => 10, 'max_guests' => 2, 'is_published' => true,
        ])->assertOk()->assertJsonPath('data.inventory_quantity', 2)->assertJsonPath('data.price', 2100);
    }

    // ------------------------------------------------------------ maintenance

    public function test_maintenance_nights_are_inclusive_and_the_room_is_back_the_night_after(): void
    {
        $this->addRooms(['101', '102'])->assertCreated();
        $this->maintenance('101', '2026-12-05', '2026-12-06')->assertCreated()
            ->assertJsonPath('data.back_in_service', '2026-12-07')->assertJsonPath('data.current', false);

        $this->assertSame(['2026-12-04' => 2, '2026-12-05' => 1, '2026-12-06' => 1, '2026-12-07' => 2], $this->capacity($this->deluxe, '2026-12-04', '2026-12-07'));
        $this->reserve($this->deluxe, 2, '2026-12-05', '2026-12-07')->assertStatus(422);    // both nights short of a room
        $this->reserve($this->deluxe, 2, '2026-12-04', '2026-12-05')->assertCreated();      // the 5th is the check-out day
        $this->reserve($this->deluxe, 2, '2026-12-07', '2026-12-08')->assertCreated();      // the room is back
        $this->reserve($this->deluxe, 1, '2026-12-05', '2026-12-07')->assertCreated();

        // In service tonight is unaffected; on the 5th the room shows as under maintenance.
        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00', 'Asia/Manila'));
        $rooms = collect($this->owner()->getJson($this->url())->json('data.rooms'))->keyBy('identifier');
        $this->assertSame('maintenance', $rooms['101']['state']);
        $this->assertSame('available', $rooms['102']['state']);
    }

    public function test_overlapping_maintenance_of_one_room_counts_once(): void
    {
        $this->addRooms(['101', '102', '103'])->assertCreated();
        $this->maintenance('101', '2026-12-05', '2026-12-08')->assertCreated();
        $this->maintenance('101', '2026-12-06', '2026-12-07', 'Repainting')->assertCreated();
        $this->assertSame(['2026-12-06' => 2], $this->capacity($this->deluxe, '2026-12-06', '2026-12-06'));

        $this->maintenance('102', '2026-12-06', '2026-12-06')->assertCreated();
        $this->assertSame(['2026-12-05' => 2, '2026-12-06' => 1, '2026-12-09' => 3], array_intersect_key(
            $this->capacity($this->deluxe, '2026-12-05', '2026-12-09'), array_flip(['2026-12-05', '2026-12-06', '2026-12-09'])));

        // An inactive room under maintenance is not taken off twice.
        $this->owner()->putJson($this->url('/'.$this->room('101')->id), ['status' => 'inactive'])->assertOk();
        $this->assertSame(['2026-12-06' => 1, '2026-12-09' => 2], array_intersect_key(
            $this->capacity($this->deluxe, '2026-12-06', '2026-12-09'), array_flip(['2026-12-06', '2026-12-09'])));
    }

    public function test_maintenance_dates_are_validated_and_overbooking_is_refused(): void
    {
        $this->addRooms(['101', '102'])->assertCreated();

        $this->maintenance('101', '2026-11-30', '2026-12-02')->assertStatus(422)->assertJsonValidationErrors('start_date');
        $this->maintenance('101', '2026-12-05', '2026-12-04')->assertStatus(422)->assertJsonValidationErrors('end_date');
        $this->maintenance('101', '2026-12-05', '2027-12-05')->assertStatus(422)->assertJsonValidationErrors('end_date');
        $this->maintenance('101', '2026-12-05', '2026-12-06', '')->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->maintenance('101', '2026-12-01', '2026-12-01')->assertCreated(); // tonight is fine

        // Both rooms booked on the 10th: no room can go out of service that night.
        $this->reserve($this->deluxe, 2, '2026-12-10', '2026-12-11')->assertCreated();
        $this->maintenance('102', '2026-12-09', '2026-12-10')->assertStatus(422)->assertJsonValidationErrors('rooms');
        $this->maintenance('102', '2026-12-11', '2026-12-12')->assertCreated(); // the 11th is check-out
        $this->assertSame(2, HotelRoomMaintenance::count());

        // Ending maintenance early gives the night back.
        $period = HotelRoomMaintenance::where('start_date', '2026-12-11')->sole();
        $this->owner()->deleteJson("/api/business-owner/businesses/{$this->hotel->id}/hotel-room-maintenance/{$period->id}")->assertOk();
        $this->assertSame(['2026-12-11' => 2], $this->capacity($this->deluxe, '2026-12-11', '2026-12-11'));
    }

    public function test_resorts_stay_count_based(): void
    {
        $resortOwner = $this->user('resort@example.com', 'business_owner');
        $resort = Business::create(['owner_id' => $resortOwner->id, 'business_category_id' => BusinessCategory::create(['name' => 'Resort'])->id, 'business_name' => 'RJM Resort', 'status' => 'approved']);
        $room = ResortOffering::create(['business_id' => $resort->id, 'category' => 'room', 'name' => 'Family room', 'booking_mode' => 'overnight', 'pricing_basis' => 'per_night', 'price' => 1300, 'inventory_mode' => 'units', 'inventory_quantity' => 3, 'max_guests' => 2, 'min_quantity' => 1, 'is_published' => true, 'bookable_independently' => true]);

        $this->actingAs($resortOwner, 'sanctum')->postJson($this->url('', $resort), ['resort_offering_id' => $room->id, 'identifiers' => ['1']])->assertStatus(422);
        $dates = collect($this->getJson("/api/tourist/resorts/{$resort->id}/availability?from=2026-12-05&to=2026-12-05")->json('data.offerings'))->firstWhere('id', $room->id)['dates'];
        $this->assertSame(3, $dates[0]['capacity']);
        $this->assertSame(3, $room->fresh()->inventory_quantity);
        $this->assertSame(0, Booking::count());
    }
}
