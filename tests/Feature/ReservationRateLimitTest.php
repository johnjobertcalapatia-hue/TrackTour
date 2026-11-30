<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Municipality;
use App\Models\ResortOffering;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Reservation rate limits (2026-11-30): each reservation route has its own
 * counter. Before, every plain `throttle:N,M` shared one counter per user, so
 * checking prices (quote, 60/min) used up the 10 reservations a minute and the
 * tourist got "Too Many Attempts" on Reserve.
 */
class ReservationRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private User $tourist;

    private Business $hotel;

    private ResortOffering $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'Asia/Manila'));
        $this->tourist = User::create(['email' => 'ana@example.com', 'name' => 'Ana', 'password' => Hash::make('x'), 'role' => 'tourist', 'account_status' => 'approved']);
        $owner = User::create(['email' => 'owner@example.com', 'name' => 'Owner', 'password' => Hash::make('x'), 'role' => 'business_owner', 'account_status' => 'approved']);
        $this->hotel = Business::create([
            'owner_id' => $owner->id, 'business_category_id' => BusinessCategory::create(['name' => 'Hotel'])->id,
            'municipality_id' => Municipality::create(['name' => 'Bansud', 'district' => '2', 'province' => 'Oriental Mindoro'])->id,
            'business_name' => 'Bansud Bay Hotel', 'status' => 'approved',
        ]);
        $this->room = ResortOffering::create([
            'business_id' => $this->hotel->id, 'category' => 'room', 'name' => 'Standard', 'booking_mode' => 'overnight',
            'pricing_basis' => 'per_night', 'price' => 1500, 'inventory_mode' => 'units', 'inventory_quantity' => 50,
            'max_guests' => 2, 'min_quantity' => 1, 'is_published' => true, 'bookable_independently' => true,
        ]);
    }

    private function stay(int $n = 0): array
    {
        return ['check_in' => '2026-12-05', 'check_out' => '2026-12-06', 'guests' => 2,
            'lines' => [['offering_id' => $this->room->id, 'quantity' => 1, 'guests' => 2]],
            'customer_name' => 'Ana', 'customer_phone' => '09171234567', 'client_reference' => "rate-{$n}"];
    }

    public function test_checking_prices_and_availability_does_not_use_up_reservations(): void
    {
        $as = $this->actingAs($this->tourist, 'sanctum');
        for ($i = 0; $i < 20; $i++) {
            $as->postJson("/api/tourist/resorts/{$this->hotel->id}/quote", $this->stay())->assertOk();
        }
        for ($i = 0; $i < 5; $i++) {
            $as->getJson("/api/tourist/resorts/{$this->hotel->id}/availability?from=2026-12-05&to=2026-12-05")->assertOk();
        }

        $as->postJson("/api/tourist/resorts/{$this->hotel->id}/reservations", $this->stay(1))->assertCreated();
    }

    public function test_each_route_still_has_its_own_limit(): void
    {
        $as = $this->actingAs($this->tourist, 'sanctum');
        for ($i = 1; $i <= 10; $i++) {
            $as->postJson("/api/tourist/resorts/{$this->hotel->id}/reservations", $this->stay($i))->assertCreated();
        }
        $as->postJson("/api/tourist/resorts/{$this->hotel->id}/reservations", $this->stay(11))->assertStatus(429);

        // Quotes have their own 60 a minute, untouched by the reservations above.
        $as->postJson("/api/tourist/resorts/{$this->hotel->id}/quote", $this->stay())->assertOk();
    }
}
