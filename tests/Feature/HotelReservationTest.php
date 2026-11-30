<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Municipality;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\ResortOffering;
use App\Models\ResortOfferingAllocation;
use App\Models\User;
use App\Services\ResortClassificationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Hotels Phase 1 (docs/hotels-phase0-audit.md): a Hotel is its own category,
 * publishes nightly room types, and is booked by room type through the resort
 * reservation engine (same holds, payment, cancellation and status flow).
 * No physical rooms yet.
 */
class HotelReservationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $tourist;

    private Business $hotel;

    private ResortOffering $deluxe;   // 2 rooms, 2 guests each, ₱2,000 / night

    private ResortOffering $family;   // 1 room, 4 guests, ₱3,500 / night

    private ResortOffering $strayCottage; // left over from a category change: never sold by a hotel

    protected function setUp(): void
    {
        parent::setUp();
        // Tuesday 1 Dec 2026, 9 AM Philippine time.
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'Asia/Manila'));
        config(['services.paymongo.secret_key' => 'sk_test_hotel', 'services.paymongo.webhook_secret' => '']);
        Http::fake(function (HttpRequest $request) {
            if (str_contains($request->url(), '/checkout_sessions')) {
                return Http::response(['data' => ['id' => 'cs_'.Str::random(8), 'attributes' => ['checkout_url' => 'https://checkout.paymongo.test/x']]], 200);
            }
            if (str_contains($request->url(), '/refunds')) {
                return Http::response(['data' => ['id' => 'ref_'.Str::random(6), 'attributes' => ['status' => 'succeeded']]], 200);
            }

            return Http::response([], 404);
        });

        $this->owner = $this->user('owner@example.com', 'business_owner');
        $this->tourist = $this->user('ana@example.com', 'tourist');
        $this->hotel = Business::create([
            'owner_id' => $this->owner->id,
            'business_category_id' => BusinessCategory::create(['name' => 'Hotel'])->id,
            'municipality_id' => Municipality::create(['name' => 'Bansud', 'district' => '2', 'province' => 'Oriental Mindoro'])->id,
            'business_name' => 'Bansud Bay Hotel', 'status' => 'approved', 'latitude' => 12.86, 'longitude' => 121.48,
            // Front desk closed on Sundays: a hotel still takes guests that night.
            'business_hours' => collect(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'])->mapWithKeys(fn ($d) => [$d => [['open' => '08:00', 'close' => '17:00']]])->all(),
        ]);
        $this->deluxe = $this->room('Deluxe Queen', 2000, 2, 2, ['bed_configuration' => '1 queen bed', 'amenities' => 'Air conditioning, Wi-Fi, TV']);
        $this->family = $this->room('Family Suite', 3500, 1, 4);
        $this->strayCottage = ResortOffering::create([
            'business_id' => $this->hotel->id, 'category' => 'cottage', 'name' => 'Old cottage', 'booking_mode' => 'day_use',
            'pricing_basis' => 'per_unit', 'price' => 300, 'inventory_mode' => 'units', 'inventory_quantity' => 3,
            'max_guests' => 8, 'min_quantity' => 1, 'is_published' => true, 'bookable_independently' => true,
        ]);
    }

    private function user(string $email, string $role): User
    {
        return User::create(['email' => $email, 'name' => Str::before($email, '@'), 'password' => Hash::make('Password123!'), 'role' => $role, 'account_status' => 'approved']);
    }

    private function room(string $name, float $price, int $rooms, int $guests, array $attributes = []): ResortOffering
    {
        return ResortOffering::create([
            'business_id' => $this->hotel->id, 'category' => 'room', 'name' => $name, 'booking_mode' => 'overnight',
            'pricing_basis' => 'per_night', 'price' => $price, 'inventory_mode' => 'units', 'inventory_quantity' => $rooms,
            'max_guests' => $guests, 'min_quantity' => 1, 'is_published' => true, 'bookable_independently' => true,
            'attributes' => $attributes ?: null,
        ]);
    }

    private function stay(ResortOffering $room, int $rooms, int $guests, string $in = '2026-12-05', string $out = '2026-12-08', array $extra = []): array
    {
        return $extra + ['check_in' => $in, 'check_out' => $out, 'guests' => $guests,
            'lines' => [['offering_id' => $room->id, 'quantity' => $rooms, 'guests' => $guests]]];
    }

    private function reserve(array $payload, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->tourist, 'sanctum')->postJson("/api/tourist/resorts/{$this->hotel->id}/reservations",
            $payload + ['customer_name' => 'Ana Cruz', 'customer_phone' => '09171234567']);
    }

    private function held(ResortOffering $o, string $date): int
    {
        return (int) ResortOfferingAllocation::where('resort_offering_id', $o->id)->where('date', $date)->value('reserved_quantity');
    }

    // ------------------------------------------------------------ category

    public function test_hotel_is_recognised_by_name_and_kept_apart_from_resorts(): void
    {
        $make = fn (string $category) => Business::make()->setRelation('category', new BusinessCategory(['name' => $category]));

        $this->assertTrue(ResortClassificationService::isHotel($make('Hotel')));
        $this->assertTrue(ResortClassificationService::isHotel($make('hotel')));
        $this->assertFalse(ResortClassificationService::isHotel($make('Hotel & Restaurant Combination')));
        $this->assertFalse(ResortClassificationService::isHotel($make('Resort')));
        $this->assertFalse(ResortClassificationService::isResort($make('Hotel')), 'a hotel is not a resort');
        $this->assertTrue(ResortClassificationService::usesReservationEngine($make('Hotel')));
        $this->assertTrue(ResortClassificationService::usesReservationEngine($make('Resort')));
        $this->assertFalse(ResortClassificationService::usesReservationEngine($make('Restaurant')));
        $this->assertSame('hotel', ResortClassificationService::engineKind($make('Hotel')));
        $this->assertSame('resort', ResortClassificationService::engineKind($make('Resort')));
        $this->assertNull(ResortClassificationService::engineKind($make('Hotel & Restaurant Combination')));

        // Resort-only screens stay Resort-only.
        $this->actingAs($this->owner, 'sanctum')->getJson("/api/business-owner/businesses/{$this->hotel->id}/resort-profile")->assertStatus(422);
    }

    // ------------------------------------------------------------ owner

    public function test_the_owner_publishes_room_types_only(): void
    {
        $url = "/api/business-owner/businesses/{$this->hotel->id}/resort-offerings";
        $owner = $this->actingAs($this->owner, 'sanctum');

        // Whatever the request says, a hotel offering is a nightly room type.
        $created = $owner->postJson($url, [
            'name' => 'Twin Room', 'description' => 'Two single beds', 'price' => 1800, 'inventory_quantity' => 3, 'max_guests' => 2,
            'category' => 'cottage', 'booking_mode' => 'day_use', 'pricing_basis' => 'per_unit', 'inventory_mode' => 'capacity',
            'is_required' => true, 'is_published' => true,
            'attributes' => ['bed_configuration' => '2 single beds', 'amenities' => 'Fan, Wi-Fi'],
        ])->assertCreated()->json('data');
        $this->assertSame('room', $created['category']);
        $this->assertSame('overnight', $created['booking_mode']);
        $this->assertSame('per_night', $created['pricing_basis']);
        $this->assertSame('units', $created['inventory_mode']);
        $this->assertFalse($created['is_required']);
        $this->assertSame('2 single beds', $created['attributes']['bed_configuration']);
        $this->assertSame('Fan, Wi-Fi', $created['attributes']['amenities']);

        // Guest capacity is required for a room type.
        $owner->postJson($url, ['name' => 'No size', 'price' => 1000, 'inventory_quantity' => 1])
            ->assertStatus(422)->assertJsonValidationErrors(['max_guests' => 'Set how many guests one room sleeps.']);

        // Another owner, or a business outside the engine, is refused as before.
        $this->actingAs($this->user('other@example.com', 'business_owner'), 'sanctum')->getJson($url)->assertForbidden();
        $restaurant = Business::create(['owner_id' => $this->owner->id, 'business_category_id' => BusinessCategory::create(['name' => 'Restaurant'])->id,
            'business_name' => 'Kainan', 'status' => 'approved']);
        $this->actingAs($this->owner, 'sanctum')->getJson("/api/business-owner/businesses/{$restaurant->id}/resort-offerings")
            ->assertStatus(422)->assertJsonPath('message', 'Offerings are only for Resort businesses.');

        // The hotel sets its cancellation policy like a resort.
        $this->actingAs($this->owner, 'sanctum')->putJson("/api/business-owner/businesses/{$this->hotel->id}/resort-policy", ['free_days' => 2, 'penalty_percent' => 30])->assertOk();
    }

    // ------------------------------------------------------------ tourist page

    public function test_the_hotel_page_shows_room_types_with_their_details_and_no_cottages(): void
    {
        $resort = $this->getJson("/api/tourist/explore/{$this->hotel->id}")->assertOk()->json('data.resort');

        $this->assertSame('hotel', $resort['kind']);
        $this->assertSame([], $resort['types']);
        $this->assertSame([], $resort['facilities']);
        $this->assertEqualsCanonicalizing(['Deluxe Queen', 'Family Suite'], collect($resort['offerings'])->pluck('name')->all());
        $deluxe = collect($resort['offerings'])->firstWhere('name', 'Deluxe Queen');
        $this->assertSame(2000.0, (float) $deluxe['price']);
        $this->assertSame('per_night', $deluxe['pricing_basis']);
        $this->assertSame(2, $deluxe['max_guests']);
        $this->assertSame(2, $deluxe['inventory_quantity']);
        $this->assertSame('1 queen bed', $deluxe['attributes']['bed_configuration']);
        $this->assertStringEndsWith('is kept by the hotel.', $resort['cancellation_policy']['summary']);

        // The availability calendar lists the room types only, and a Sunday is not "closed".
        $calendar = $this->getJson("/api/tourist/resorts/{$this->hotel->id}/availability?from=2026-12-06&to=2026-12-06")->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$this->deluxe->id, $this->family->id], collect($calendar['offerings'])->pluck('id')->all());
        $this->assertFalse(collect($calendar['offerings'])->firstWhere('id', $this->deluxe->id)['dates'][0]['closed']);

        // Stays: a hotel card shows its rooms and nightly price, never cottages.
        $card = collect($this->getJson('/api/tourist/stays')->assertOk()->json('data.accommodations'))->firstWhere('id', $this->hotel->id);
        $this->assertSame('Hotel', $card['category']);
        $this->assertSame(3, $card['room_count']);
        $this->assertNull($card['cottage_count']);
        $this->assertSame(2000.0, (float) $card['starting_price']);
        $this->assertSame('per_night', $card['starting_price_basis']);
    }

    // ------------------------------------------------------------ price and nights

    public function test_the_price_is_the_nightly_rate_times_rooms_times_occupied_nights(): void
    {
        $quote = $this->actingAs($this->tourist, 'sanctum')->postJson("/api/tourist/resorts/{$this->hotel->id}/quote", $this->stay($this->deluxe, 2, 4))
            ->assertOk()->json('data');

        $this->assertSame(3, $quote['nights']);                 // 5, 6, 7 Dec; the 8th is check-out
        $this->assertEquals(2000 * 2 * 3, $quote['total']);
        $this->assertSame(3, $quote['lines'][0]['nights']);
    }

    public function test_every_night_is_held_and_the_check_out_day_is_not_an_occupied_night(): void
    {
        $this->reserve($this->stay($this->family, 1, 3, '2026-12-05', '2026-12-07'))->assertCreated()
            ->assertJsonPath('data.booking_type', 'resort')->assertJsonPath('data.status', 'pending');
        $this->assertSame(1, $this->held($this->family, '2026-12-05'));
        $this->assertSame(1, $this->held($this->family, '2026-12-06'));
        $this->assertSame(0, $this->held($this->family, '2026-12-07'), 'check-out day is free');

        // The next guest can check in on the check-out day.
        $other = $this->user('ben@example.com', 'tourist');
        $this->reserve($this->stay($this->family, 1, 2, '2026-12-07', '2026-12-08'), $other)->assertCreated();

        // A stay that touches a full night is refused whole, and holds nothing.
        $this->reserve($this->stay($this->family, 1, 2, '2026-12-04', '2026-12-06'), $other)->assertStatus(422);
        $this->assertSame(0, $this->held($this->family, '2026-12-04'));
        $this->assertSame(1, $this->held($this->family, '2026-12-05'));
        $this->assertSame(2, Booking::count());
    }

    public function test_guests_per_room_and_room_type_capacity_are_enforced(): void
    {
        $quote = fn (array $stay) => $this->actingAs($this->tourist, 'sanctum')->postJson("/api/tourist/resorts/{$this->hotel->id}/quote", $stay);

        $quote($this->stay($this->deluxe, 1, 3))->assertStatus(422);   // 1 room sleeps 2
        $quote($this->stay($this->deluxe, 2, 4))->assertOk();
        $quote($this->stay($this->deluxe, 3, 4))->assertStatus(422);   // only 2 Deluxe rooms

        // Both Deluxe rooms booked for one night: the next guest is refused that night only.
        $this->reserve($this->stay($this->deluxe, 2, 4, '2026-12-05', '2026-12-06'))->assertCreated();
        $other = $this->user('ben@example.com', 'tourist');
        $this->reserve($this->stay($this->deluxe, 1, 2, '2026-12-05', '2026-12-06'), $other)->assertStatus(422);
        $this->reserve($this->stay($this->deluxe, 1, 2, '2026-12-06', '2026-12-07'), $other)->assertCreated();
        $this->assertSame(2, $this->held($this->deluxe, '2026-12-05'));
    }

    public function test_a_hotel_takes_check_ins_on_any_day_and_never_sells_its_cottages(): void
    {
        // Sunday 6 Dec: outside the front-desk hours, still a check-in day for a hotel.
        $this->reserve($this->stay($this->deluxe, 1, 2, '2026-12-06', '2026-12-07'))->assertCreated();

        // An offering that is not a room type is not for sale at a hotel.
        $this->actingAs($this->tourist, 'sanctum')->postJson("/api/tourist/resorts/{$this->hotel->id}/quote", [
            'check_in' => '2026-12-05', 'guests' => 2, 'lines' => [['offering_id' => $this->strayCottage->id, 'quantity' => 1, 'guests' => 2]],
        ])->assertStatus(422);
        $this->assertSame(0, $this->held($this->strayCottage, '2026-12-05'));
    }

    public function test_a_repeated_submit_books_once_and_keeps_the_room_request(): void
    {
        $payload = $this->stay($this->deluxe, 1, 2, extra: ['client_reference' => 'rsv-hotel-1', 'notes' => 'High floor, please']);
        $first = $this->reserve($payload)->assertCreated()->json('data.id');
        $again = $this->reserve($payload)->assertSuccessful()->json('data.id');

        $this->assertSame($first, $again);
        $this->assertSame(1, Booking::count());
        $this->assertSame('High floor, please', Booking::find($first)->notes);
        $this->assertSame(1, $this->held($this->deluxe, '2026-12-05'));
    }

    // ------------------------------------------------------------ holds, payment, cancellation

    public function test_an_unpaid_gcash_hold_expires_after_30_minutes_and_frees_the_rooms(): void
    {
        $id = $this->reserve($this->stay($this->family, 1, 2, extra: ['payment_option' => 'gcash']))->assertCreated()
            ->assertJsonPath('data.payment_status', 'awaiting_payment')->json('data.id');
        $this->assertSame(1, $this->held($this->family, '2026-12-06'));
        $this->assertSame(0, Notification::where('user_id', $this->owner->id)->count(), 'the hotel sees it once paid');

        $this->travel(31)->minutes();
        $this->artisan('resorts:process-payments')->assertSuccessful();

        $this->assertSame(Booking::STATUS_EXPIRED, Booking::find($id)->status);
        foreach (['2026-12-05', '2026-12-06', '2026-12-07'] as $night) {
            $this->assertSame(0, $this->held($this->family, $night));
        }
    }

    public function test_payment_confirmation_and_cancellation_follow_the_resort_rules(): void
    {
        // Pay with GCash (create-intent + webhook): it reaches the hotel, which confirms it.
        $id = $this->reserve($this->stay($this->deluxe, 1, 2, '2026-12-10', '2026-12-12', ['payment_option' => 'gcash']))->assertCreated()->json('data.id');
        $number = $this->actingAs($this->tourist, 'sanctum')->postJson('/api/payments/create-intent', ['payable_type' => 'booking', 'payable_id' => $id, 'method' => 'gcash'])
            ->assertOk()->json('data.payment_number');
        $payment = Payment::where('payment_number', $number)->firstOrFail();
        $this->postJson('/api/payments/webhook', ['data' => ['id' => 'evt_hotel', 'attributes' => [
            'type' => 'checkout_session.completed', 'data' => ['id' => $payment->provider_payment_id, 'status' => 'completed'],
        ]]])->assertOk();
        $this->assertSame('paid', Booking::find($id)->payment_status);
        $this->actingAs($this->owner, 'sanctum')->patchJson("/api/business-owner/bookings/{$id}/status", ['status' => 'confirmed'])->assertOk();
        // The hotel's lists and pages say "hotel" (the engine's booking_type stays 'resort').
        $this->actingAs($this->owner, 'sanctum')->getJson('/api/business-owner/bookings')->assertOk()
            ->assertJsonPath('data.0.business_kind', 'hotel')->assertJsonPath('data.0.booking_type', 'resort');
        $this->actingAs($this->owner, 'sanctum')->getJson("/api/business-owner/bookings/{$id}")->assertOk()->assertJsonPath('data.business_kind', 'hotel');
        $this->actingAs($this->tourist, 'sanctum')->getJson("/api/tourist/reservations/{$id}")->assertOk()->assertJsonPath('data.business_kind', 'hotel');

        // Cancelled inside the free period: everything back, rooms freed.
        $this->actingAs($this->tourist, 'sanctum')->postJson("/api/tourist/reservations/{$id}/cancel")->assertOk()
            ->assertJsonPath('data.refund.due', 4000);
        $this->assertEquals(4000, Refund::where('payment_id', $payment->id)->sum('amount'));
        $this->assertSame(0, $this->held($this->deluxe, '2026-12-10'));

        // The hotel cancelling: the guest is told by "the hotel", not "the resort".
        $second = $this->reserve($this->stay($this->deluxe, 1, 2, '2026-12-15', '2026-12-16'))->assertCreated()->json('data.id');
        $this->actingAs($this->owner, 'sanctum')->patchJson("/api/business-owner/bookings/{$second}/status", ['status' => 'cancelled', 'reason' => 'Water outage'])->assertOk();
        $this->assertTrue(Notification::where('user_id', $this->tourist->id)->where('title', 'Reservation cancelled by the hotel')->exists());
    }
}
