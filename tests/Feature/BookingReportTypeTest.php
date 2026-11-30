<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Reporting rule (Hotels Phase 1 follow-up, 2026-11-30): hotel and resort stays
 * share booking_type 'resort' (one reservation engine), so reports and lists tell
 * them apart by the business category — a hotel stay is reported as 'hotel', and
 * no report counts every booking_type = 'resort' as a resort reservation.
 */
class BookingReportTypeTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $tourist;

    private Business $hotel;

    private Business $resort;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::create(['email' => 'owner@example.com', 'name' => 'Owner', 'password' => Hash::make('x'), 'role' => 'business_owner', 'account_status' => 'approved']);
        $this->tourist = User::create(['email' => 'ana@example.com', 'name' => 'Ana', 'password' => Hash::make('x'), 'role' => 'tourist', 'account_status' => 'approved']);
        $this->hotel = Business::create(['owner_id' => $this->owner->id, 'business_category_id' => BusinessCategory::create(['name' => 'Hotel'])->id, 'business_name' => 'Bay Hotel', 'status' => 'approved']);
        $this->resort = Business::create(['owner_id' => $this->owner->id, 'business_category_id' => BusinessCategory::create(['name' => 'Resort'])->id, 'business_name' => 'RJM Resort', 'status' => 'approved']);
    }

    private function booking(Business $b, string $type, float $total): Booking
    {
        return Booking::create([
            'booking_number' => 'RS-'.Str::upper(Str::random(8)), 'business_id' => $b->id, 'user_id' => $this->tourist->id,
            'customer_name' => 'Ana', 'customer_email' => $this->tourist->email, 'booking_type' => $type, 'status' => 'confirmed',
            'check_in_date' => '2026-12-05', 'check_out_date' => '2026-12-06', 'guests' => 2, 'total_amount' => $total,
        ]);
    }

    public function test_a_hotel_stay_is_reported_as_hotel_and_a_resort_stay_as_resort(): void
    {
        $this->assertSame('hotel', $this->booking($this->hotel, 'resort', 2000)->reportType());
        $this->assertSame('resort', $this->booking($this->resort, 'resort', 500)->reportType());
        $this->assertSame('table', $this->booking($this->hotel, 'table', 0)->reportType(), 'only engine stays are relabelled');
        $this->assertSame('hotel', Booking::reportTypeFor('resort', 'hotel'));
        $this->assertSame('resort', Booking::reportTypeFor('resort', 'Hotel & Restaurant Combination'));
    }

    public function test_the_owner_report_counts_hotel_and_resort_stays_apart(): void
    {
        $this->booking($this->hotel, 'resort', 2000);
        $this->booking($this->hotel, 'resort', 3000);
        $this->booking($this->resort, 'resort', 500);

        $byType = collect($this->actingAs($this->owner, 'sanctum')->getJson('/api/business-owner/reports/bookings')->assertOk()->json('data.bookings_by_type'))
            ->keyBy('booking_type');

        $this->assertSame(2, $byType['hotel']['count']);
        $this->assertEquals(5000, $byType['hotel']['revenue']);
        $this->assertSame(1, $byType['resort']['count'], 'not 3: hotel stays are not resort reservations');
        $this->assertEquals(500, $byType['resort']['revenue']);
    }

    public function test_lists_label_hotel_stays_as_hotel(): void
    {
        $hotelStay = $this->booking($this->hotel, 'resort', 2000);
        $this->booking($this->resort, 'resort', 500);

        $owner = collect($this->actingAs($this->owner, 'sanctum')->getJson('/api/business-owner/bookings')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('hotel', $owner[$hotelStay->id]['type_label']);
        $this->assertSame('resort', $owner[$hotelStay->id]['booking_type'], 'the stored type is unchanged');
        $this->assertSame(['hotel', 'resort'], $owner->pluck('type_label')->sort()->values()->all());

        $history = collect($this->actingAs($this->tourist, 'sanctum')->getJson('/api/tourist/history?tab=bookings')->assertOk()->json('data.bookings.data'))->keyBy('id');
        $this->assertSame('hotel', $history[$hotelStay->id]['type_label']);
    }
}
