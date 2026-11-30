<?php

namespace Tests\Feature;

use App\Models\Barangay;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Delivery;
use App\Models\Municipality;
use App\Models\Notification;
use App\Models\Order;
use App\Models\RiderDetail;
use App\Models\RiderEarning;
use App\Models\SosAlert;
use App\Models\User;
use App\Services\OfficeAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\MakesVerifiedEarnings;
use Tests\TestCase;

/**
 * Municipal office plan, Stage 5 follow-up: Tourism Office inbox alerts for work
 * waiting for an office — a cashout to review (and, after a town approves it,
 * to pay), a business or rider application, and Bansud stepping in on a town's
 * SOS. Each alert goes to the office that handles the town; Bansud covers
 * Bansud and towns without an active office account.
 */
class OfficeAlertsTest extends TestCase
{
    use MakesVerifiedEarnings;
    use RefreshDatabase;

    private Municipality $bansud;
    private Municipality $gloria;
    private Municipality $pinamalayan; // no office account
    private User $bansudAdmin;
    private User $gloriaOffice;
    private User $pinamalayanPending; // not approved: not the town's office
    private Business $gloriaCafe;
    private int $minutesAgo = 100;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Storage::fake('local');
        Storage::fake('public');
        $this->bansud = Municipality::create(['name' => 'Bansud', 'district' => '2nd', 'province' => 'Oriental Mindoro']);
        $this->gloria = Municipality::create(['name' => 'Gloria', 'district' => '2nd', 'province' => 'Oriental Mindoro']);
        $this->pinamalayan = Municipality::create(['name' => 'Pinamalayan', 'district' => '2nd', 'province' => 'Oriental Mindoro']);
        $this->bansudAdmin = $this->user('bansud_tourism_office', $this->bansud, 'Bansud Admin', 'Bansud-pass1');
        $this->gloriaOffice = $this->user('tourism_office', $this->gloria, 'Gloria Officer', 'Gloria-pass1');
        $this->pinamalayanPending = $this->user('tourism_office', $this->pinamalayan, 'Pinamalayan Officer', 'x', 'pending_review');
        $owner = $this->user('business_owner', $this->gloria, 'Owner');
        $this->gloriaCafe = Business::create([
            'owner_id' => $owner->id, 'business_category_id' => BusinessCategory::create(['name' => 'Restaurant'])->id,
            'municipality_id' => $this->gloria->id, 'business_name' => 'Aelia Cafe', 'status' => 'approved',
        ]);
    }

    private function user(string $role, Municipality $m, string $name, string $password = 'x', string $status = 'approved'): User
    {
        return User::create([
            'name' => $name, 'email' => Str::lower($role.'.'.Str::random(8)).'@alerts.test', 'password' => Hash::make($password),
            'role' => $role, 'account_status' => $status, 'municipality_id' => $m->id,
        ]);
    }

    /** @return list<array{title: string, message: string, data: array}> */
    private function inbox(User $user, ?string $type = null): array
    {
        return Notification::where('user_id', $user->id)
            ->when($type, fn ($q) => $q->where('type', $type))
            ->orderBy('id')->get()
            ->map(fn ($n) => ['title' => $n->title, 'message' => $n->message, 'data' => $n->data ?? []])->all();
    }

    private function cashoutFor(User $rider): int
    {
        $order = Order::create([
            'order_number' => 'TT-'.Str::upper(Str::random(6)), 'business_id' => $this->gloriaCafe->id,
            'customer_name' => 'Ana', 'customer_email' => 'ana@example.com', 'order_type' => 'delivery',
            'payment_method' => 'gcash', 'payment_status' => 'pending', 'status' => 'completed',
            'subtotal' => 300, 'delivery_fee' => 60, 'rider_tip' => 0, 'system_fee' => 0, 'rider_financed_amount' => 300, 'total' => 360,
        ]);
        $this->verifyEarningSource($order, $rider->id);
        RiderEarning::create([
            'rider_id' => $rider->id, 'order_id' => $order->id, 'delivery_fee' => 60, 'rider_tip' => 0,
            'total_earning' => 80, 'status' => 'earned', 'earned_at' => now()->subMinutes($this->minutesAgo--),
        ]);

        return $this->actingAs($rider, 'sanctum')->postJson('/api/rider/payouts/request', [
            'gcash_number' => '09171234567', 'account_name' => $rider->name,
        ])->assertSuccessful()->json('data.id');
    }

    public function test_a_town_riders_cashout_goes_to_the_town_and_its_approval_to_bansud_for_payment(): void
    {
        $rider = $this->user('rider', $this->gloria, 'Gloria Rider');
        $id = $this->cashoutFor($rider);

        $review = $this->inbox($this->gloriaOffice, OfficeAlertService::TYPE_CASHOUT_REVIEW);
        $this->assertCount(1, $review);
        $this->assertSame('Cashout to review', $review[0]['title']);
        $this->assertStringContainsString('Gloria Rider asked to cash out ₱80.00', $review[0]['message']);
        $this->assertSame($id, $review[0]['data']['payout_id']);
        $this->assertSame([], $this->inbox($this->bansudAdmin), 'Bansud is not asked to review a town cashout');

        $this->actingAs($this->gloriaOffice, 'sanctum')
            ->postJson("/api/municipal/payouts/{$id}/approve", ['password' => 'Gloria-pass1'])->assertOk();

        $payment = $this->inbox($this->bansudAdmin, OfficeAlertService::TYPE_CASHOUT_PAYMENT);
        $this->assertCount(1, $payment);
        $this->assertSame('Cashout ready to pay', $payment[0]['title']);
        $this->assertStringStartsWith('The Gloria Tourism Office approved PYT-', $payment[0]['message']);
        $this->assertStringContainsString('Send ₱80.00 to Gloria Rider by GCash.', $payment[0]['message']);
        $this->assertSame($id, $payment[0]['data']['payout_id']);
    }

    public function test_bansud_reviews_its_own_riders_and_towns_without_an_office_and_is_not_told_about_its_own_approval(): void
    {
        $bansudRider = $this->user('rider', $this->bansud, 'Bansud Rider');
        $id = $this->cashoutFor($bansudRider);
        $this->cashoutFor($this->user('rider', $this->pinamalayan, 'Pinamalayan Rider'));

        $review = $this->inbox($this->bansudAdmin, OfficeAlertService::TYPE_CASHOUT_REVIEW);
        $this->assertCount(2, $review);
        $this->assertStringContainsString('Bansud Rider', $review[0]['message']);
        $this->assertStringContainsString('Pinamalayan Rider', $review[1]['message']);
        $this->assertSame([], $this->inbox($this->gloriaOffice));
        $this->assertSame([], $this->inbox($this->pinamalayanPending), 'an unapproved account is not the town office');

        $this->actingAs($this->bansudAdmin, 'sanctum')
            ->postJson("/api/admin/payouts/{$id}/approve", ['password' => 'Bansud-pass1'])->assertOk();
        $this->assertSame([], $this->inbox($this->bansudAdmin, OfficeAlertService::TYPE_CASHOUT_PAYMENT));
    }

    public function test_a_municipal_account_assigned_to_bansud_gets_bansuds_alerts_and_no_other_towns(): void
    {
        // A `tourism_office` account for Bansud: its /municipal portal shows Bansud's items.
        $bansudTown = $this->user('tourism_office', $this->bansud, 'Bansud Town Officer', 'BansudTown-pass1');

        $bansudId = $this->cashoutFor($this->user('rider', $this->bansud, 'Bansud Rider'));
        $this->cashoutFor($this->user('rider', $this->gloria, 'Gloria Rider'));
        $this->cashoutFor($this->user('rider', $this->pinamalayan, 'Pinamalayan Rider'));
        $this->gloriaCafe->update(['municipality_id' => $this->bansud->id]);
        $this->actingAs($this->gloriaCafe->owner, 'sanctum')
            ->putJson("/api/business-owner/businesses/{$this->gloriaCafe->id}", ['business_name' => 'Aelia Café'])->assertOk();

        // Both Bansud account types get Bansud's cashout and business; nobody else's.
        foreach ([$bansudTown, $this->bansudAdmin] as $officer) {
            $review = $this->inbox($officer, OfficeAlertService::TYPE_CASHOUT_REVIEW);
            $this->assertSame($bansudId, $review[0]['data']['payout_id']);
            $this->assertCount(1, $this->inbox($officer, OfficeAlertService::TYPE_BUSINESS_APPLICATION));
        }
        $this->assertCount(1, $this->inbox($bansudTown, OfficeAlertService::TYPE_CASHOUT_REVIEW), 'not Gloria\'s, not Pinamalayan\'s');
        $this->assertCount(2, $this->inbox($this->bansudAdmin, OfficeAlertService::TYPE_CASHOUT_REVIEW), 'Bansud also covers Pinamalayan (no office)');
        $this->assertCount(1, $this->inbox($this->gloriaOffice), 'Gloria gets only its own rider\'s cashout');
        $this->assertStringContainsString('Gloria Rider', $this->inbox($this->gloriaOffice)[0]['message']);
        $this->assertSame([], $this->inbox($this->pinamalayanPending));

        // It reads the alert in its own inbox, and its approval goes to Bansud for payment.
        $this->actingAs($bansudTown, 'sanctum')->getJson('/api/municipal/notifications')->assertOk()
            ->assertJsonFragment(['payout_id' => $bansudId]);
        $this->actingAs($bansudTown, 'sanctum')
            ->postJson("/api/municipal/payouts/{$bansudId}/approve", ['password' => 'BansudTown-pass1'])->assertOk();
        $this->assertCount(1, $this->inbox($this->bansudAdmin, OfficeAlertService::TYPE_CASHOUT_PAYMENT));
        $this->assertSame([], $this->inbox($bansudTown, OfficeAlertService::TYPE_CASHOUT_PAYMENT), 'only Bansud pays');
    }

    public function test_a_refused_cashout_request_sends_no_alert(): void
    {
        $rider = $this->user('rider', $this->gloria, 'Gloria Rider');
        $this->actingAs($rider, 'sanctum')->postJson('/api/rider/payouts/request', [
            'gcash_number' => '09171234567', 'account_name' => $rider->name,
        ])->assertStatus(409);

        $this->assertSame([], $this->inbox($this->gloriaOffice));
    }

    public function test_a_business_application_alerts_its_town_office_once_per_business(): void
    {
        $owner = $this->user('business_owner', $this->gloria, 'New Owner');
        $barangay = Barangay::create(['municipality_id' => $this->gloria->id, 'name' => 'Poblacion']);
        $id = $this->actingAs($owner, 'sanctum')->postJson('/api/business-owner/businesses', [
            'business_name' => 'Gloria Falls', 'business_description' => 'A waterfall.',
            'business_category_id' => BusinessCategory::firstOrCreate(['name' => 'Tourist Attraction'])->id,
            'municipality_id' => $this->gloria->id, 'barangay_id' => $barangay->id,
            'address' => 'Poblacion, Gloria', 'contact_number' => '09506777112', 'email' => 'falls@example.com',
            'latitude' => 12.97, 'longitude' => 121.47, 'business_days' => ['monday'],
            'legal_entity_type' => 'Sole Proprietorship', 'tin' => '123-456-789', 'year_established' => 2020,
        ])->assertCreated()->json('data.id');

        $alerts = $this->inbox($this->gloriaOffice, OfficeAlertService::TYPE_BUSINESS_APPLICATION);
        $this->assertCount(1, $alerts);
        $this->assertSame('New business application', $alerts[0]['title']);
        $this->assertSame('Gloria Falls registered in Gloria. Review it once its documents are in.', $alerts[0]['message']);
        $this->assertSame($id, $alerts[0]['data']['business_id']);

        // Submitting while that alert is unread updates it (one per business).
        $this->postJson("/api/business-owner/businesses/{$id}/verification/submit")->assertOk();
        $alerts = $this->inbox($this->gloriaOffice, OfficeAlertService::TYPE_BUSINESS_APPLICATION);
        $this->assertCount(1, $alerts);
        $this->assertSame('Business application to review', $alerts[0]['title']);
        $this->assertSame('Gloria Falls in Gloria submitted its application for review.', $alerts[0]['message']);
        $this->assertSame([], $this->inbox($this->bansudAdmin), 'Bansud is not asked to review a town business');
    }

    public function test_changes_to_an_approved_business_alert_the_office_again(): void
    {
        $this->actingAs($this->gloriaCafe->owner, 'sanctum')
            ->putJson("/api/business-owner/businesses/{$this->gloriaCafe->id}", ['business_name' => 'Aelia Café'])->assertOk();

        $this->assertSame('pending', $this->gloriaCafe->fresh()->status);
        $alerts = $this->inbox($this->gloriaOffice, OfficeAlertService::TYPE_BUSINESS_APPLICATION);
        $this->assertCount(1, $alerts);
        $this->assertSame('Business changes to review', $alerts[0]['title']);
        $this->assertSame('Aelia Café in Gloria changed its details and needs re-approval.', $alerts[0]['message']);
    }

    public function test_a_rider_application_alerts_the_riders_office(): void
    {
        $gloriaApplicant = $this->user('rider', $this->gloria, 'Gloria Applicant', 'x', 'pending_review');
        $bansudApplicant = $this->user('rider', $this->bansud, 'Bansud Applicant', 'x', 'pending_review');
        foreach ([$gloriaApplicant, $bansudApplicant] as $rider) {
            $this->actingAs($rider, 'sanctum')->post('/api/rider/onboarding/application', [
                'requested_services' => ['food'], 'vehicle_type' => 'motorcycle',
                // Two applicants, two vehicles: a duplicate plate is refused (Phase A, R6).
                'vehicle_plate_number' => $rider->is($gloriaApplicant) ? 'abc 1234' : 'abd 1234',
                'vehicle_make' => 'Honda', 'vehicle_model' => 'Click 125', 'vehicle_year' => 2022, 'vehicle_color' => 'Red',
                'vehicle_fuel_type' => 'gasoline', 'vehicle_engine_cc' => 125,
                'vehicle_registration_status' => 'registered', 'vehicle_registration_expiry' => now()->addYear()->toDateString(),
                'vehicle_photo' => UploadedFile::fake()->image('vehicle.jpg'),
                'license_number' => 'N01-23-456789', 'license_expiry' => now()->addYear()->toDateString(),
                'drivers_license_front' => UploadedFile::fake()->image('front.jpg'),
                'drivers_license_back' => UploadedFile::fake()->image('back.jpg'),
                'or_cr_image' => UploadedFile::fake()->image('orcr.jpg'),
            ], ['Accept' => 'application/json'])->assertOk();
        }

        $gloria = $this->inbox($this->gloriaOffice, OfficeAlertService::TYPE_RIDER_APPLICATION);
        $this->assertCount(1, $gloria);
        $this->assertSame('Rider application to review', $gloria[0]['title']);
        $this->assertMatchesRegularExpression('/^Gloria Applicant \(TT-RIDER-\d{4}-\d{5}\) sent rider requirements for review\.$/', $gloria[0]['message']);
        $this->assertSame($gloriaApplicant->id, $gloria[0]['data']['rider_id']);

        $bansud = $this->inbox($this->bansudAdmin, OfficeAlertService::TYPE_RIDER_APPLICATION);
        $this->assertCount(1, $bansud);
        $this->assertStringStartsWith('Bansud Applicant', $bansud[0]['message']);
    }

    public function test_the_town_is_told_when_bansud_steps_in_on_its_sos_and_not_otherwise(): void
    {
        $gloriaAlert = $this->sos($this->gloria);
        $bansudAlert = $this->sos($this->bansud);

        // The town handling its own SOS: nobody is told.
        $this->actingAs($this->gloriaOffice, 'sanctum')->postJson("/api/municipal/live/sos/{$gloriaAlert->id}/acknowledge")->assertOk();
        $this->assertSame([], $this->inbox($this->gloriaOffice));

        // Bansud sends help on the town's SOS, then resolves it: one alert, updated.
        $this->actingAs($this->bansudAdmin, 'sanctum');
        $this->postJson("/api/admin/live/sos/{$gloriaAlert->id}/respond", ['responder' => 'PNP Gloria'])->assertOk();
        $alerts = $this->inbox($this->gloriaOffice, OfficeAlertService::TYPE_SOS_BANSUD);
        $this->assertCount(1, $alerts);
        $this->assertSame('Bansud Tourism Office stepped in on an SOS', $alerts[0]['title']);
        $this->assertSame("The Bansud Tourism Office sent help for {$gloriaAlert->reference} in Gloria.", $alerts[0]['message']);

        $this->postJson("/api/admin/live/sos/{$gloriaAlert->id}/resolve", ['outcome' => 'handled', 'note' => 'Rider safe.'])->assertOk();
        $alerts = $this->inbox($this->gloriaOffice, OfficeAlertService::TYPE_SOS_BANSUD);
        $this->assertCount(1, $alerts);
        $this->assertSame("The Bansud Tourism Office resolved {$gloriaAlert->reference} in Gloria.", $alerts[0]['message']);

        // Bansud's own SOS: no town to tell.
        $this->postJson("/api/admin/live/sos/{$bansudAlert->id}/acknowledge")->assertOk();
        $this->assertSame(1, Notification::where('type', OfficeAlertService::TYPE_SOS_BANSUD)->count());
    }

    public function test_the_alert_shows_in_the_town_inbox_with_its_record(): void
    {
        $id = $this->cashoutFor($this->user('rider', $this->gloria, 'Gloria Rider'));

        $this->actingAs($this->gloriaOffice, 'sanctum')->getJson('/api/municipal/notifications')->assertOk()
            ->assertJsonPath('data.0.type', OfficeAlertService::TYPE_CASHOUT_REVIEW)
            ->assertJsonPath('data.0.title', 'Cashout to review')
            ->assertJsonPath('data.0.data.payout_id', $id);
    }

    public function test_an_office_counts_its_unread_alerts_and_marks_one_read_without_touching_the_others(): void
    {
        $first = $this->cashoutFor($this->user('rider', $this->gloria, 'Gloria Rider One'));
        $this->cashoutFor($this->user('rider', $this->gloria, 'Gloria Rider Two'));
        $this->cashoutFor($this->user('rider', $this->bansud, 'Bansud Rider'));
        $gloriaIds = Notification::where('user_id', $this->gloriaOffice->id)->orderBy('id')->pluck('id')->all();
        $bansudId = Notification::where('user_id', $this->bansudAdmin->id)->value('id');
        $this->assertCount(2, $gloriaIds);

        $this->actingAs($this->gloriaOffice, 'sanctum');
        $this->getJson('/api/municipal/notifications/unread-count')->assertOk()->assertJsonPath('data.count', 2);
        $this->actingAs($this->bansudAdmin, 'sanctum')->getJson('/api/admin/notifications/unread-count')->assertOk()->assertJsonPath('data.count', 1);

        // One read: only that one changes.
        $this->actingAs($this->gloriaOffice, 'sanctum')->postJson("/api/municipal/notifications/{$gloriaIds[0]}/read")->assertOk()
            ->assertJsonPath('data.id', $gloriaIds[0]);
        $this->assertNotNull(Notification::find($gloriaIds[0])->read_at);
        $this->assertNull(Notification::find($gloriaIds[1])->read_at);
        $this->getJson('/api/municipal/notifications/unread-count')->assertJsonPath('data.count', 1);
        // Again: still read, still one unread.
        $this->postJson("/api/municipal/notifications/{$gloriaIds[0]}/read")->assertOk();
        $this->getJson('/api/municipal/notifications/unread-count')->assertJsonPath('data.count', 1);

        // Another office's notification: not found, and left unread.
        $this->postJson("/api/municipal/notifications/{$bansudId}/read")->assertNotFound();
        $this->assertNull(Notification::find($bansudId)->read_at);
        $this->actingAs($this->bansudAdmin, 'sanctum')->postJson("/api/admin/notifications/{$gloriaIds[1]}/read")->assertNotFound();
        $this->assertNull(Notification::find($gloriaIds[1])->read_at);

        // Bansud marks its own on /admin.
        $this->postJson("/api/admin/notifications/{$bansudId}/read")->assertOk();
        $this->getJson('/api/admin/notifications/unread-count')->assertJsonPath('data.count', 0);
        $this->assertSame($first, Notification::find($gloriaIds[0])->data['payout_id'], 'the link data is untouched');
    }

    public function test_a_read_alert_is_not_updated_again_but_a_new_one_starts(): void
    {
        $owner = $this->user('business_owner', $this->gloria, 'New Owner');
        $barangay = Barangay::create(['municipality_id' => $this->gloria->id, 'name' => 'Poblacion']);
        $id = $this->actingAs($owner, 'sanctum')->postJson('/api/business-owner/businesses', [
            'business_name' => 'Gloria Falls', 'business_description' => 'A waterfall.',
            'business_category_id' => BusinessCategory::firstOrCreate(['name' => 'Tourist Attraction'])->id,
            'municipality_id' => $this->gloria->id, 'barangay_id' => $barangay->id,
            'address' => 'Poblacion, Gloria', 'contact_number' => '09506777112', 'email' => 'falls@example.com',
            'latitude' => 12.97, 'longitude' => 121.47, 'business_days' => ['monday'],
            'legal_entity_type' => 'Sole Proprietorship', 'tin' => '123-456-789', 'year_established' => 2020,
        ])->assertCreated()->json('data.id');
        $readId = Notification::where('user_id', $this->gloriaOffice->id)->sole()->id;
        $this->actingAs($this->gloriaOffice, 'sanctum')->postJson("/api/municipal/notifications/{$readId}/read")->assertOk();

        $this->actingAs($owner, 'sanctum')->postJson("/api/business-owner/businesses/{$id}/verification/submit")->assertOk();

        $alerts = Notification::where('user_id', $this->gloriaOffice->id)->orderBy('id')->get();
        $this->assertCount(2, $alerts);
        $this->assertSame('New business application', $alerts[0]->title, 'the read alert keeps its text');
        $this->assertSame('Business application to review', $alerts[1]->title);
        $this->assertNull($alerts[1]->read_at);
    }

    private function sos(Municipality $town): SosAlert
    {
        $rider = $this->user('rider', $town, "{$town->name} Rider");
        RiderDetail::create(['user_id' => $rider->id, 'rider_status' => 'busy', 'current_service' => 'transport']);
        $order = Order::create(['order_number' => 'TT-'.Str::random(6), 'customer_name' => 'Ana', 'order_type' => 'transport', 'total' => 200, 'subtotal' => 200]);
        $delivery = Delivery::create(['order_id' => $order->id, 'status' => 'in_transit', 'rider_id' => $rider->id, 'pickup_address' => 'x', 'delivery_address' => 'y']);
        $this->actingAs($rider, 'sanctum')->postJson("/api/rider/deliveries/{$delivery->id}/sos", [])->assertCreated();

        return SosAlert::where('delivery_id', $delivery->id)->sole();
    }
}
