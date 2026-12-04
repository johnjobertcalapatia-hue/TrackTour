<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Municipality;
use App\Models\PaymentWebhookEvent;
use App\Models\ResortOffering;
use App\Models\User;
use App\Services\PaymongoService;
use App\Support\OnlinePayments;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * PAYMENTS_ONLINE_ENABLED=false (2026-12-04, PayMongo account deactivated):
 * every checkout is cash / pay-on-arrival only, no request reaches PayMongo,
 * the webhook processes nothing, and the app is told to offer cash only.
 */
class OnlinePaymentsSwitchTest extends TestCase
{
    use RefreshDatabase;

    private User $tourist;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.paymongo.enabled' => true, 'services.paymongo.secret_key' => 'sk_test_switch', 'services.paymongo.webhook_secret' => 'whsk_switch']);
        Http::fake();
        $this->tourist = User::create(['email' => 'tourist@switch.test', 'name' => 'Tourist', 'password' => Hash::make('x'), 'role' => 'tourist', 'account_status' => 'approved', 'email_verified_at' => now()]);
    }

    private function off(): void
    {
        config(['services.paymongo.enabled' => false]);
    }

    public function test_options_endpoint_reports_the_switch(): void
    {
        $this->getJson('/api/payments/options')->assertOk()->assertJsonPath('data.online_enabled', true);
        $this->off();
        $this->getJson('/api/payments/options')->assertOk()->assertJsonPath('data.online_enabled', false);
    }

    /** @return array<string, array{string, string}> */
    public static function checkouts(): array
    {
        return [
            'food order' => ['/api/tourist/food/order', 'gcash'],
            'food order, card' => ['/api/tourist/food/order', 'card'],
            'group food order' => ['/api/tourist/food/group-order', 'gcash'],
            'ride' => ['/api/tourist/transport/book', 'gcash'],
        ];
    }

    #[DataProvider('checkouts')]
    public function test_online_choice_is_refused_while_switched_off(string $url, string $method): void
    {
        $this->off();
        $this->actingAs($this->tourist, 'sanctum')->postJson($url, ['payment_method' => $method])
            ->assertStatus(422)
            ->assertJsonPath('errors.payment_method.0', OnlinePayments::UNAVAILABLE);
    }

    #[DataProvider('checkouts')]
    public function test_cash_and_online_still_pass_the_payment_rule_when_allowed(string $url, string $method): void
    {
        $this->actingAs($this->tourist, 'sanctum')->postJson($url, ['payment_method' => $method])
            ->assertStatus(422)->assertJsonMissingPath('errors.payment_method');
        $this->off();
        $this->actingAs($this->tourist, 'sanctum')->postJson($url, ['payment_method' => 'cash'])
            ->assertStatus(422)->assertJsonMissingPath('errors.payment_method');
    }

    public function test_reservation_online_refused_but_pay_at_hotel_works_while_switched_off(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'Asia/Manila'));
        $this->off();
        $owner = User::create(['email' => 'owner@switch.test', 'name' => 'Owner', 'password' => Hash::make('x'), 'role' => 'business_owner', 'account_status' => 'approved']);
        $hotel = Business::create([
            'owner_id' => $owner->id, 'business_category_id' => BusinessCategory::firstOrCreate(['name' => 'Hotel'])->id,
            'municipality_id' => Municipality::firstOrCreate(['name' => 'Bansud'], ['district' => '2', 'province' => 'Oriental Mindoro'])->id,
            'business_name' => 'Switch Hotel', 'status' => 'approved',
        ]);
        $room = ResortOffering::create([
            'business_id' => $hotel->id, 'category' => 'room', 'name' => 'Deluxe', 'booking_mode' => 'overnight', 'pricing_basis' => 'per_night',
            'price' => 2000, 'inventory_mode' => 'units', 'inventory_quantity' => 3, 'max_guests' => 4, 'min_quantity' => 1,
            'is_published' => true, 'bookable_independently' => true,
        ]);
        $this->actingAs($owner, 'sanctum')->postJson("/api/business-owner/businesses/{$hotel->id}/hotel-rooms", [
            'resort_offering_id' => $room->id, 'identifiers' => ['101', '102', '103'],
        ])->assertCreated();
        $body = fn (array $extra) => [
            'check_in' => '2026-12-10', 'check_out' => '2026-12-11', 'guests' => 2, 'lines' => [['offering_id' => $room->id, 'quantity' => 1, 'guests' => 2]],
            'customer_name' => 'Ana', 'customer_phone' => '09171234567',
        ] + $extra;

        $this->actingAs($this->tourist, 'sanctum')->postJson("/api/tourist/resorts/{$hotel->id}/reservations", $body(['payment_option' => 'gcash', 'client_reference' => 'sw-1']))
            ->assertStatus(422)->assertJsonPath('errors.payment_option.0', OnlinePayments::UNAVAILABLE_RESERVATION);
        $this->assertSame(0, Booking::count());

        $id = $this->actingAs($this->tourist, 'sanctum')->postJson("/api/tourist/resorts/{$hotel->id}/reservations", $body(['payment_option' => 'pay_at_resort', 'client_reference' => 'sw-2']))
            ->assertCreated()->json('data.id');
        $this->assertNotSame('paid', Booking::findOrFail($id)->payment_status);
        Http::assertNothingSent();
    }

    public function test_no_payment_session_while_switched_off(): void
    {
        $this->off();
        $this->actingAs($this->tourist, 'sanctum')->postJson('/api/payments/create-intent', ['payable_type' => 'order', 'payable_id' => 1, 'method' => 'gcash'])
            ->assertStatus(503)->assertJsonPath('message', OnlinePayments::UNAVAILABLE);
        Http::assertNothingSent();
    }

    public function test_webhook_processes_nothing_while_switched_off(): void
    {
        $this->off();
        $payload = json_encode(['data' => ['id' => 'evt_switch', 'attributes' => ['type' => 'checkout_session.payment.paid', 'data' => ['id' => 'cs_x']]]]);
        $this->call('POST', '/api/payments/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_PAYMONGO_SIGNATURE' => 't=1,te=x,li='], $payload)
            ->assertStatus(503)->assertJsonPath('status', 'online_payments_disabled');
        $this->assertSame(0, PaymentWebhookEvent::count());
    }

    public function test_paymongo_service_sends_nothing_while_switched_off(): void
    {
        $this->off();
        $svc = new PaymongoService;
        $this->assertFalse($svc->isConfigured());
        $this->assertNull($svc->retrievePaymentIntent('pi_x'));
        $this->assertNull($svc->retrievePayment('pay_x'));
        $this->assertNull($svc->retrieveRefund('ref_x'));
        $this->assertNull($svc->fetchPayments());
        $this->assertNull($svc->createCheckoutSession(['amount' => 100, 'description' => 'x', 'reference_number' => 'r', 'success_url' => 'u', 'cancel_url' => 'u', 'payment_method_types' => ['gcash'], 'metadata' => []]));
        $this->assertSame(PaymongoService::REFUND_REJECTED, $svc->createRefundOutcome('pay_x', 100, 'test')['outcome']);
        $this->artisan('payments:reconcile-refunds')->assertExitCode(0);
        Http::assertNothingSent();
    }

    public function test_service_is_configured_when_switched_on(): void
    {
        $this->assertTrue((new PaymongoService)->isConfigured());
    }
}
