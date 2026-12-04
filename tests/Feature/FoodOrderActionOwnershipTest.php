<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Municipality;
use App\Models\Offering;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Security finding 2026-12-04: cancel, cancel-item, rate and confirm-delivery
 * skipped the ownership check for orders with no user_id, so any tourist could
 * act on them, and they acted on any order type, rides included. They now
 * share orderStatus's rules: the user_id must be the user's (or, for orders
 * placed before user_id existed, the customer e-mail), and only the two food
 * order types are handled. Ownership is checked first, so a refused stranger
 * never learns an order's type.
 */
class FoodOrderActionOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private const ACTIONS = ['cancel', 'cancel-item', 'rate', 'confirm-delivery'];

    private User $tourist;

    private User $stranger;

    private Business $restaurant;

    protected function setUp(): void
    {
        parent::setUp();

        $municipality = Municipality::create([
            'name' => 'Bansud', 'district' => '1st', 'province' => 'Oriental Mindoro', 'latitude' => 12.5, 'longitude' => 121.3,
        ]);
        $category = BusinessCategory::create(['name' => 'Restaurant']);
        $owner = $this->user('owner.actions@example.com', 'business_owner', 'Olive Owner');
        $this->restaurant = Business::create([
            'owner_id' => $owner->id,
            'business_category_id' => $category->id,
            'municipality_id' => $municipality->id,
            'business_name' => 'Action Kitchen',
            'status' => 'approved',
            'force_closed' => false,
            'latitude' => 12.51,
            'longitude' => 121.31,
        ]);
        $this->tourist = $this->user('tina.actions@example.com', 'tourist', 'Tina Tourist');
        $this->stranger = $this->user('olga.actions@example.com', 'tourist', 'Olga Other');
    }

    private function user(string $email, string $role, string $name): User
    {
        return User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'account_status' => 'approved',
        ]);
    }

    /**
     * An order in the state where the action would succeed for its customer
     * if it were a food order. $userId false = the tourist; null = no owner
     * (placed before user_id existed).
     */
    private function orderFor(string $action, int|null|false $userId, ?string $customerEmail, string $type = 'pickup'): Order
    {
        $userId = $userId === false ? $this->tourist->id : $userId;

        if ($type === 'transport') {
            return $this->rideFor($action, $userId, $customerEmail);
        }

        $order = Order::create([
            'order_number' => 'ORD-'.Str::upper(Str::random(8)),
            'business_id' => $this->restaurant->id,
            'user_id' => $userId,
            'customer_name' => 'Tina Tourist',
            'customer_email' => $customerEmail,
            'order_type' => $type,
            'payment_method' => 'cash',
            'payment_status' => 'pending',
            'status' => $action === 'rate' ? 'completed' : 'waiting_restaurant',
            'subtotal' => 300,
            'delivery_fee' => 0,
            'total' => 300,
        ]);
        $offering = Offering::create([
            'business_id' => $this->restaurant->id, 'name' => 'Adobo', 'price' => 150, 'is_available' => true, 'status' => 'available',
        ]);
        OrderItem::create([
            'order_id' => $order->id, 'business_id' => $this->restaurant->id, 'offering_id' => $offering->id,
            'product_name' => 'Adobo', 'quantity' => 2, 'unit_price' => 150, 'subtotal' => 300, 'status' => 'pending',
        ]);

        return $order->fresh();
    }

    /** A ride as TransportationService::createRide stores it: no restaurant, one fare item. */
    private function rideFor(string $action, ?int $userId, ?string $customerEmail): Order
    {
        $order = Order::create([
            'order_number' => 'TRP-'.Str::upper(Str::random(8)),
            'business_id' => null,
            'user_id' => $userId,
            'customer_name' => 'Tina Tourist',
            'customer_email' => $customerEmail,
            'order_type' => 'transport',
            'payment_method' => 'cash',
            'payment_status' => 'pending',
            // A ride starts 'pending' and ends 'completed'.
            'status' => $action === 'rate' ? 'completed' : 'pending',
            'subtotal' => 120,
            'delivery_fee' => 0,
            'discount' => 0,
            'total' => 120,
            'paid_amount' => 0,
        ]);
        $order->items()->create([
            'product_name' => 'Ride: Motorcycle (1 pax)', 'quantity' => 1, 'unit_price' => 120, 'subtotal' => 120,
        ]);

        return $order->fresh();
    }

    private function act(string $action, Order $order, User $as)
    {
        $item = $order->items()->first();
        [$path, $payload] = match ($action) {
            'cancel' => ['cancel', ['reason' => 'changed my mind']],
            'cancel-item' => ['cancel-item', ['item_id' => $item->id, 'quantity' => 1, 'reason' => 'too much']],
            'rate' => ['rate', ['rating' => 1, 'review' => 'review written by someone else']],
            'confirm-delivery' => ['confirm-delivery', []],
        };

        return $this->actingAs($as)->postJson("/api/tourist/food/order/{$order->id}/{$path}", $payload);
    }

    /** Everything the four actions can write. @return array<string, mixed> */
    private function snapshot(Order $order): array
    {
        $fresh = $order->fresh();

        return [
            'status' => $fresh->status,
            'payment_status' => $fresh->payment_status,
            'refund_status' => $fresh->refund_status,
            'refund_amount' => $fresh->refund_amount,
            'refunded_amount' => $fresh->refunded_amount,
            'cancelled_at' => $fresh->cancelled_at,
            'cancellation_reason' => $fresh->cancellation_reason,
            'rating' => $fresh->rating,
            'review' => $fresh->review,
            'items' => $fresh->items()->get(['id', 'cancelled_quantity', 'status'])->toArray(),
            'refunds' => $fresh->refunds()->count(),
            'reviews' => Review::query()->where('order_id', $fresh->id)->count(),
        ];
    }

    /** The action's own rules decide (confirm-delivery is retired and always answers 422). */
    private function assertActionRan(string $action, $response): void
    {
        $this->assertNotContains($response->status(), [403, 404], $response->getContent());
        $action === 'confirm-delivery' ? $response->assertStatus(422) : $response->assertOk();
    }

    // ── Ownership ──────────────────────────────────────────────────────────

    /** @return array<string, array{string, string|null}> */
    public static function actionsOnOrdersOfNobodyHere(): array
    {
        $cases = [];
        foreach (self::ACTIONS as $action) {
            $cases["{$action}, no owner, no customer e-mail"] = [$action, null];
            $cases["{$action}, no owner, another customer's e-mail"] = [$action, 'someone.else@example.com'];
        }

        return $cases;
    }

    #[DataProvider('actionsOnOrdersOfNobodyHere')]
    public function test_an_order_without_an_owner_cannot_be_acted_on(string $action, ?string $customerEmail): void
    {
        $order = $this->orderFor($action, null, $customerEmail);
        $before = $this->snapshot($order);

        $this->act($action, $order, $this->tourist)->assertForbidden();

        $this->assertSame($before, $this->snapshot($order), 'The order changed although the request was refused.');
    }

    /** @return array<string, array{string}> */
    public static function actions(): array
    {
        return array_combine(self::ACTIONS, array_map(fn ($a) => [$a], self::ACTIONS));
    }

    #[DataProvider('actions')]
    public function test_another_users_order_is_still_forbidden(string $action): void
    {
        $order = $this->orderFor($action, false, $this->tourist->email);
        $before = $this->snapshot($order);

        $this->act($action, $order, $this->stranger)->assertForbidden();

        $this->assertSame($before, $this->snapshot($order));
    }

    // ── The customer's own food orders still work ──────────────────────────

    /** @return array<string, array{string, string}> */
    public static function actionsOnFoodTypes(): array
    {
        $cases = [];
        foreach (self::ACTIONS as $action) {
            foreach (['delivery', 'pickup'] as $type) {
                $cases["{$action}, {$type}"] = [$action, $type];
            }
        }

        return $cases;
    }

    #[DataProvider('actionsOnFoodTypes')]
    public function test_the_customer_can_still_act_on_their_own_order_from_before_user_ids(string $action, string $type): void
    {
        // No user_id; the e-mail differs in case and spacing only.
        $order = $this->orderFor($action, null, '  TINA.Actions@Example.com ', $type);

        $this->assertActionRan($action, $this->act($action, $order, $this->tourist));
    }

    #[DataProvider('actionsOnFoodTypes')]
    public function test_the_customer_can_still_act_on_their_own_order(string $action, string $type): void
    {
        $order = $this->orderFor($action, false, $this->tourist->email, $type);

        $this->assertActionRan($action, $this->act($action, $order, $this->tourist));
    }

    // ── Food actions handle food orders only ───────────────────────────────

    /** @return array<string, array{string, string}> */
    public static function actionsOnOtherTypes(): array
    {
        $cases = [];
        foreach (self::ACTIONS as $action) {
            foreach (['transport', 'dine_in', 'DELIVERY', ''] as $type) {
                $cases["{$action}, '{$type}'"] = [$action, $type];
            }
        }

        return $cases;
    }

    #[DataProvider('actionsOnOtherTypes')]
    public function test_the_customers_own_order_of_another_type_is_not_found(string $action, string $type): void
    {
        $order = $this->orderFor($action, false, $this->tourist->email, $type);
        $before = $this->snapshot($order);

        $this->act($action, $order, $this->tourist)
            ->assertNotFound()
            ->assertExactJson(['success' => false, 'message' => 'Order not found.']);

        $this->assertSame($before, $this->snapshot($order), 'The order changed although the request was refused.');
    }

    #[DataProvider('actions')]
    public function test_the_customers_own_ride_from_before_user_ids_is_not_found(string $action): void
    {
        $ride = $this->orderFor($action, null, $this->tourist->email, 'transport');
        $before = $this->snapshot($ride);

        $this->act($action, $ride, $this->tourist)
            ->assertNotFound()
            ->assertExactJson(['success' => false, 'message' => 'Order not found.']);

        $this->assertSame($before, $this->snapshot($ride));
    }

    /** @return array<string, array{string, bool}> */
    public static function actionsOnRidesOfSomeoneElse(): array
    {
        $cases = [];
        foreach (self::ACTIONS as $action) {
            $cases["{$action}, another user's ride"] = [$action, false];
            $cases["{$action}, ride with no owner and no e-mail"] = [$action, true];
        }

        return $cases;
    }

    #[DataProvider('actionsOnRidesOfSomeoneElse')]
    public function test_someone_elses_ride_is_forbidden_exactly_like_their_food_order(string $action, bool $ownerless): void
    {
        // Ownership comes first: the stranger gets the same 403 for a ride as
        // for a food order, so the answer does not reveal the order's type.
        $ride = $ownerless
            ? $this->orderFor($action, null, null, 'transport')
            : $this->orderFor($action, false, $this->tourist->email, 'transport');
        $food = $ownerless
            ? $this->orderFor($action, null, null)
            : $this->orderFor($action, false, $this->tourist->email);
        $before = $this->snapshot($ride);

        $rideResponse = $this->act($action, $ride, $this->stranger)->assertForbidden();
        $foodResponse = $this->act($action, $food, $this->stranger)->assertForbidden();

        // Same answer (the debug trace, on in tests, differs only in line numbers).
        $this->assertSame($foodResponse->json('message'), $rideResponse->json('message'));
        $this->assertStringNotContainsString('transport', $rideResponse->getContent());
        $this->assertStringNotContainsString($ride->order_number, $rideResponse->getContent());
        $this->assertSame($before, $this->snapshot($ride));
    }
}
