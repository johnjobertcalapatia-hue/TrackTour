<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Delivery;
use App\Models\GroupCheckout;
use App\Models\Municipality;
use App\Models\Offering;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RiderDetail;
use App\Models\User;
use App\Services\MenuAvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase 1.1 (security review 2026-12-04), found during the Phase 1 browser check:
 *
 * - GET /api/tourist/food/group-order/{id} skipped its owner check for a group
 *   without an owner (group_checkouts.user_id is nulled when the account is
 *   deleted), and both it and POST /api/tourist/food/group-order serialized raw
 *   models: the rider's mobile and GCash numbers, e-mail and home address, the
 *   restaurants' TIN, DTI/SEC number, capital and owner, payment-provider ids,
 *   refund internals, rider pay and the delivery-proof path.
 * - GET /api/tourist/history matched rows by e-mail alone and serialized the
 *   same restaurant, refund, rider-pay and trip internals.
 *
 * Ownership is the Patch B v3 rule: user_id when present; otherwise the
 * trimmed, case-insensitive customer e-mail; a blank e-mail never matches.
 */
class GroupOrderAndHistoryPrivacyTest extends TestCase
{
    use RefreshDatabase;

    /** Values that must never appear anywhere in these responses. */
    private const PRIVATE_VALUES = [
        // assigned rider
        '09175550101', '09178880101', 'rico.private@example.com', '12 Secret Lane', 'profiles/rico.jpg',
        // restaurant / resort registration and owner
        '123-456-789-000', 'DTI-SECRET-42', '56 Owner Street', 'owner.kitchen@example.com', 'owner.grill@example.com',
        'owner.resort@example.com', 'kitchen.private@example.com', '09179990000',
        // trip, payment and refund internals
        'proofs/secret-dropoff.jpg', 'ref_SECRET_123', 'gateway timeout at PayMongo', 'pay_SECRET_456', 'src_SECRET_789',
        'cref-SECRET-1',
    ];

    /** Fields that must not appear at any depth of these responses. */
    private const PRIVATE_KEYS = [
        // rider user and profile
        'mobile_number', 'mobile_verified_at', 'gcash_number', 'gcash_account_name', 'house_no_street', 'barangay_id',
        'zip_code', 'avatar', 'profile', 'email', 'failed_login_attempts', 'locked_until', 'role',
        // restaurant registration, owner and ranking
        'owner_id', 'owner', 'owner_address', 'owner_full_name', 'tin', 'dti_sec_reg_number', 'initial_capital',
        'gross_floor_area', 'number_of_employees', 'legal_entity_type', 'popularity_score', 'contact_number',
        // trip commission, cash, proof and dispatch internals
        'rider_commission', 'cash_due', 'cash_received', 'change_given', 'purchasing_cash', 'rider_cash_fund_id',
        'delivery_proof_path', 'trip_evidence', 'route_history', 'location_sequence', 'current_offer_id',
        'dispatch_phase', 'targeted_attempts', 'dispatch_attempts', 'review_rider_id', 'rider_id',
        // order rider pay, rider selection, refund and payment internals
        'rider_delivery_earnings', 'rider_financed_amount', 'selected_rider_id', 'rider_eta_seconds',
        'paymongo_refund_id', 'refund_failure_reason', 'payments', 'provider_payment_id', 'provider_source_id',
        'metadata', 'refunds', 'provider_refund_id',
        // customer contact and account linkage
        'customer_phone', 'customer_email', 'user_id', 'user', 'cancelled_by', 'rejected_by', 'client_reference',
    ];

    private const GROUP_KEYS = [
        'id', 'reference_number', 'order_type', 'delivery_speed', 'status', 'payment_method', 'payment_status',
        'subtotal', 'delivery_total', 'system_fee_total', 'rider_tip', 'discount', 'grand_total',
        'paid_amount', 'refunded_amount', 'delivery_address', 'delivery_latitude', 'delivery_longitude', 'notes',
        'created_at', 'updated_at', 'orders', 'delivery',
    ];

    private const ORDER_KEYS = [
        'id', 'order_number', 'business_id', 'group_order_id', 'order_type', 'delivery_speed',
        'status', 'payment_method', 'payment_status',
        'subtotal', 'delivery_fee', 'rider_tip', 'discount', 'system_fee', 'total',
        'paid_amount', 'refunded_amount', 'refund_status', 'refund_amount', 'refund_requested_at', 'refunded_at',
        'delivery_address', 'delivery_latitude', 'delivery_longitude', 'notes',
        'rating', 'review', 'delivery_rating', 'rating_tags',
        'cancellation_reason', 'cancelled_at', 'accepted_at', 'completed_at', 'created_at', 'updated_at',
        'business', 'items', 'delivery',
    ];

    private const ITEM_KEYS = [
        'id', 'order_id', 'business_id', 'offering_id', 'product_name', 'quantity',
        'unit_price', 'original_unit_price', 'sale_label', 'subtotal', 'notes', 'status', 'ready_at',
        'cancelled_quantity', 'cancellation_reason', 'cancelled_at', 'rejection_reason', 'business', 'offering',
    ];

    private const DELIVERY_KEYS = [
        'id', 'status', 'dispatch_status', 'pickup_address', 'pickup_latitude', 'pickup_longitude',
        'delivery_address', 'delivery_latitude', 'delivery_longitude', 'assigned_at', 'picked_up_at',
        'delivered_at', 'rider',
    ];

    private const BUSINESS_KEYS = ['id', 'business_name', 'name', 'address', 'latitude', 'longitude'];

    private const BOOKING_KEYS = [
        'id', 'booking_number', 'business_id', 'booking_type', 'status',
        'customer_name', 'check_in_date', 'check_out_date', 'check_in_time', 'guests',
        'subtotal', 'total_amount', 'paid_amount', 'payment_status', 'payment_option', 'refund_due',
        'notes', 'cancellation_reason', 'cancelled_at', 'confirmed_at', 'completed_at', 'payment_due_at',
        'created_at', 'updated_at', 'type_label', 'business',
    ];

    private Municipality $municipality;

    private BusinessCategory $restaurantCategory;

    private User $tourist;

    private User $stranger;

    private User $rider;

    private Business $kitchen;

    private Business $grill;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(); // no outbound calls: delivery-fee routing falls back to the straight-line estimate

        $this->municipality = Municipality::create([
            'name' => 'Bansud', 'district' => '1st', 'province' => 'Oriental Mindoro', 'latitude' => 12.5, 'longitude' => 121.3,
        ]);
        $this->restaurantCategory = BusinessCategory::create(['name' => 'Restaurant']);
        $this->kitchen = $this->makeBusiness('Group Kitchen', 'owner.kitchen@example.com', $this->restaurantCategory, 12.51, 121.31);
        $this->grill = $this->makeBusiness('Second Grill', 'owner.grill@example.com', $this->restaurantCategory, 12.52, 121.32);

        $this->tourist = $this->user('tina.group@example.com', 'tourist', 'Tina Tourist');
        $this->stranger = $this->user('olga.other@example.com', 'tourist', 'Olga Other');
        $this->rider = $this->makeRider();
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    private function user(string $email, string $role, string $name, array $extra = []): User
    {
        return User::create(array_merge([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'account_status' => 'approved',
        ], $extra));
    }

    private function makeBusiness(string $name, string $ownerEmail, BusinessCategory $category, float $lat, float $lng): Business
    {
        $owner = $this->user($ownerEmail, 'business_owner', 'Owner of '.$name);
        $allDays = array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], [['open' => '00:00', 'close' => '23:59']]);
        $business = Business::create([
            'owner_id' => $owner->id,
            'business_category_id' => $category->id,
            'municipality_id' => $this->municipality->id,
            'business_name' => $name,
            'address' => $name.' Street, Bansud',
            'contact_number' => '09179990000',
            'email' => 'kitchen.private@example.com',
            'tin' => '123-456-789-000',
            'dti_sec_reg_number' => 'DTI-SECRET-42',
            'initial_capital' => 250000,
            'gross_floor_area' => 80,
            'number_of_employees' => 6,
            'status' => 'approved',
            'force_closed' => false,
            'business_hours' => $allDays,
            'latitude' => $lat,
            'longitude' => $lng,
        ]);
        // Not mass assignable; set as the registration flow stores it.
        $business->forceFill(['owner_address' => '56 Owner Street', 'owner_full_name' => 'Owner of '.$name])->save();

        return $business;
    }

    private function makeRider(): User
    {
        $rider = $this->user('rico.private@example.com', 'rider', 'Rico Rider', ['gcash_number' => '09178880101', 'gcash_account_name' => 'Rico Rider']);
        RiderDetail::create(['user_id' => $rider->id, 'rider_status' => 'busy', 'current_service' => 'food']);
        $rider->profile()->create([
            'first_name' => 'Rico',
            'last_name' => 'Rider',
            'mobile_number' => '09175550101',
            'house_no_street' => '12 Secret Lane',
            'zip_code' => '5210',
            'avatar' => 'profiles/rico.jpg',
        ]);

        return $rider;
    }

    /**
     * A group checkout. $ownerId false = the tourist; null = no owner.
     * $customerEmail false = the tourist's.
     */
    private function makeGroup(int|null|false $ownerId = false, string|null|false $customerEmail = false): GroupCheckout
    {
        return GroupCheckout::create([
            'reference_number' => 'GRP-'.Str::upper(Str::random(8)),
            'user_id' => $ownerId === false ? $this->tourist->id : $ownerId,
            'customer_name' => $this->tourist->name,
            'customer_email' => $customerEmail === false ? $this->tourist->email : $customerEmail,
            'customer_phone' => '09170000001',
            'order_type' => 'delivery',
            'payment_method' => 'gcash',
            'payment_status' => 'paid',
            'status' => 'partially_processing',
            'subtotal' => 300,
            'delivery_total' => 49,
            'grand_total' => 349,
            'paid_amount' => 349,
            'delivery_address' => 'Tourist Inn, Bansud',
        ]);
    }

    /** One order with one item. $ownerId false = the tourist; null = no owner. */
    private function placeOrder(
        string $type,
        Business $business,
        ?GroupCheckout $group = null,
        int|null|false $ownerId = false,
        string|null|false $customerEmail = false,
    ): Order {
        $order = Order::create([
            'order_number' => ($type === 'transport' ? 'TRP-' : 'ORD-').Str::upper(Str::random(8)),
            'business_id' => $business->id,
            'group_order_id' => $group?->id,
            'user_id' => $ownerId === false ? $this->tourist->id : $ownerId,
            'customer_name' => $this->tourist->name,
            'customer_email' => $customerEmail === false ? $this->tourist->email : $customerEmail,
            'customer_phone' => '09170000001',
            'order_type' => $type,
            'payment_method' => 'gcash',
            'payment_status' => 'paid',
            'status' => $type === 'transport' ? 'completed' : 'preparing',
            'subtotal' => 150,
            'delivery_fee' => 49,
            'total' => 199,
            'paid_amount' => 199,
            'refunded_amount' => 0,
            'delivery_address' => 'Tourist Inn, Bansud',
            'rider_delivery_earnings' => 40,
            'rider_financed_amount' => 150,
            'selected_rider_id' => $this->rider->id,
            'paymongo_refund_id' => 'ref_SECRET_123',
            'refund_failure_reason' => 'gateway timeout at PayMongo',
        ]);

        if ($type !== 'transport') {
            $offering = Offering::create([
                'business_id' => $business->id, 'name' => 'Adobo of '.$business->business_name, 'price' => 150,
                'is_available' => true, 'status' => 'available', 'image' => 'offerings/adobo.jpg',
            ]);
            OrderItem::create([
                'order_id' => $order->id,
                'business_id' => $business->id,
                'offering_id' => $offering->id,
                'product_name' => $offering->name,
                'quantity' => 1,
                'unit_price' => 150,
                'subtotal' => 150,
                'status' => 'preparing',
                'cancelled_by' => $business->owner_id,
            ]);
        }

        return $order;
    }

    private function makeTrip(?Order $order, ?GroupCheckout $group = null): Delivery
    {
        return Delivery::create([
            'order_id' => $order?->id,
            'group_checkout_id' => $group?->id,
            'rider_id' => $this->rider->id,
            'delivery_fee' => 49,
            'distance_km' => 3.5,
            'status' => 'en_route_pickup',
            'dispatch_status' => 'accepted',
            'pickup_address' => 'Group Kitchen, Bansud',
            'pickup_latitude' => 12.51,
            'pickup_longitude' => 121.31,
            'delivery_address' => 'Tourist Inn, Bansud',
            'delivery_latitude' => 12.60,
            'delivery_longitude' => 121.40,
            'rider_commission' => 40,
            'cash_due' => 199,
            'delivery_proof_path' => 'proofs/secret-dropoff.jpg',
        ]);
    }

    /** A complete two-restaurant group with its shared trip and a provider payment row. */
    private function makeFullGroup(int|null|false $ownerId = false, string|null|false $customerEmail = false): GroupCheckout
    {
        $group = $this->makeGroup($ownerId, $customerEmail);
        $first = $this->placeOrder('delivery', $this->kitchen, $group, $ownerId, $customerEmail);
        $this->placeOrder('delivery', $this->grill, $group, $ownerId, $customerEmail);
        $this->makeTrip($first, $group);
        $group->payments()->create([
            'payment_number' => 'PAY-'.Str::upper(Str::random(8)),
            'user_id' => $this->tourist->id,
            'amount' => 349,
            'currency' => 'PHP',
            'method' => 'gcash',
            'provider' => 'paymongo',
            // Unique per row; the secret prefix is what the assertions look for.
            'provider_payment_id' => 'pay_SECRET_456_'.$group->id,
            'provider_source_id' => 'src_SECRET_789_'.$group->id,
            'status' => 'paid',
            'metadata' => ['checkout_session' => 'cs_SECRET'],
            'paid_at' => now(),
        ]);

        return $group->fresh();
    }

    private function makeBooking(Business $business, int|null|false $ownerId = false, string|null|false $customerEmail = false, string $number = 'BK-1001'): Booking
    {
        return Booking::create([
            'booking_number' => $number,
            'business_id' => $business->id,
            'user_id' => $ownerId === false ? $this->tourist->id : $ownerId,
            'customer_name' => $this->tourist->name,
            'customer_email' => $customerEmail === false ? $this->tourist->email : $customerEmail,
            'customer_phone' => '09170000001',
            'booking_type' => 'resort',
            'status' => 'confirmed',
            'check_in_date' => now()->addDays(1)->toDateString(),
            'check_out_date' => now()->addDays(3)->toDateString(),
            'guests' => 2,
            'total_amount' => 4500,
            'paid_amount' => 0,
            'client_reference' => 'cref-SECRET-1',
        ]);
    }

    private function groupShow(GroupCheckout|int $group, ?User $as = null): TestResponse
    {
        $id = $group instanceof GroupCheckout ? $group->id : $group;

        return $this->actingAs($as ?? $this->tourist, 'sanctum')->getJson("/api/tourist/food/group-order/{$id}");
    }

    private function history(string $tab, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->tourist, 'sanctum')->getJson("/api/tourist/history?tab={$tab}");
    }

    // ------------------------------------------------------------------
    // Assertions
    // ------------------------------------------------------------------

    private function assertNoPrivateData(TestResponse $response): void
    {
        $json = $response->json() ?? [];
        $flat = json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        foreach (self::PRIVATE_VALUES as $value) {
            $this->assertStringNotContainsString($value, $flat, "The response exposes \"{$value}\".");
        }

        $keys = [];
        $collect = function (array $data) use (&$collect, &$keys): void {
            foreach ($data as $key => $value) {
                if (is_string($key)) {
                    $keys[$key] = true;
                }
                if (is_array($value)) {
                    $collect($value);
                }
            }
        };
        $collect($json);
        foreach (self::PRIVATE_KEYS as $key) {
            $this->assertArrayNotHasKey($key, $keys, "The response has a \"{$key}\" field somewhere.");
        }
    }

    private function assertOnlyKeys(array $allowed, array $data, string $where): void
    {
        $this->assertSame([], array_values(array_diff(array_keys($data), $allowed)), "{$where} has fields outside the allowlist.");
    }

    /** The group receipt carries exactly the allowlisted fields, and what TouristGroupOrder reads. */
    private function assertGroupShape(array $group, bool $expectTrip = true): void
    {
        $this->assertEqualsCanonicalizing(self::GROUP_KEYS, array_keys($group));
        foreach (['id', 'reference_number', 'status', 'payment_status', 'payment_method', 'order_type', 'subtotal', 'delivery_total', 'discount', 'grand_total', 'paid_amount', 'refunded_amount', 'delivery_address', 'created_at'] as $key) {
            $this->assertNotNull($group[$key] ?? null, "group.{$key} is missing.");
        }

        $this->assertCount(2, $group['orders']);
        foreach ($group['orders'] as $order) {
            $this->assertEqualsCanonicalizing(self::ORDER_KEYS, array_keys($order));
            foreach (['id', 'order_number', 'status', 'subtotal', 'total', 'payment_method'] as $key) {
                $this->assertNotNull($order[$key] ?? null, "group.orders.*.{$key} is missing.");
            }
            $this->assertArrayHasKey('refunded_amount', $order);
            $this->assertEqualsCanonicalizing(self::BUSINESS_KEYS, array_keys($order['business']));
            $this->assertNotEmpty($order['business']['name']);

            $this->assertNotEmpty($order['items']);
            foreach ($order['items'] as $item) {
                $this->assertEqualsCanonicalizing(self::ITEM_KEYS, array_keys($item));
                foreach (['id', 'product_name', 'quantity', 'unit_price', 'subtotal', 'status'] as $key) {
                    $this->assertNotNull($item[$key] ?? null, "group.orders.*.items.*.{$key} is missing.");
                }
                $this->assertArrayHasKey('cancelled_quantity', $item);
                $this->assertEqualsCanonicalizing(self::BUSINESS_KEYS, array_keys($item['business']));
                $this->assertEqualsCanonicalizing(['id', 'name', 'image', 'images'], array_keys($item['offering']));
                $this->assertSame('offerings/adobo.jpg', $item['offering']['image']);
            }

            if ($order['delivery'] !== null) {
                $this->assertEqualsCanonicalizing(self::DELIVERY_KEYS, array_keys($order['delivery']));
            }
        }

        if (! $expectTrip) {
            return;
        }
        $this->assertEqualsCanonicalizing(self::DELIVERY_KEYS, array_keys($group['delivery']));
        $this->assertSame('en_route_pickup', $group['delivery']['status']);
        $this->assertSame('accepted', $group['delivery']['dispatch_status']);
        $this->assertSame(['id' => $this->rider->id, 'name' => 'Rico Rider'], $group['delivery']['rider']);
    }

    // ------------------------------------------------------------------
    // GET /api/tourist/food/group-order/{id}
    // ------------------------------------------------------------------

    public function test_the_customer_sees_their_group_receipt_sanitized(): void
    {
        $group = $this->makeFullGroup();

        $response = $this->groupShow($group)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.group_order.id', $group->id)
            ->assertJsonPath('data.group_order.reference_number', $group->reference_number)
            ->assertJsonPath('data.group_order.status', 'partially_processing')
            ->assertJsonPath('data.group_order.orders.0.business.name', 'Group Kitchen')
            ->assertJsonPath('data.group_order.orders.1.business.name', 'Second Grill')
            ->assertJsonPath('data.group_order.orders.0.items.0.product_name', 'Adobo of Group Kitchen')
            ->assertJsonPath('data.group_order.delivery.rider.name', 'Rico Rider');

        $this->assertGroupShape($response->json('data.group_order'));
        $this->assertNoPrivateData($response);
        // The receipt still shows what the customer paid.
        $response->assertJsonPath('data.group_order.grand_total', fn ($total) => (float) $total === 349.0)
            ->assertJsonPath('data.group_order.orders.0.total', fn ($total) => (float) $total === 199.0);
    }

    public function test_another_tourist_cannot_open_a_group_checkout(): void
    {
        $group = $this->makeFullGroup();

        $response = $this->groupShow($group, $this->stranger)->assertForbidden();

        $response->assertJsonMissingPath('data');
        $this->assertNoPrivateData($response);
        foreach (['Rico Rider', 'Group Kitchen', $group->reference_number] as $value) {
            $this->assertStringNotContainsString($value, (string) $response->getContent());
        }
    }

    public function test_the_owner_id_wins_over_a_matching_e_mail(): void
    {
        // Owned by another account; its stored e-mail happens to be this tourist's.
        $group = $this->makeFullGroup(ownerId: $this->stranger->id, customerEmail: $this->tourist->email);

        $this->groupShow($group)->assertForbidden()->assertJsonMissingPath('data');
        $this->groupShow($group, $this->stranger)->assertOk()->assertJsonPath('data.group_order.id', $group->id);
    }

    /** @return array<string, array{string|null}> */
    public static function ownerlessGroupsOfNobodyHere(): array
    {
        return [
            'no customer e-mail' => [null],
            'blank customer e-mail' => ['   '],
            'empty customer e-mail' => [''],
            'another customer\'s e-mail' => ['olga.other@example.com'],
        ];
    }

    #[DataProvider('ownerlessGroupsOfNobodyHere')]
    public function test_a_group_checkout_without_an_owner_is_forbidden(?string $customerEmail): void
    {
        $group = $this->makeFullGroup(ownerId: null, customerEmail: $customerEmail);
        $this->assertNull($group->user_id);

        $response = $this->groupShow($group)->assertForbidden();

        $response->assertJsonMissingPath('data');
        $this->assertNoPrivateData($response);
        foreach (['Rico Rider', 'Group Kitchen', $group->reference_number] as $value) {
            $this->assertStringNotContainsString($value, (string) $response->getContent());
        }
    }

    public function test_an_ownerless_group_with_a_blank_e_mail_is_forbidden_to_everyone(): void
    {
        $group = $this->makeFullGroup(ownerId: null, customerEmail: '  ');

        foreach ([$this->tourist, $this->stranger] as $user) {
            $this->groupShow($group, $user)->assertForbidden();
        }
    }

    public function test_the_matching_customer_opens_their_legacy_ownerless_group(): void
    {
        // user_id nulled (e.g. account removed and the address re-registered):
        // the stored e-mail decides, trimmed and case-insensitive.
        $group = $this->makeFullGroup(ownerId: null, customerEmail: ' Tina.Group@Example.com ');
        $this->assertNull($group->user_id);

        $response = $this->groupShow($group)
            ->assertOk()
            ->assertJsonPath('data.group_order.id', $group->id);

        $this->assertGroupShape($response->json('data.group_order'));
        $this->assertNoPrivateData($response);
        // Somebody else with a different address still cannot.
        $this->groupShow($group, $this->stranger)->assertForbidden();
    }

    public function test_a_group_receipt_without_a_rider_yet_has_no_rider(): void
    {
        $group = $this->makeGroup();
        $this->placeOrder('delivery', $this->kitchen, $group);
        $this->placeOrder('delivery', $this->grill, $group);

        $response = $this->groupShow($group)
            ->assertOk()
            ->assertJsonPath('data.group_order.delivery', null);

        $this->assertGroupShape($response->json('data.group_order'), expectTrip: false);
        $this->assertNoPrivateData($response);
    }

    public function test_a_missing_group_is_not_found(): void
    {
        $this->makeFullGroup();

        $this->groupShow(999999)->assertNotFound()->assertJsonMissingPath('data.group_order');
    }

    public function test_the_group_receipt_requires_sign_in(): void
    {
        $group = $this->makeFullGroup();

        $response = $this->getJson("/api/tourist/food/group-order/{$group->id}")->assertUnauthorized();
        $this->assertStringNotContainsString($group->reference_number, (string) $response->getContent());
    }

    // ------------------------------------------------------------------
    // POST /api/tourist/food/group-order
    // ------------------------------------------------------------------

    private function offering(Business $business, string $name, float $price): Offering
    {
        return app(MenuAvailabilityService::class)->create(fn () => Offering::create([
            'business_id' => $business->id, 'name' => $name, 'price' => $price, 'is_available' => true,
            'status' => 'available', 'image' => 'offerings/adobo.jpg',
        ]), 'test.create');
    }

    public function test_placing_a_group_order_returns_a_sanitized_receipt(): void
    {
        $inasal = $this->offering($this->kitchen, 'Chicken Inasal', 150);
        $halo = $this->offering($this->grill, 'Halo-halo', 90);

        $response = $this->actingAs($this->tourist, 'sanctum')->postJson('/api/tourist/food/group-order', [
            'restaurants' => [
                ['business_id' => $this->kitchen->id, 'items' => [['offering_id' => $inasal->id, 'quantity' => 2, 'notes' => null]]],
                ['business_id' => $this->grill->id, 'items' => [['offering_id' => $halo->id, 'quantity' => 1, 'notes' => null]]],
            ],
            'order_type' => 'delivery',
            'delivery_address' => 'Tourist Inn, Bansud',
            'delivery_latitude' => 12.6,
            'delivery_longitude' => 121.4,
            'delivery_speed' => 'standard',
            'rider_tip' => 0,
            'customer_phone' => '09171234567',
            'payment_method' => 'gcash',
        ])->assertCreated()->assertJsonPath('success', true);

        $group = GroupCheckout::sole();
        // What the cart reads to continue to payment.
        $response->assertJsonPath('data.group_order.id', $group->id)
            ->assertJsonPath('data.group_order.reference_number', $group->reference_number);

        $data = $response->json('data.group_order');
        $this->assertEqualsCanonicalizing(self::GROUP_KEYS, array_keys($data));
        foreach ($data['orders'] as $order) {
            $this->assertOnlyKeys(self::ORDER_KEYS, $order, 'group_order.orders.*');
            $this->assertEqualsCanonicalizing(self::BUSINESS_KEYS, array_keys($order['business']));
            foreach ($order['items'] as $item) {
                $this->assertOnlyKeys(self::ITEM_KEYS, $item, 'group_order.orders.*.items.*');
            }
        }
        if ($data['delivery'] !== null) {
            $this->assertEqualsCanonicalizing(self::DELIVERY_KEYS, array_keys($data['delivery']));
        }
        $this->assertNoPrivateData($response);
        // The phone the checkout sent is the customer's own, but it is not echoed back either.
        $this->assertStringNotContainsString('09171234567', (string) $response->getContent());
    }

    // ------------------------------------------------------------------
    // GET /api/tourist/history
    // ------------------------------------------------------------------

    public function test_food_history_lists_orders_and_groups_sanitized(): void
    {
        $order = $this->placeOrder('delivery', $this->kitchen);
        $this->makeTrip($order);
        $group = $this->makeFullGroup();

        $response = $this->history('food')->assertOk();

        $orders = $response->json('data.orders.data');
        $this->assertSame([$order->id], array_column($orders, 'id'));
        $this->assertOnlyKeys(self::ORDER_KEYS, $orders[0], 'orders.data.*');
        foreach (['id', 'order_number', 'status', 'total', 'created_at'] as $key) {
            $this->assertNotNull($orders[0][$key] ?? null, "orders.data.*.{$key} is missing.");
        }
        $this->assertSame('Group Kitchen', $orders[0]['business']['name']);
        $this->assertEqualsCanonicalizing(self::BUSINESS_KEYS, array_keys($orders[0]['business']));
        $this->assertSame('Adobo of Group Kitchen', $orders[0]['items'][0]['product_name']);

        $groups = $response->json('data.group_orders.data');
        $this->assertSame([$group->id], array_column($groups, 'id'));
        $this->assertGroupShape($groups[0]);
        $this->assertSame($group->reference_number, $groups[0]['reference_number']);

        // Pagination metadata the pages rely on is unchanged.
        $response->assertJsonPath('data.orders.current_page', 1)
            ->assertJsonPath('data.group_orders.current_page', 1);
        $this->assertNoPrivateData($response);
    }

    public function test_transport_history_lists_rides_sanitized_and_not_in_the_food_tab(): void
    {
        $ride = $this->placeOrder('transport', $this->kitchen);
        $this->makeTrip($ride);

        $response = $this->history('transport')->assertOk();

        $trips = $response->json('data.trips.data');
        $this->assertSame([$ride->id], array_column($trips, 'id'));
        $this->assertOnlyKeys(self::ORDER_KEYS, $trips[0], 'trips.data.*');
        foreach (['id', 'order_number', 'status', 'total', 'created_at'] as $key) {
            $this->assertNotNull($trips[0][$key] ?? null, "trips.data.*.{$key} is missing.");
        }
        $this->assertNoPrivateData($response);

        $this->assertSame([], $this->history('food')->assertOk()->json('data.orders.data'));
    }

    public function test_booking_history_lists_bookings_sanitized(): void
    {
        $resortCategory = BusinessCategory::create(['name' => 'Hotel']);
        $hotel = $this->makeBusiness('Seaside Hotel', 'owner.resort@example.com', $resortCategory, 12.53, 121.33);
        $booking = $this->makeBooking($hotel);

        $response = $this->history('bookings')->assertOk()
            ->assertJsonPath('data.bookings.data.0.id', $booking->id)
            ->assertJsonPath('data.bookings.data.0.booking_number', 'BK-1001')
            ->assertJsonPath('data.bookings.data.0.booking_type', 'resort')
            // Hotel stays share booking_type 'resort' (Hotels Phase 1).
            ->assertJsonPath('data.bookings.data.0.type_label', 'hotel')
            ->assertJsonPath('data.bookings.data.0.customer_name', 'Tina Tourist')
            ->assertJsonPath('data.bookings.data.0.business.business_name', 'Seaside Hotel')
            ->assertJsonPath('data.bookings.data.0.business.category.name', 'Hotel');

        $row = $response->json('data.bookings.data.0');
        $this->assertEqualsCanonicalizing(self::BOOKING_KEYS, array_keys($row));
        foreach (['status', 'total_amount', 'check_in_date', 'check_out_date', 'created_at'] as $key) {
            $this->assertNotNull($row[$key] ?? null, "bookings.data.*.{$key} is missing.");
        }
        $this->assertEqualsCanonicalizing([...self::BUSINESS_KEYS, 'category'], array_keys($row['business']));
        $this->assertNoPrivateData($response);
    }

    public function test_history_lists_only_the_signed_in_tourists_own_records(): void
    {
        $mine = $this->placeOrder('delivery', $this->kitchen);
        // Owned by this tourist even though the address on the order changed since.
        $mineOldAddress = $this->placeOrder('delivery', $this->kitchen, null, $this->tourist->id, 'tina.old@example.com');
        // Placed before user ids: matched by the e-mail, trimmed and case-insensitive.
        $legacy = $this->placeOrder('delivery', $this->kitchen, null, null, ' TINA.group@example.COM ');
        // Not this tourist's: another account's order that carries this address,
        // an ownerless order with a blank e-mail, and another customer's.
        $this->placeOrder('delivery', $this->kitchen, null, $this->stranger->id, $this->tourist->email);
        $this->placeOrder('delivery', $this->kitchen, null, null, '  ');
        $this->placeOrder('delivery', $this->kitchen, null, null, null);
        $this->placeOrder('delivery', $this->kitchen, null, null, $this->stranger->email);

        $myGroup = $this->makeFullGroup();
        $legacyGroup = $this->makeFullGroup(ownerId: null, customerEmail: 'Tina.Group@example.com');
        $this->makeFullGroup(ownerId: $this->stranger->id, customerEmail: $this->tourist->email);
        $this->makeFullGroup(ownerId: null, customerEmail: ' ');

        $myRide = $this->placeOrder('transport', $this->kitchen);
        $this->placeOrder('transport', $this->kitchen, null, $this->stranger->id, $this->tourist->email);
        $this->placeOrder('transport', $this->kitchen, null, null, '');

        $myBooking = $this->makeBooking($this->kitchen, number: 'BK-MINE');
        $legacyBooking = $this->makeBooking($this->kitchen, null, ' tina.GROUP@example.com', 'BK-LEGACY');
        $this->makeBooking($this->kitchen, $this->stranger->id, $this->tourist->email, 'BK-OTHER');
        $this->makeBooking($this->kitchen, null, ' ', 'BK-BLANK');

        $food = $this->history('food')->assertOk();
        $this->assertEqualsCanonicalizing([$mine->id, $mineOldAddress->id, $legacy->id], array_column($food->json('data.orders.data'), 'id'));
        $this->assertEqualsCanonicalizing([$myGroup->id, $legacyGroup->id], array_column($food->json('data.group_orders.data'), 'id'));

        $this->assertSame([$myRide->id], array_column($this->history('transport')->assertOk()->json('data.trips.data'), 'id'));

        $this->assertEqualsCanonicalizing(
            [$myBooking->id, $legacyBooking->id],
            array_column($this->history('bookings')->assertOk()->json('data.bookings.data'), 'id')
        );

        // The other tourist sees only their own owned rows (not the ones that merely carry Tina's address).
        $theirs = $this->history('food', $this->stranger)->assertOk();
        $this->assertCount(2, $theirs->json('data.orders.data'));
        $this->assertCount(1, $theirs->json('data.group_orders.data'));
    }

    public function test_history_requires_sign_in(): void
    {
        $this->placeOrder('delivery', $this->kitchen);

        foreach (['food', 'transport', 'bookings'] as $tab) {
            $this->getJson("/api/tourist/history?tab={$tab}")->assertUnauthorized();
        }
    }
}
