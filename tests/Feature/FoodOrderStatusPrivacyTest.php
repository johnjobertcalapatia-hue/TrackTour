<?php

namespace Tests\Feature;

use App\Models\BookingDispatchLog;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Delivery;
use App\Models\GroupCheckout;
use App\Models\Municipality;
use App\Models\Offering;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RiderDetail;
use App\Models\RiderLocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Phase 1B (security review 2026-12-03): GET /api/tourist/food/order/{order}/status
 * answered for rides and for orders without an owner, and serialized raw
 * models: the assigned and every offered rider (mobile and GCash numbers,
 * e-mail, home address), the restaurant (TIN, DTI/SEC number, capital, owner)
 * and the trip's commission, cash and dispatch internals. The customer now
 * gets explicit allowlisted fields, with the rider as {id, name} only.
 */
class FoodOrderStatusPrivacyTest extends TestCase
{
    use RefreshDatabase;

    /** Values that must never appear anywhere in an order-status response. */
    private const PRIVATE_VALUES = [
        // assigned rider
        '09175550101', '09178880101', 'rico.private@example.com', '12 Secret Lane', 'profiles/rico.jpg',
        // rider who was only offered the job
        '09175550202', '09178880202', 'bea.private@example.com', '34 Hidden Road', 'Bea Offered',
        // restaurant registration and owner
        '123-456-789-000', 'DTI-SECRET-42', '56 Owner Street', 'owner.status@example.com', 'kitchen.private@example.com',
        // trip and payment internals
        'proofs/secret-dropoff.jpg', 'ref_SECRET_123', 'gateway timeout at PayMongo',
    ];

    /** Fields that must not appear at any depth of the response. */
    private const PRIVATE_KEYS = [
        // rider user, profile and dispatch logs
        'mobile_number', 'mobile_verified_at', 'gcash_number', 'gcash_account_name', 'house_no_street', 'barangay_id',
        'zip_code', 'avatar', 'profile', 'email', 'dispatchLogs', 'dispatch_logs', 'failed_login_attempts', 'locked_until',
        // restaurant registration, owner and ranking
        'owner_id', 'owner', 'owner_address', 'tin', 'dti_sec_reg_number', 'initial_capital', 'gross_floor_area',
        'number_of_employees', 'legal_entity_type', 'popularity_score', 'contact_number',
        // trip commission, cash and dispatch internals
        'rider_commission', 'cash_due', 'cash_received', 'change_given', 'purchasing_cash', 'rider_cash_fund_id',
        'delivery_proof_path', 'trip_evidence', 'route_history', 'location_sequence', 'current_offer_id',
        'dispatch_phase', 'targeted_attempts', 'dispatch_attempts', 'review_rider_id', 'rider_id',
        // order rider pay, rider selection and payment internals
        'rider_delivery_earnings', 'rider_financed_amount', 'selected_rider_id', 'rider_eta_seconds',
        'paymongo_refund_id', 'refund_failure_reason', 'customer_phone', 'customer_email', 'cancelled_by', 'rejected_by',
    ];

    private const DELIVERY_KEYS = [
        'id', 'status', 'dispatch_status', 'pickup_address', 'pickup_latitude', 'pickup_longitude',
        'delivery_address', 'delivery_latitude', 'delivery_longitude', 'assigned_at', 'picked_up_at',
        'delivered_at', 'rider',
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

    private const BUSINESS_KEYS = ['id', 'business_name', 'name', 'address', 'latitude', 'longitude'];

    private Municipality $municipality;

    private BusinessCategory $category;

    private User $tourist;

    private User $rider;

    private User $offeredRider;

    private Business $restaurant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->municipality = Municipality::create([
            'name' => 'Bansud', 'district' => '1st', 'province' => 'Oriental Mindoro', 'latitude' => 12.5, 'longitude' => 121.3,
        ]);
        $this->category = BusinessCategory::create(['name' => 'Restaurant']);
        $this->restaurant = $this->makeRestaurant('Status Kitchen', 'owner.status@example.com', 12.51, 121.31);

        $this->tourist = $this->user('tina.status@example.com', 'tourist', 'Tina Tourist');
        $this->tourist->profile()->create(['first_name' => 'Tina', 'last_name' => 'Tourist', 'mobile_number' => '09170000001']);

        $this->rider = $this->makeRider('rico.private@example.com', 'Rico Rider', '09175550101', '09178880101', '12 Secret Lane', 'profiles/rico.jpg');
        $this->offeredRider = $this->makeRider('bea.private@example.com', 'Bea Offered', '09175550202', '09178880202', '34 Hidden Road', null);
    }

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

    private function makeRestaurant(string $name, string $ownerEmail, float $lat, float $lng): Business
    {
        $owner = $this->user($ownerEmail, 'business_owner', 'Owner of '.$name);
        $business = Business::create([
            'owner_id' => $owner->id,
            'business_category_id' => $this->category->id,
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
            'latitude' => $lat,
            'longitude' => $lng,
        ]);
        // Not mass assignable; set as the registration flow stores it.
        $business->forceFill(['owner_address' => '56 Owner Street'])->save();

        return $business;
    }

    private function makeRider(string $email, string $name, string $mobile, string $gcash, string $street, ?string $avatar): User
    {
        $rider = $this->user($email, 'rider', $name, ['gcash_number' => $gcash, 'gcash_account_name' => $name]);
        RiderDetail::create(['user_id' => $rider->id, 'rider_status' => 'busy', 'current_service' => 'food']);
        [$first, $last] = explode(' ', $name);
        $rider->profile()->create([
            'first_name' => $first,
            'last_name' => $last,
            'mobile_number' => $mobile,
            'house_no_street' => $street,
            'zip_code' => '5210',
            'avatar' => $avatar,
        ]);

        return $rider;
    }

    /**
     * One order with one item. $ownerId false = the tourist; null = no owner
     * (orders placed before orders.user_id existed). $customerEmail false =
     * the tourist's.
     */
    private function placeOrder(
        string $type,
        Business $business,
        int|null|false $ownerId = false,
        ?GroupCheckout $group = null,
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
            'payment_method' => 'cash',
            'payment_status' => 'pending',
            'status' => $type === 'transport' ? 'pending' : 'preparing',
            'subtotal' => 150,
            'delivery_fee' => 49,
            'total' => 199,
            'delivery_address' => 'Tourist Inn, Bansud',
            'rider_delivery_earnings' => 40,
            'rider_financed_amount' => 150,
            'selected_rider_id' => $this->rider->id,
            'paymongo_refund_id' => 'ref_SECRET_123',
            'refund_failure_reason' => 'gateway timeout at PayMongo',
        ]);

        if (in_array($type, ['delivery', 'pickup'], true)) {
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

    private function makeTrip(?Order $order, ?User $rider, string $tripStatus = 'assigned', ?GroupCheckout $group = null): Delivery
    {
        return Delivery::create([
            'order_id' => $order?->id,
            'group_checkout_id' => $group?->id,
            'rider_id' => $rider?->id,
            'delivery_fee' => 49,
            'distance_km' => 3.5,
            'status' => $rider ? $tripStatus : 'waiting',
            'dispatch_status' => $rider ? 'accepted' : 'notified',
            'pickup_address' => 'Status Kitchen, Bansud',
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

    private function makeOrder(
        string $type,
        ?User $rider,
        string $tripStatus = 'assigned',
        int|null|false $ownerId = false,
        string|null|false $customerEmail = false,
    ): Order {
        $order = $this->placeOrder($type, $this->restaurant, $ownerId, null, $customerEmail);
        $this->makeTrip($order, $rider, $tripStatus);

        return $order->fresh();
    }

    /** The offered rider declined; the assigned rider (if any) accepted. */
    private function recordOffers(Delivery $delivery, bool $accepted = true): void
    {
        BookingDispatchLog::create([
            'delivery_id' => $delivery->id, 'rider_id' => $this->offeredRider->id, 'distance_km' => 1.2,
            'response' => 'declined', 'dispatched_at' => now()->subMinutes(3), 'responded_at' => now()->subMinutes(2),
        ]);
        if ($accepted) {
            BookingDispatchLog::create([
                'delivery_id' => $delivery->id, 'rider_id' => $this->rider->id, 'distance_km' => 1.5,
                'response' => 'accepted', 'dispatched_at' => now()->subMinute(), 'responded_at' => now(),
            ]);
        }
    }

    private function orderStatus(Order $order, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->tourist)->getJson("/api/tourist/food/order/{$order->id}/status");
    }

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

    /** Exactly the allowlisted fields, and the ones the status page reads have values. */
    private function assertCustomerShape(TestResponse $response, bool $orderHasOwnTrip = true): void
    {
        $order = $response->json('data.order');
        $this->assertEqualsCanonicalizing(
            [],
            array_values(array_diff(array_keys($order), self::ORDER_KEYS)),
            'data.order has fields outside the allowlist.'
        );
        foreach (['id', 'order_number', 'status', 'order_type', 'subtotal', 'delivery_fee', 'total', 'payment_method', 'payment_status', 'delivery_address', 'created_at'] as $key) {
            $this->assertNotNull($order[$key] ?? null, "data.order.{$key} is missing.");
        }
        $this->assertArrayHasKey('cancelled_at', $order);
        $this->assertArrayHasKey('cancellation_reason', $order);

        $this->assertEqualsCanonicalizing(self::BUSINESS_KEYS, array_keys($order['business']));
        $this->assertNotEmpty($order['business']['name']);
        $this->assertNotEmpty($order['business']['address']);

        $this->assertNotEmpty($order['items']);
        foreach ($order['items'] as $item) {
            foreach (['product_name', 'quantity', 'unit_price'] as $key) {
                $this->assertNotNull($item[$key] ?? null, "data.order.items.*.{$key} is missing.");
            }
            $this->assertEqualsCanonicalizing(self::BUSINESS_KEYS, array_keys($item['business']));
            $this->assertEqualsCanonicalizing(['id', 'name', 'image', 'images'], array_keys($item['offering']));
            $this->assertSame('offerings/adobo.jpg', $item['offering']['image']);
        }

        $delivery = $response->json('data.delivery');
        if ($delivery === null) {
            // A pickup order has no trip.
            $this->assertNull($order['delivery']);

            return;
        }
        $this->assertEqualsCanonicalizing(self::DELIVERY_KEYS, array_keys($delivery));
        foreach (['status', 'dispatch_status', 'pickup_address', 'delivery_address', 'pickup_latitude', 'pickup_longitude', 'delivery_latitude', 'delivery_longitude'] as $key) {
            $this->assertNotNull($delivery[$key], "data.delivery.{$key} is missing.");
        }

        if ($orderHasOwnTrip) {
            $this->assertSame($delivery, $order['delivery'], 'order.delivery is the same trip as the top-level delivery.');
        } else {
            $this->assertNull($order['delivery']);
        }
    }

    public function test_food_order_status_returns_the_rider_as_id_and_name_only(): void
    {
        $order = $this->makeOrder('delivery', $this->rider);
        $this->recordOffers($order->delivery);
        RiderLocation::create(['rider_id' => $this->rider->id, 'latitude' => 12.55, 'longitude' => 121.35, 'recorded_at' => now()]);

        $response = $this->orderStatus($order)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.order.id', $order->id)
            ->assertJsonPath('data.order.status', 'preparing')
            ->assertJsonPath('data.delivery.status', 'assigned')
            ->assertJsonPath('data.delivery.dispatch_status', 'accepted')
            ->assertJsonPath('data.delivery_route_active', false)
            ->assertJsonPath('data.rider_location.latitude', 12.55)
            ->assertJsonPath('data.rider_location.longitude', 121.35)
            ->assertJsonPath('data.pickup_stops.0.business_name', 'Status Kitchen')
            ->assertJsonMissingPath('data.dispatchLogs');

        // Exactly these two fields, in both places the app reads the rider from.
        $expected = ['id' => $this->rider->id, 'name' => 'Rico Rider'];
        $this->assertSame($expected, $response->json('data.delivery.rider'));
        $this->assertSame($expected, $response->json('data.order.delivery.rider'));
        $this->assertCustomerShape($response);
    }

    public function test_food_order_status_exposes_no_rider_restaurant_or_internal_trip_data(): void
    {
        $order = $this->makeOrder('delivery', $this->rider, 'picked_up');
        $this->recordOffers($order->delivery);

        $response = $this->orderStatus($order)->assertOk();

        $this->assertNoPrivateData($response);
        $this->assertCustomerShape($response);
        // The customer still sees what they are paying.
        $response->assertJsonPath('data.order.total', fn ($total) => (float) $total === 199.0)
            ->assertJsonPath('data.order.delivery_fee', fn ($fee) => (float) $fee === 49.0);
    }

    public function test_food_order_waiting_for_a_rider_still_returns_its_status(): void
    {
        $order = $this->makeOrder('delivery', null);
        $this->recordOffers($order->delivery, accepted: false);

        $response = $this->orderStatus($order)
            ->assertOk()
            ->assertJsonPath('data.order.status', 'preparing')
            ->assertJsonPath('data.delivery.status', 'waiting')
            ->assertJsonPath('data.delivery.rider', null)
            ->assertJsonPath('data.order.delivery.rider', null)
            ->assertJsonPath('data.rider_location', null);

        $this->assertNoPrivateData($response);
        $this->assertCustomerShape($response);
    }

    /** @return array<string, array{bool}> */
    public static function groupTripOwners(): array
    {
        return [
            'trip on the canonical order (current checkout)' => [true],
            'trip on the group only (order_id null)' => [false],
        ];
    }

    #[DataProvider('groupTripOwners')]
    public function test_group_checkout_orders_show_the_shared_trip_sanitized(bool $tripOnCanonicalOrder): void
    {
        $second = $this->makeRestaurant('Second Grill', 'owner.second@example.com', 12.52, 121.32);
        $group = GroupCheckout::create([
            'reference_number' => 'GRP-'.Str::upper(Str::random(8)),
            'user_id' => $this->tourist->id,
            'customer_name' => $this->tourist->name,
            'customer_phone' => '09170000001',
            'order_type' => 'delivery',
            'payment_method' => 'cash',
            'payment_status' => 'pending',
            'status' => 'pending',
            'subtotal' => 300,
            'delivery_total' => 49,
            'grand_total' => 349,
            'delivery_address' => 'Tourist Inn, Bansud',
        ]);
        $first = $this->placeOrder('delivery', $this->restaurant, false, $group);
        $other = $this->placeOrder('delivery', $second, false, $group);
        $trip = $this->makeTrip($tripOnCanonicalOrder ? $first : null, $this->rider, 'en_route_pickup', $group);
        $this->recordOffers($trip);

        $expectedRider = ['id' => $this->rider->id, 'name' => 'Rico Rider'];

        foreach ([$first, $other] as $order) {
            $ownsTrip = $tripOnCanonicalOrder && $order->is($first);
            $response = $this->orderStatus($order)
                ->assertOk()
                ->assertJsonPath('data.order.id', $order->id)
                ->assertJsonPath('data.order.group_order_id', $group->id)
                ->assertJsonPath('data.delivery.id', $trip->id)
                ->assertJsonMissingPath('data.dispatchLogs');

            $this->assertSame($expectedRider, $response->json('data.delivery.rider'));
            if ($ownsTrip) {
                $this->assertSame($expectedRider, $response->json('data.order.delivery.rider'));
            } else {
                // This restaurant's order reaches the trip through the group.
                $this->assertNull($response->json('data.order.delivery'));
            }
            $this->assertSame(
                $order->is($first) ? 'Status Kitchen' : 'Second Grill',
                $response->json('data.order.business.name')
            );
            $this->assertNoPrivateData($response);
            $this->assertCustomerShape($response, orderHasOwnTrip: $ownsTrip);
        }
    }

    public function test_a_ride_cannot_be_read_through_the_food_order_status_endpoint(): void
    {
        $ride = $this->makeOrder('transport', $this->rider, 'picked_up');
        $this->recordOffers($ride->delivery);

        $response = $this->orderStatus($ride)
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Order not found.')
            ->assertJsonMissingPath('data');

        // Nothing about the rider or the passenger in the refusal.
        $this->assertNoPrivateData($response);
        $body = json_encode($response->json(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        foreach (['Rico Rider', '09170000001', 'Tourist Inn', $ride->order_number] as $value) {
            $this->assertStringNotContainsString($value, $body);
        }
    }

    public function test_another_users_food_order_is_still_forbidden(): void
    {
        $stranger = $this->user('olga.other@example.com', 'tourist', 'Olga Other');
        $order = $this->makeOrder('delivery', $this->rider);

        $response = $this->orderStatus($order, $stranger)->assertForbidden();

        $this->assertNoPrivateData($response);
        $this->assertStringNotContainsString('Rico Rider', (string) $response->getContent());
        $this->assertStringNotContainsString($order->order_number, (string) $response->getContent());
    }

    public function test_another_users_ride_is_still_forbidden(): void
    {
        $stranger = $this->user('olga.other@example.com', 'tourist', 'Olga Other');
        $ride = $this->makeOrder('transport', $this->rider, 'picked_up');

        $response = $this->orderStatus($ride, $stranger)->assertForbidden();

        $this->assertNoPrivateData($response);
        $this->assertStringNotContainsString('Rico Rider', (string) $response->getContent());
    }

    /** @return array<string, array{string|null}> */
    public static function ownerlessOrdersOfNobodyHere(): array
    {
        return [
            'no customer e-mail' => [null],
            'blank customer e-mail' => ['  '],
            'another customer\'s e-mail' => ['olga.other@example.com'],
        ];
    }

    #[DataProvider('ownerlessOrdersOfNobodyHere')]
    public function test_a_food_order_without_an_owner_is_forbidden(?string $customerEmail): void
    {
        $order = $this->makeOrder('delivery', $this->rider, 'picked_up', ownerId: null, customerEmail: $customerEmail);
        $this->assertNull($order->user_id);

        $response = $this->orderStatus($order)->assertForbidden();

        $this->assertNoPrivateData($response);
        $response->assertJsonMissingPath('data');
        foreach (['Rico Rider', 'Status Kitchen', $order->order_number] as $value) {
            $this->assertStringNotContainsString($value, (string) $response->getContent());
        }
    }

    #[DataProvider('ownerlessOrdersOfNobodyHere')]
    public function test_a_ride_without_an_owner_is_forbidden(?string $customerEmail): void
    {
        $ride = $this->makeOrder('transport', $this->rider, 'picked_up', ownerId: null, customerEmail: $customerEmail);
        $this->assertNull($ride->user_id);

        $response = $this->orderStatus($ride)->assertForbidden();

        $this->assertNoPrivateData($response);
        $response->assertJsonMissingPath('data');
        foreach (['Rico Rider', $ride->order_number] as $value) {
            $this->assertStringNotContainsString($value, (string) $response->getContent());
        }
    }

    public function test_the_customers_own_order_from_before_user_ids_still_opens_sanitized(): void
    {
        // Placed before orders.user_id existed: owned through the customer
        // e-mail, as the tourist order list (which links here) decides.
        $order = $this->makeOrder('delivery', $this->rider, 'picked_up', ownerId: null, customerEmail: ' Tina.Status@Example.com ');
        $this->recordOffers($order->delivery);

        $response = $this->orderStatus($order)
            ->assertOk()
            ->assertJsonPath('data.order.id', $order->id);

        $this->assertSame(['id' => $this->rider->id, 'name' => 'Rico Rider'], $response->json('data.delivery.rider'));
        $this->assertNoPrivateData($response);
        $this->assertCustomerShape($response);
    }

    public function test_the_customers_own_ride_from_before_user_ids_is_not_served_here(): void
    {
        $ride = $this->makeOrder('transport', $this->rider, 'picked_up', ownerId: null, customerEmail: $this->tourist->email);

        $response = $this->orderStatus($ride)
            ->assertNotFound()
            ->assertJsonPath('message', 'Order not found.')
            ->assertJsonMissingPath('data');

        $this->assertNoPrivateData($response);
        $this->assertStringNotContainsString('Rico Rider', (string) $response->getContent());
    }

    public function test_a_pickup_order_returns_its_status_without_a_trip(): void
    {
        $order = $this->placeOrder('pickup', $this->restaurant)->fresh();

        $response = $this->orderStatus($order)
            ->assertOk()
            ->assertJsonPath('data.order.order_type', 'pickup')
            ->assertJsonPath('data.order.status', 'preparing')
            ->assertJsonPath('data.delivery', null)
            ->assertJsonPath('data.order.delivery', null)
            ->assertJsonPath('data.rider_location', null)
            ->assertJsonPath('data.tracking', null)
            ->assertJsonPath('data.delivery_route_active', false)
            ->assertJsonPath('data.pickup_stops.0.business_name', 'Status Kitchen')
            ->assertJsonPath('data.order.items.0.business.name', 'Status Kitchen');

        $this->assertNoPrivateData($response);
        $this->assertCustomerShape($response);
    }

    /** @return array<string, array{string}> */
    public static function nonFoodOrderTypes(): array
    {
        return [
            'dine_in (old column comment, never written)' => ['dine_in'],
            'upper-case variant' => ['DELIVERY'],
            'empty' => [''],
            'unrelated' => ['booking'],
        ];
    }

    #[DataProvider('nonFoodOrderTypes')]
    public function test_an_order_of_any_other_type_is_not_served(string $type): void
    {
        $order = $this->makeOrder($type, $this->rider);

        $response = $this->orderStatus($order)
            ->assertNotFound()
            ->assertJsonPath('message', 'Order not found.')
            ->assertJsonMissingPath('data');

        $this->assertNoPrivateData($response);
        $this->assertStringNotContainsString('Rico Rider', (string) $response->getContent());
    }

    public function test_the_status_endpoint_requires_sign_in(): void
    {
        $order = $this->makeOrder('delivery', $this->rider);

        $response = $this->getJson("/api/tourist/food/order/{$order->id}/status")->assertUnauthorized();

        $this->assertStringNotContainsString('Rico Rider', (string) $response->getContent());
    }
}
