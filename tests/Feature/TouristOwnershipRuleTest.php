<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Municipality;
use App\Models\Offering;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SosAlert;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Security review 2026-12-04 (release blocker A4): the ride, SOS, booking,
 * order-list, travels and dish-review endpoints matched a record to the
 * signed-in tourist by e-mail alone (or by "user_id OR e-mail"). A tourist can
 * change their account e-mail to any address no account uses, so whoever took
 * over an address could read and act on another account's rides and bookings.
 *
 * They now use the approved rule (TouristOrderPresenter): user_id when set;
 * an ownerless record by its trimmed, case-insensitive customer e-mail; a
 * blank e-mail never matches.
 */
class TouristOwnershipRuleTest extends TestCase
{
    use RefreshDatabase;

    private User $tourist;

    private User $stranger;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();

        $municipality = Municipality::create([
            'name' => 'Bansud', 'district' => '1st', 'province' => 'Oriental Mindoro', 'latitude' => 12.5, 'longitude' => 121.3,
        ]);
        $category = BusinessCategory::create(['name' => 'Restaurant']);
        $owner = $this->user('owner.rule@example.com', 'business_owner');
        $this->business = Business::create([
            'owner_id' => $owner->id,
            'business_category_id' => $category->id,
            'municipality_id' => $municipality->id,
            'business_name' => 'Rule Kitchen',
            'address' => 'Rule Street, Bansud',
            'status' => 'approved',
            'accepts_reservation' => true,
            'latitude' => 12.51,
            'longitude' => 121.31,
        ]);

        $this->tourist = $this->user('tina.rule@example.com', 'tourist');
        $this->stranger = $this->user('olga.rule@example.com', 'tourist');
    }

    private function user(string $email, string $role): User
    {
        return User::create([
            'name' => Str::before($email, '@'),
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'account_status' => 'approved',
        ]);
    }

    /** A completed ride; $ownerId/$email false = the tourist's own values. */
    private function ride(int|null|false $ownerId = false, string|null|false $email = false): Order
    {
        return Order::create([
            'order_number' => 'TRP-'.Str::upper(Str::random(8)),
            'business_id' => $this->business->id,
            'user_id' => $ownerId === false ? $this->tourist->id : $ownerId,
            'customer_name' => 'Rider Customer',
            'customer_email' => $email === false ? $this->tourist->email : $email,
            'order_type' => 'transport',
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'status' => 'completed',
            'subtotal' => 100,
            'total' => 100,
            'delivery_address' => 'Tourist Inn, Bansud',
            'delivery_latitude' => 12.6,
            'delivery_longitude' => 121.4,
        ]);
    }

    private function foodOrder(int|null|false $ownerId = false, string|null|false $email = false): Order
    {
        $order = $this->ride($ownerId, $email);
        $order->forceFill(['order_type' => 'delivery', 'status' => 'delivered', 'order_number' => 'ORD-'.Str::upper(Str::random(8))])->save();

        return $order;
    }

    private function booking(int|null|false $ownerId = false, string|null|false $email = false): Booking
    {
        return Booking::create([
            'booking_number' => 'BK-'.Str::upper(Str::random(8)),
            'business_id' => $this->business->id,
            'user_id' => $ownerId === false ? $this->tourist->id : $ownerId,
            'customer_name' => 'Booking Customer',
            'customer_email' => $email === false ? $this->tourist->email : $email,
            'booking_type' => 'accommodation',
            'status' => 'pending',
            'check_in_date' => now()->addDays(2)->toDateString(),
            'check_out_date' => now()->addDays(3)->toDateString(),
            'guests' => 2,
            'total_amount' => 1000,
        ]);
    }

    private function rate(Order $ride, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->tourist, 'sanctum')
            ->postJson("/api/tourist/transport/trip/{$ride->id}/rate", ['rating' => 5]);
    }

    // ---------------------------------------------------------------- rides

    public function test_a_ride_of_another_account_stored_with_my_email_is_not_mine(): void
    {
        $theirs = $this->ride($this->stranger->id, $this->tourist->email);

        $this->rate($theirs)->assertNotFound();
        $this->assertNull($theirs->fresh()->rating);
    }

    public function test_my_ride_stays_mine_after_i_change_my_email(): void
    {
        $mine = $this->ride($this->tourist->id, 'old.address@example.com');

        $this->rate($mine)->assertOk();
        $this->assertSame(5, (int) $mine->fresh()->rating);
    }

    public function test_a_legacy_ownerless_ride_matches_my_trimmed_case_insensitive_email(): void
    {
        $legacy = $this->ride(null, '  TINA.Rule@Example.com ');

        $this->rate($legacy)->assertOk();
    }

    public static function foreignOwnerlessEmails(): array
    {
        return [
            'null e-mail' => [null],
            'empty e-mail' => [''],
            'blank e-mail' => ['   '],
            'another customer' => ['olga.rule@example.com'],
        ];
    }

    #[DataProvider('foreignOwnerlessEmails')]
    public function test_an_ownerless_ride_without_my_email_is_not_mine(?string $email): void
    {
        $ride = $this->ride(null, $email);

        $this->rate($ride)->assertNotFound();
        $this->assertNull($ride->fresh()->rating);
    }

    public function test_the_ride_list_holds_only_my_rides(): void
    {
        $mine = $this->ride();
        $legacy = $this->ride(null, 'tina.rule@example.com');
        $this->ride($this->stranger->id, $this->tourist->email);
        $this->ride(null, '');

        $ids = collect($this->actingAs($this->tourist, 'sanctum')->getJson('/api/tourist/transport')->assertOk()->json('data'))
            ->pluck('id')->sort()->values()->all();

        $this->assertSame([$mine->id, $legacy->id], $ids);
    }

    public function test_sos_cannot_be_raised_on_another_accounts_ride(): void
    {
        $theirs = $this->ride($this->stranger->id, $this->tourist->email);

        $this->actingAs($this->tourist, 'sanctum')
            ->postJson("/api/tourist/transport/trip/{$theirs->id}/sos", ['latitude' => 12.6, 'longitude' => 121.4])
            ->assertNotFound();
        $this->assertSame(0, SosAlert::count());
    }

    // ------------------------------------------------------------- bookings

    public function test_booking_detail_follows_the_ownership_rule(): void
    {
        $theirs = $this->booking($this->stranger->id, $this->tourist->email);
        $legacy = $this->booking(null, ' Tina.Rule@example.com');
        $mineOldEmail = $this->booking($this->tourist->id, 'old.address@example.com');
        $blank = $this->booking(null, '');

        $as = $this->actingAs($this->tourist, 'sanctum');
        $as->getJson("/api/tourist/booking/{$theirs->id}/detail")->assertNotFound();
        $as->getJson("/api/tourist/booking/{$blank->id}/detail")->assertNotFound();
        $as->getJson("/api/tourist/booking/{$legacy->id}/detail")->assertOk();
        $as->getJson("/api/tourist/booking/{$mineOldEmail->id}/detail")->assertOk();
    }

    public function test_another_accounts_booking_cannot_be_cancelled(): void
    {
        $theirs = $this->booking($this->stranger->id, $this->tourist->email);

        $this->actingAs($this->tourist, 'sanctum')
            ->postJson("/api/tourist/booking/{$theirs->id}/cancel", ['reason' => 'not mine'])
            ->assertNotFound();
        $this->assertSame('pending', $theirs->fresh()->status);
    }

    public function test_a_new_booking_records_its_owner(): void
    {
        $this->actingAs($this->tourist, 'sanctum')->postJson("/api/tourist/booking/{$this->business->id}", [
            'check_in_date' => now()->addDays(5)->toDateString(),
            'check_out_date' => now()->addDays(6)->toDateString(),
            'customer_name' => 'Tina Rule',
            'guests' => 2,
            'booking_type' => 'accommodation',
        ])->assertCreated();

        $booking = Booking::sole();
        $this->assertSame($this->tourist->id, (int) $booking->user_id);
        $this->assertSame($this->tourist->email, $booking->customer_email);
    }

    // ------------------------------------------------------ food order list

    public function test_the_order_list_holds_only_my_orders(): void
    {
        $mine = $this->foodOrder();
        $legacy = $this->foodOrder(null, 'TINA.RULE@example.com');
        $theirs = $this->foodOrder($this->stranger->id, $this->tourist->email);
        $blank = $this->foodOrder(null, '');

        $keys = collect($this->actingAs($this->tourist, 'sanctum')->getJson('/api/tourist/orders')->assertOk()->json('data.sections'))
            ->pluck('key')->all();

        $this->assertContains('order-'.$mine->id, $keys);
        $this->assertContains('order-'.$legacy->id, $keys);
        $this->assertNotContains('order-'.$theirs->id, $keys);
        $this->assertNotContains('order-'.$blank->id, $keys);
    }

    public function test_a_dish_of_another_accounts_order_cannot_be_reviewed(): void
    {
        $theirs = $this->foodOrder($this->stranger->id, $this->tourist->email);
        $offering = Offering::create([
            'business_id' => $this->business->id, 'name' => 'Adobo', 'price' => 100, 'is_available' => true, 'status' => 'available',
        ]);
        $item = OrderItem::create([
            'order_id' => $theirs->id, 'business_id' => $this->business->id, 'offering_id' => $offering->id,
            'product_name' => 'Adobo', 'quantity' => 1, 'unit_price' => 100, 'subtotal' => 100,
        ]);

        $this->actingAs($this->tourist, 'sanctum')
            ->postJson("/api/tourist/food/order/{$theirs->id}/items/{$item->id}/review", ['rating' => 1])
            ->assertForbidden();
    }
}
