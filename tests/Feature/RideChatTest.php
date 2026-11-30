<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Delivery;
use App\Models\Municipality;
use App\Models\Order;
use App\Models\RiderDetail;
use App\Models\User;
use App\Services\RideChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class RideChatTest extends TestCase
{
    use RefreshDatabase;

    private User $tourist;

    private User $rider;

    private Order $ride;

    private Delivery $delivery;

    private int $conversationId;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = $this->user('ride-business@example.com', 'business_owner');
        $municipality = Municipality::create([
            'name' => 'Bansud',
            'district' => '1st',
            'province' => 'Oriental Mindoro',
        ]);
        $business = Business::create([
            'owner_id' => $owner->id,
            'business_category_id' => BusinessCategory::firstOrCreate(['name' => 'Restaurant'])->id,
            'municipality_id' => $municipality->id,
            'business_name' => 'Ride Chat Test Business',
            'status' => 'approved',
            'latitude' => 12.51,
            'longitude' => 121.31,
        ]);

        $this->tourist = $this->user('tourist@example.com', 'tourist', 'Tourist');
        $this->rider = $this->user('rider@example.com', 'rider', 'Rider');
        RiderDetail::create([
            'user_id' => $this->rider->id,
            'rider_status' => 'busy',
            'current_service' => 'transport',
            'vehicle_type' => 'motorcycle',
        ]);

        $this->ride = Order::create([
            'order_number' => 'TRP-'.Str::upper(Str::random(8)),
            'business_id' => $business->id,
            'user_id' => $this->tourist->id,
            'customer_name' => $this->tourist->name,
            'customer_email' => $this->tourist->email,
            'order_type' => 'transport',
            'payment_method' => 'cash',
            'payment_status' => 'pending',
            'status' => 'pending',
            'subtotal' => 150,
            'delivery_fee' => 0,
            'total' => 150,
        ]);

        $this->delivery = Delivery::create([
            'order_id' => $this->ride->id,
            'rider_id' => $this->rider->id,
            'delivery_fee' => 0,
            'distance_km' => 3.5,
            'status' => 'assigned',
            'dispatch_status' => null,
            'pickup_address' => 'Pickup St',
            'pickup_latitude' => 12.51,
            'pickup_longitude' => 121.31,
            'delivery_address' => 'Destination St',
            'delivery_latitude' => 12.60,
            'delivery_longitude' => 121.40,
            'rider_commission' => 60,
        ]);

        $conversation = DB::transaction(
            fn () => app(RideChatService::class)->createForAssignment($this->delivery, $this->rider->id)
        );
        $this->conversationId = $conversation->id;
    }

    public function test_tourist_and_assigned_rider_exchange_text_messages_and_read_receipts(): void
    {
        $base = "/api/tourist/transport/trip/{$this->ride->id}/chat/{$this->conversationId}/messages";

        $firstMessage = $this->as($this->tourist)->postJson($base, ['message' => '  I am at the pickup point.  '])
            ->assertCreated()
            ->assertJsonPath('data.message', 'I am at the pickup point.');

        $this->as($this->rider)->getJson("/api/rider/deliveries/{$this->delivery->id}/ride-chat/messages")
            ->assertOk()
            ->assertJsonPath('data.messages.0.message', 'I am at the pickup point.')
            ->assertJsonPath('data.messages.0.is_mine', false);

        $this->as($this->rider)->postJson("/api/rider/deliveries/{$this->delivery->id}/ride-chat/read")
            ->assertOk()
            ->assertJsonPath('data.read_count', 1);

        $this->as($this->rider)->postJson("/api/rider/deliveries/{$this->delivery->id}/ride-chat/messages", [
            'message' => 'I have arrived.',
        ])->assertCreated();

        $this->as($this->tourist)->getJson($base.'?after_id='.$firstMessage->json('data.id'))
            ->assertOk()
            ->assertJsonPath('data.messages.0.message', 'I have arrived.')
            ->assertJsonPath('data.messages.0.read_at', null);

        $this->as($this->tourist)->postJson($base.'/read')
            ->assertOk()
            ->assertJsonPath('data.read_count', 1);

        $this->as($this->tourist)->postJson($base, ['message' => '   '])->assertUnprocessable();
        $this->as($this->tourist)->postJson($base, ['message' => str_repeat('x', 2001)])->assertUnprocessable();
    }

    public function test_chat_is_unavailable_before_acceptance_and_is_private_to_trip_participants(): void
    {
        $unassigned = $this->anotherDelivery(null, 'waiting');
        $unassignedTrip = $unassigned->order;

        $this->as($this->tourist)->getJson("/api/tourist/transport/trip/{$unassignedTrip->id}/chat")
            ->assertOk()
            ->assertJsonPath('data.current_conversation_id', null)
            ->assertJsonPath('data.conversations', []);

        $stranger = $this->user('stranger@example.com', 'tourist');
        $otherRider = $this->user('other-rider@example.com', 'rider');
        $this->as($stranger)->getJson("/api/tourist/transport/trip/{$this->ride->id}/chat")->assertNotFound();
        $this->as($stranger)->getJson("/api/tourist/transport/trip/{$this->ride->id}/chat/{$this->conversationId}/messages")->assertNotFound();
        $this->as($otherRider)->getJson("/api/rider/deliveries/{$this->delivery->id}/ride-chat")->assertNotFound();
        $this->getJson("/api/tourist/transport/trip/{$this->ride->id}/chat")->assertForbidden();
        $this->as($this->tourist)->getJson("/api/rider/deliveries/{$this->delivery->id}/ride-chat")->assertForbidden();

        $foodOrder = $this->ride->replicate();
        $foodOrder->order_number = 'ORD-'.Str::upper(Str::random(8));
        $foodOrder->order_type = 'delivery';
        $foodOrder->save();
        $foodDelivery = Delivery::create([
            'order_id' => $foodOrder->id,
            'rider_id' => $this->rider->id,
            'delivery_fee' => 0,
            'distance_km' => 3.5,
            'status' => 'assigned',
            'pickup_address' => 'Pickup St',
            'pickup_latitude' => 12.51,
            'pickup_longitude' => 121.31,
            'delivery_address' => 'Destination St',
            'delivery_latitude' => 12.60,
            'delivery_longitude' => 121.40,
            'rider_commission' => 60,
        ]);
        $this->as($this->tourist)->getJson("/api/tourist/transport/trip/{$foodOrder->id}/chat")->assertNotFound();
        $this->as($this->rider)->getJson("/api/rider/deliveries/{$foodDelivery->id}/ride-chat")->assertNotFound();
    }

    public function test_chat_stays_writable_at_dropoff_and_cod_delivery_until_terminal_completion(): void
    {
        $path = "/api/tourist/transport/trip/{$this->ride->id}/chat/{$this->conversationId}/messages";

        $this->delivery->update(['status' => 'arrived_destination']);
        $this->as($this->tourist)->postJson($path, ['message' => 'I am at the destination.'])->assertCreated();

        $this->delivery->update(['status' => 'delivered']);
        $this->as($this->tourist)->postJson($path, ['message' => 'Cash has been paid.'])->assertCreated();

        $this->ride->update(['status' => 'completed']);
        $this->delivery->update(['status' => 'completed']);

        $this->as($this->tourist)->getJson($path)
            ->assertOk()
            ->assertJsonPath('data.read_only', true);
        $this->as($this->tourist)->postJson($path, ['message' => 'After completion'])->assertStatus(409);
    }

    public function test_each_assignment_has_a_private_conversation_and_old_rider_loses_access(): void
    {
        $oldConversationId = $this->conversationId;
        $replacement = $this->user('replacement-rider@example.com', 'rider', 'Replacement Rider');
        RiderDetail::create([
            'user_id' => $replacement->id,
            'rider_status' => 'busy',
            'current_service' => 'transport',
            'vehicle_type' => 'motorcycle',
        ]);

        $this->delivery->update(['rider_id' => $replacement->id, 'status' => 'assigned']);
        $newConversation = DB::transaction(
            fn () => app(RideChatService::class)->createForAssignment($this->delivery->fresh(), $replacement->id)
        );

        $this->assertSame(2, $newConversation->assignment_generation);
        $this->assertNotSame($oldConversationId, $newConversation->id);

        $touristChat = $this->as($this->tourist)->getJson("/api/tourist/transport/trip/{$this->ride->id}/chat")
            ->assertOk();
        $this->assertCount(2, $touristChat->json('data.conversations'));
        $touristChat->assertJsonPath('data.current_conversation_id', $newConversation->id);

        $this->as($this->rider)->getJson("/api/rider/deliveries/{$this->delivery->id}/ride-chat")->assertNotFound();
        $this->as($replacement)->getJson("/api/rider/deliveries/{$this->delivery->id}/ride-chat")
            ->assertOk()
            ->assertJsonPath('data.conversation.id', $newConversation->id);

        $this->as($this->tourist)->getJson("/api/tourist/transport/trip/{$this->ride->id}/chat/{$oldConversationId}/messages")
            ->assertOk()
            ->assertJsonPath('data.read_only', true);
        $this->as($this->tourist)->postJson(
            "/api/tourist/transport/trip/{$this->ride->id}/chat/{$oldConversationId}/messages",
            ['message' => 'This previous assignment is closed.']
        )->assertStatus(409);
    }

    private function anotherDelivery(?int $riderId, string $status): Delivery
    {
        $order = $this->ride->replicate();
        $order->order_number = 'TRP-'.Str::upper(Str::random(8));
        $order->status = 'pending';
        $order->save();

        return Delivery::create([
            'order_id' => $order->id,
            'rider_id' => $riderId,
            'delivery_fee' => 0,
            'distance_km' => 3.5,
            'status' => $status,
            'pickup_address' => 'Pickup St',
            'pickup_latitude' => 12.51,
            'pickup_longitude' => 121.31,
            'delivery_address' => 'Destination St',
            'delivery_latitude' => 12.60,
            'delivery_longitude' => 121.40,
            'rider_commission' => 60,
        ]);
    }

    private function user(string $email, string $role, ?string $name = null): User
    {
        return User::create([
            'name' => $name ?? Str::before($email, '@'),
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'account_status' => 'approved',
        ]);
    }

    private function as(User $user)
    {
        return $this->actingAs($user, 'sanctum');
    }
}
