<?php

namespace Tests\Feature;

use App\Models\Municipality;
use App\Models\RiderApprovalRecord;
use App\Models\RiderDetail;
use App\Models\User;
use App\Support\RiderVehicleRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Rider onboarding Phase A (docs/rider-onboarding-vehicle-audit.md, decisions
 * R1–R6, R9, R10): vehicle and bicycle details, eligibility, plate handling,
 * MV File Number, duplicate plates and the office override, separate OR/CR,
 * the vehicle photo, and what the Tourism Office sees.
 */
class RiderVehicleOnboardingTest extends TestCase
{
    use RefreshDatabase;

    private Municipality $gloria;

    private User $office;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::create(2026, 11, 18, 10, 0, 0, 'Asia/Manila'));
        $this->gloria = Municipality::create(['name' => 'Gloria', 'district' => 'District 2', 'province' => 'Oriental Mindoro']);
        $this->office = $this->user(User::ROLE_TOURISM_OFFICE, $this->gloria, User::ACCOUNT_STATUS_APPROVED);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------ fixtures

    private function user(string $role, ?Municipality $m, string $status): User
    {
        return User::create([
            'name' => ucfirst($role).' '.Str::random(4), 'email' => Str::lower($role.'.'.Str::random(10)).'@example.com',
            'password' => 'Password123!', 'role' => $role, 'account_status' => $status, 'municipality_id' => $m?->id,
        ]);
    }

    private function applicant(): User
    {
        return $this->user(User::ROLE_RIDER, $this->gloria, User::ACCOUNT_STATUS_PENDING);
    }

    /** A complete motorized application (motorcycle by default). */
    private function motorized(array $over = []): array
    {
        return array_merge([
            'requested_services' => ['food', 'transport'], 'vehicle_type' => 'motorcycle',
            'vehicle_make' => 'Honda', 'vehicle_model' => 'Click 125', 'vehicle_year' => 2022, 'vehicle_color' => 'Red',
            'vehicle_fuel_type' => 'gasoline', 'vehicle_engine_cc' => 125, 'vehicle_chassis_number' => 'mh1jfz123ab456789',
            'vehicle_registration_status' => 'registered', 'vehicle_registration_expiry' => '2027-06-30',
            'vehicle_plate_number' => '123 aaa',
            'license_number' => 'N01-23-456789', 'license_expiry' => '2028-01-01',
            'drivers_license_front' => UploadedFile::fake()->image('front.jpg'),
            'drivers_license_back' => UploadedFile::fake()->image('back.jpg'),
            'or_image' => UploadedFile::fake()->image('or.jpg'),
            'cr_image' => UploadedFile::fake()->create('cr.pdf', 100, 'application/pdf'),
            'vehicle_photo' => UploadedFile::fake()->image('vehicle.jpg'),
        ], $over);
    }

    private function bicycle(array $over = []): array
    {
        return array_merge([
            // A bicycle needs only a photo: no brand, model, color or serial (product owner, 2026-11-30).
            'requested_services' => ['food'], 'vehicle_type' => 'bicycle',
            'vehicle_photo' => UploadedFile::fake()->image('bike.jpg'),
        ], $over);
    }

    private function submit(User $rider, array $data)
    {
        return $this->actingAs($rider, 'sanctum')->post('/api/rider/onboarding/application', $data, ['Accept' => 'application/json']);
    }

    private function applicantView(User $rider): array
    {
        return $this->actingAs($this->office, 'sanctum')->getJson("/api/onboarding-office/applicants/{$rider->id}")->assertOk()->json('data.applicant');
    }

    private function flags(User $rider): array
    {
        return collect($this->applicantView($rider)['review_flags'])->pluck('key')->all();
    }

    // ------------------------------------------------------------ vehicles and eligibility

    public function test_every_motorized_vehicle_can_apply_for_both_services_and_the_form_lists_all_five(): void
    {
        $options = $this->actingAs($this->applicant(), 'sanctum')->getJson('/api/rider/onboarding')->assertOk()->json('data.vehicle_options');
        $this->assertSame(['motorcycle', 'tricycle', 'car', 'van', 'bicycle'], array_column($options['vehicles'], 'key'));
        $this->assertSame(['food'], collect($options['vehicles'])->firstWhere('key', 'bicycle')['services']);

        $makes = ['motorcycle' => 'Yamaha', 'tricycle' => 'Honda', 'car' => 'Toyota', 'van' => 'Nissan'];
        $i = 0;
        foreach ($makes as $vehicle => $make) {
            $rider = $this->applicant();
            $this->submit($rider, $this->motorized(['vehicle_type' => $vehicle, 'vehicle_make' => $make, 'vehicle_plate_number' => 'ABC '.(1100 + $i++)]))->assertOk();
            $this->assertSame($vehicle, $rider->riderDetail()->value('vehicle_type'));
            $this->assertSame(['food', 'transport'], $rider->riderDetail()->first()->requested_services);
        }
    }

    public function test_a_bicycle_is_food_only_and_needs_only_a_photo(): void
    {
        $rider = $this->applicant();
        // Backend bypass of the page: ride-hailing on a bicycle is refused by the server.
        $this->submit($rider, $this->bicycle(['requested_services' => ['food', 'transport']]))->assertStatus(422)->assertJsonValidationErrors('requested_services');
        $this->submit($rider, ['requested_services' => ['food'], 'vehicle_type' => 'bicycle'])->assertStatus(422)
            ->assertJsonValidationErrors(['vehicle_photo'])
            ->assertJsonMissingValidationErrors(['vehicle_make', 'vehicle_model', 'vehicle_color', 'vehicle_plate_number', 'vehicle_engine_cc', 'license_number', 'license_expiry', 'or_image', 'cr_image', 'drivers_license_front']);

        // Brand, model, color, plate or CC sent for a bicycle are ignored, not stored.
        $this->submit($rider, $this->bicycle(['vehicle_make' => 'Trinx', 'vehicle_model' => 'M136', 'vehicle_color' => 'Black', 'vehicle_plate_number' => 'ABC 1234', 'vehicle_engine_cc' => 125]))->assertOk();
        $d = $rider->riderDetail()->first();
        $this->assertSame('bicycle', $d->vehicle_type);
        $this->assertSame([null, null, null, null, null], [$d->vehicle_make, $d->vehicle_model, $d->vehicle_color, $d->vehicle_plate_number, $d->vehicle_engine_cc]);
        $this->assertNotNull($d->vehicle_photo);
        $this->assertSame([], app(\App\Services\RiderOnboardingService::class)->missingDocuments($d));
    }

    public function test_a_motorized_vehicle_needs_its_details_documents_and_license_and_cc_except_when_electric(): void
    {
        $rider = $this->applicant();
        $this->submit($rider, ['requested_services' => ['food'], 'vehicle_type' => 'car'])->assertStatus(422)->assertJsonValidationErrors([
            'vehicle_make', 'vehicle_model', 'vehicle_year', 'vehicle_color', 'vehicle_fuel_type', 'vehicle_engine_cc',
            'vehicle_registration_status', 'vehicle_plate_number', 'license_number', 'license_expiry',
            'drivers_license_front', 'drivers_license_back', 'or_image', 'cr_image', 'vehicle_photo',
        ]);
        // A missing vehicle type is held to the motorized rules (fail safe).
        $this->submit($rider, ['requested_services' => ['food']])->assertStatus(422)->assertJsonValidationErrors(['vehicle_type', 'drivers_license_front', 'license_expiry']);

        $this->submit($rider, $this->motorized(['vehicle_engine_cc' => 30]))->assertStatus(422)->assertJsonValidationErrors('vehicle_engine_cc');
        $this->submit($rider, $this->motorized(['vehicle_registration_expiry' => null]))->assertStatus(422)->assertJsonValidationErrors('vehicle_registration_expiry');
        // Electric: no engine displacement.
        $this->submit($rider, $this->motorized(['vehicle_fuel_type' => 'electric', 'vehicle_engine_cc' => null]))->assertOk();
        $this->assertNull($rider->riderDetail()->value('vehicle_engine_cc'));
    }

    public function test_the_brand_comes_from_the_list_or_other_is_typed_and_flagged(): void
    {
        $rider = $this->applicant();
        $this->submit($rider, $this->motorized(['vehicle_make' => 'Toyota']))->assertStatus(422)->assertJsonValidationErrors('vehicle_make'); // not a motorcycle brand
        $this->submit($rider, $this->motorized(['vehicle_make' => 'Other']))->assertStatus(422)->assertJsonValidationErrors('vehicle_make_other');
        $this->submit($rider, $this->motorized(['vehicle_make' => 'Other', 'vehicle_make_other' => 'Lifan']))->assertOk();
        $d = $rider->riderDetail()->first();
        $this->assertSame('Lifan', $d->vehicle_make);
        $this->assertTrue($d->vehicle_make_unlisted);
        $this->assertContains('brand_unlisted', $this->flags($rider));
    }

    // ------------------------------------------------------------ plates (R1) and MV File Number (R2)

    public function test_plates_are_normalized_kept_as_typed_and_refused_only_when_clearly_invalid(): void
    {
        foreach (['ABC@123', 'A1', 'ABC123456', 'ABCDEF', '   '] as $bad) {
            $this->submit($this->applicant(), $this->motorized(['vehicle_plate_number' => $bad]))->assertStatus(422)->assertJsonValidationErrors('vehicle_plate_number');
        }

        $rider = $this->applicant();
        $this->submit($rider, $this->motorized(['vehicle_plate_number' => ' 123 - aaa ']))->assertOk();
        $d = $rider->riderDetail()->first();
        // Kept as typed (Laravel trims only the outer spaces of every input).
        $this->assertSame(['123AAA', '123 - aaa', '123AAA'], [$d->vehicle_plate_number, $d->vehicle_plate_original, $d->vehicle_plate_key]);
        $this->assertSame('mc_2020_series', RiderVehicleRules::plateFormat($d->vehicle_plate_number));
        $this->assertNotContains('plate_format_unrecognized', $this->flags($rider));

        // Not a listed format, but plausible: accepted and flagged, never refused.
        $other = $this->applicant();
        $this->submit($other, $this->motorized(['vehicle_plate_number' => 'AB 12345']))->assertOk();
        $this->assertContains('plate_format_unrecognized', $this->flags($other));
        $this->assertSame('letters3_digits4', RiderVehicleRules::plateFormat('abc-1234'));
        $this->assertSame('letters3_digits3', RiderVehicleRules::plateFormat('ABC 123'));
    }

    public function test_a_registered_vehicle_awaiting_its_plate_gives_its_temporary_id_and_plate_photo_never_a_plate(): void
    {
        $awaiting = ['vehicle_plate_number' => null, 'no_plate_yet' => '1', 'vehicle_temporary_id_type' => 'mv_file', 'vehicle_mv_file_number' => '1301-00000123456',
            'temporary_plate_photo' => UploadedFile::fake()->image('temp-plate.jpg')];
        $rider = $this->applicant();

        // R2 (revised): only an already registered vehicle may wait for its plate.
        $this->submit($rider, $this->motorized(array_merge($awaiting, ['vehicle_registration_status' => 'in_process', 'vehicle_registration_expiry' => null])))
            ->assertStatus(422)->assertJsonValidationErrors('vehicle_registration_status');
        $this->submit($rider, $this->motorized(array_merge($awaiting, ['vehicle_mv_file_number' => null, 'vehicle_temporary_id_type' => null, 'temporary_plate_photo' => null])))
            ->assertStatus(422)->assertJsonValidationErrors(['vehicle_mv_file_number', 'vehicle_temporary_id_type', 'temporary_plate_photo'])->assertJsonMissingValidationErrors('vehicle_plate_number');
        $this->submit($rider, $this->motorized(array_merge($awaiting, ['vehicle_mv_file_number' => 'ABC-1'])))->assertStatus(422)->assertJsonValidationErrors('vehicle_mv_file_number');
        $this->submit($rider, $this->motorized(array_merge($awaiting, ['vehicle_temporary_id_type' => 'conduction_sticker', 'vehicle_mv_file_number' => 'ABCD'])))->assertStatus(422)->assertJsonValidationErrors('vehicle_mv_file_number');

        $this->submit($rider, $this->motorized(array_merge($awaiting, ['vehicle_plate_number' => 'ZZZ 999', 'vehicle_temporary_id_type' => 'conduction_sticker', 'vehicle_mv_file_number' => 'd2 a123'])))->assertOk();
        $d = $rider->riderDetail()->first();
        $this->assertNull($d->vehicle_plate_number); // a plate typed alongside "awaiting plate" is not kept
        $this->assertNull($d->vehicle_plate_key);
        $this->assertSame(['D2A123', 'conduction_sticker', 'registered'], [$d->vehicle_mv_file_number, $d->vehicle_temporary_id_type, $d->vehicle_registration_status]);
        Storage::disk('local')->assertExists($d->temporary_plate_photo);
        $this->assertContains('awaiting_plate', $this->flags($rider));

        // A registration still in process may apply without any plate (never activated: see the policy tests).
        $new = $this->applicant();
        $this->submit($new, $this->motorized(['vehicle_plate_number' => null, 'vehicle_registration_status' => 'in_process', 'vehicle_registration_expiry' => null]))->assertOk();
        $this->assertContains('registration_in_process', $this->flags($new));
    }

    // ------------------------------------------------------------ duplicates (R6)

    public function test_a_plate_used_by_another_active_rider_is_refused_until_the_office_allows_it_with_a_reason(): void
    {
        $first = $this->applicant();
        $this->submit($first, $this->motorized(['vehicle_plate_number' => 'ABC 1234']))->assertOk();

        $second = $this->applicant();
        $this->submit($second, $this->motorized(['vehicle_plate_number' => 'abc-1234']))->assertStatus(422)
            ->assertJsonPath('errors.vehicle_plate_number.0', 'This plate number is already registered to another TrackTour rider. If this is your vehicle, contact the Tourism Office to review it.');

        // The override needs a reason; another town's office cannot give one.
        $this->actingAs($this->office, 'sanctum')->postJson("/api/onboarding-office/applicants/{$second->id}/plate-override", ['plate_number' => 'ABC1234'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $otherOffice = $this->user(User::ROLE_TOURISM_OFFICE, Municipality::create(['name' => 'Bongabong', 'district' => 'District 2', 'province' => 'Oriental Mindoro']), User::ACCOUNT_STATUS_APPROVED);
        $this->actingAs($otherOffice, 'sanctum')->postJson("/api/onboarding-office/applicants/{$second->id}/plate-override", ['plate_number' => 'ABC1234', 'reason' => 'Family vehicle'])
            ->assertStatus(404);

        $this->actingAs($this->office, 'sanctum')->postJson("/api/onboarding-office/applicants/{$second->id}/plate-override", ['plate_number' => 'ABC 1234', 'reason' => 'Shared family motorcycle, checked the CR'])->assertOk();
        $this->assertDatabaseHas('rider_approval_records', ['rider_id' => $second->id, 'decision' => 'plate_override']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'rider_onboarding.plate_override']);

        $this->submit($second, $this->motorized(['vehicle_plate_number' => 'ABC 1234']))->assertOk();
        $this->assertContains('plate_override', $this->flags($second));
        $this->assertContains('duplicate_plate', $this->flags($second));
        // A third rider is still refused: the override was for the second rider only.
        $this->submit($this->applicant(), $this->motorized(['vehicle_plate_number' => 'ABC1234']))->assertStatus(422);
    }

    public function test_rejected_riders_do_not_hold_a_plate_and_plates_saved_before_phase_a_still_count(): void
    {
        $rejected = $this->user(User::ROLE_RIDER, $this->gloria, User::ACCOUNT_STATUS_REJECTED);
        RiderDetail::create(['user_id' => $rejected->id, 'vehicle_type' => 'motorcycle', 'vehicle_plate_number' => 'ABC 1234', 'vehicle_plate_key' => 'ABC1234']);
        $this->submit($this->applicant(), $this->motorized(['vehicle_plate_number' => 'ABC 1234']))->assertOk();

        // An approved rider whose plate was set before Phase A (no key, spaced).
        $legacy = $this->user(User::ROLE_RIDER, $this->gloria, User::ACCOUNT_STATUS_APPROVED);
        RiderDetail::create(['user_id' => $legacy->id, 'vehicle_type' => 'car', 'vehicle_plate_number' => 'XYZ 9876']);
        $this->submit($this->applicant(), $this->motorized(['vehicle_type' => 'car', 'vehicle_make' => 'Toyota', 'vehicle_plate_number' => 'xyz9876']))->assertStatus(422)->assertJsonValidationErrors('vehicle_plate_number');
    }

    // ------------------------------------------------------------ documents (R5) and the office

    public function test_or_and_cr_are_separate_the_combined_file_is_still_accepted_and_the_photo_must_be_an_image(): void
    {
        $rider = $this->applicant();
        $this->submit($rider, $this->motorized(['vehicle_photo' => UploadedFile::fake()->create('photo.pdf', 50, 'application/pdf')]))->assertStatus(422)->assertJsonValidationErrors('vehicle_photo');
        $this->submit($rider, $this->motorized(['or_image' => null, 'cr_image' => null]))->assertStatus(422)->assertJsonValidationErrors(['or_image', 'cr_image']);

        // An older app version still sends one combined OR/CR file: accepted and flagged.
        $older = $this->applicant();
        $this->submit($older, $this->motorized(['vehicle_plate_number' => '456 BBB', 'or_image' => null, 'cr_image' => null, 'or_cr_image' => UploadedFile::fake()->image('orcr.jpg')]))->assertOk();
        $this->assertContains('combined_or_cr', $this->flags($older));
        $this->assertSame([], app(\App\Services\RiderOnboardingService::class)->missingDocuments($older->riderDetail()->first()));

        $this->submit($rider, $this->motorized())->assertOk();
        $d = $rider->riderDetail()->first();
        Storage::disk('local')->assertExists([$d->or_image, $d->cr_image, $d->vehicle_photo]);
        $this->assertStringStartsWith("riders/{$rider->id}/", $d->vehicle_photo);
    }

    public function test_riders_who_applied_with_the_earlier_form_are_not_asked_to_re_upload(): void
    {
        $rider = $this->applicant();
        RiderDetail::create([
            'user_id' => $rider->id, 'vehicle_type' => 'motorcycle', 'vehicle_plate_number' => 'ABC 1235', 'application_submitted_at' => now()->subWeek(),
            'application_status' => 'requirements_returned',
            'drivers_license_front' => 'riders/x/front.jpg', 'drivers_license_back' => 'riders/x/back.jpg', 'or_cr_image' => 'riders/x/orcr.jpg',
        ]);
        $this->assertSame([], app(\App\Services\RiderOnboardingService::class)->missingDocuments($rider->riderDetail()->first()));
        $this->assertContains('earlier_form', $this->flags($rider));

        // Correcting the application: the new details are asked for, the documents are not.
        $data = $this->motorized(['vehicle_plate_number' => 'ABC 1235']);
        unset($data['drivers_license_front'], $data['drivers_license_back'], $data['or_image'], $data['cr_image'], $data['vehicle_photo']);
        $this->submit($rider, $data)->assertOk();
        $d = $rider->riderDetail()->first();
        $this->assertSame('riders/x/orcr.jpg', $d->or_cr_image);
        $this->assertSame(2, $d->vehicle_form_version);
    }

    public function test_the_office_sees_every_detail_the_flags_and_the_private_documents(): void
    {
        $rider = $this->applicant();
        $this->submit($rider, $this->motorized(['vehicle_registration_status' => 'expired', 'vehicle_registration_expiry' => '2026-01-31']))->assertOk();
        $view = $this->applicantView($rider);
        $this->assertEquals(['make' => 'Honda', 'model' => 'Click 125', 'engine_cc' => 125, 'color' => 'Red', 'fuel_type' => 'gasoline', 'chassis_number' => 'MH1JFZ123AB456789',
            'plate_number' => '123AAA', 'plate_original' => '123 aaa', 'registration_status' => 'expired', 'registration_expiry' => '2026-01-31'],
            array_intersect_key($view['vehicle'], array_flip(['make', 'model', 'engine_cc', 'color', 'fuel_type', 'chassis_number', 'plate_number', 'plate_original', 'registration_status', 'registration_expiry'])));
        $flags = collect($view['review_flags'])->pluck('key')->all();
        $this->assertContains('registration_expired', $flags);
        $this->assertContains('check_documents', $flags);

        $names = collect($view['documents'])->pluck('name')->all();
        $this->assertContains('Official Receipt (OR)', $names);
        $this->assertContains('Certificate of Registration (CR)', $names);
        $this->assertContains('Vehicle photo', $names);

        // Private files: the office and the rider may open them; another rider may not.
        $detail = $rider->riderDetail()->first();
        foreach (['official-receipt', 'certificate-of-registration', 'vehicle-photo'] as $doc) {
            $url = "/api/rider-details/{$detail->id}/verification-documents/{$doc}";
            $this->actingAs($this->office, 'sanctum')->get($url)->assertOk()->assertHeader('Cache-Control');
            $this->actingAs($rider, 'sanctum')->get($url)->assertOk();
            $this->actingAs($this->applicant(), 'sanctum')->getJson($url)->assertNotFound();
        }

        // The office verifies (all required documents are there) — the flags never decide by themselves.
        $this->actingAs($this->office, 'sanctum')->postJson("/api/onboarding-office/applicants/{$rider->id}/requirements/verify")->assertOk();
        $this->assertNotNull($rider->riderDetail()->value('requirements_verified_at'));
        $this->assertSame(0, RiderApprovalRecord::where('rider_id', $rider->id)->where('decision', 'approved')->count());
    }

    // ------------------------------------------------------------ registration policy (2026-11-30)

    public function test_a_motorized_vehicle_is_never_activated_without_a_valid_registration_but_the_rider_may_apply(): void
    {
        config(['rider_onboarding.quick_approve' => true]);
        $approve = fn (User $r) => $this->actingAs($this->office, 'sanctum')->postJson("/api/onboarding-office/applicants/{$r->id}/quick-approve", ['services' => ['food']]);
        $inProcess = 'This vehicle cannot be activated until its registration is complete. Ask the rider to update the application with the new registration.';

        // Newly purchased, registration not completed: may apply, is never activated.
        $new = $this->applicant();
        $this->submit($new, $this->motorized(['vehicle_plate_number' => null, 'vehicle_registration_status' => 'in_process', 'vehicle_registration_expiry' => null]))->assertOk();
        $this->assertSame($inProcess, $this->applicantView($new)['activation_blocker']);
        $approve($new)->assertStatus(422)->assertJsonPath('message', $inProcess);
        $this->assertSame(User::ACCOUNT_STATUS_PENDING, $new->fresh()->account_status);

        // Expired (by status, or by a past expiry date): not activated.
        $expired = $this->applicant();
        $this->submit($expired, $this->motorized(['vehicle_plate_number' => 'EXP 1234', 'vehicle_registration_status' => 'registered', 'vehicle_registration_expiry' => '2026-10-31']))->assertOk();
        $approve($expired)->assertStatus(422)->assertJsonPath('message', 'This vehicle cannot be activated with an expired registration. Ask the rider to renew it and update the application.');

        // Registered, physical plate not released yet: only after the office verified OR/CR and the temporary plate.
        $awaiting = $this->applicant();
        $this->submit($awaiting, $this->motorized(['vehicle_plate_number' => null, 'no_plate_yet' => '1', 'vehicle_temporary_id_type' => 'mv_file',
            'vehicle_mv_file_number' => '1301-00000123456', 'temporary_plate_photo' => UploadedFile::fake()->image('temp.jpg')]))->assertOk();
        $approve($awaiting)->assertStatus(422)->assertJsonPath('message', 'This vehicle is waiting for its physical plate. The Tourism Office must verify the OR/CR and the temporary plate before activation.');
        $this->actingAs($this->office, 'sanctum')->postJson("/api/onboarding-office/applicants/{$awaiting->id}/requirements/verify")->assertOk();
        $this->assertNull($this->applicantView($awaiting)['activation_blocker']);
        $approve($awaiting)->assertOk();

        // Valid registration with its plate: activated. A bicycle needs no registration.
        $valid = $this->applicant();
        $this->submit($valid, $this->motorized(['vehicle_plate_number' => 'VAL 1234']))->assertOk();
        $this->assertNull($this->applicantView($valid)['activation_blocker']);
        $approve($valid)->assertOk();
        $this->assertSame(User::ACCOUNT_STATUS_APPROVED, $valid->fresh()->account_status);
        $cyclist = $this->applicant();
        $this->submit($cyclist, $this->bicycle())->assertOk();
        $approve($cyclist)->assertOk();
    }

    public function test_no_other_approval_path_activates_a_vehicle_the_policy_blocks(): void
    {
        // A rider with no service eligibility rows counts as eligible for every service, so
        // the plain account approvals must honour the same blocker as the onboarding approval.
        $bansud = Municipality::create(['name' => 'Bansud', 'district' => 'District 2', 'province' => 'Oriental Mindoro']);
        $admin = $this->user(User::ROLE_BANSUD_TOURISM_OFFICE, $bansud, User::ACCOUNT_STATUS_APPROVED);
        $inProcess = ['vehicle_plate_number' => null, 'vehicle_registration_status' => 'in_process', 'vehicle_registration_expiry' => null];
        $message = 'This vehicle cannot be activated until its registration is complete. Ask the rider to update the application with the new registration.';

        $home = $this->user(User::ROLE_RIDER, $bansud, User::ACCOUNT_STATUS_PENDING);
        $this->submit($home, $this->motorized($inProcess))->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/riders/{$home->id}/approve")->assertStatus(422)->assertJsonPath('errors.vehicle_registration.0', $message);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/users/{$home->id}/approve")->assertStatus(422)->assertJsonPath('errors.vehicle_registration.0', $message);
        $this->assertSame(User::ACCOUNT_STATUS_PENDING, $home->fresh()->account_status);

        $town = $this->applicant();
        $this->submit($town, $this->motorized($inProcess))->assertOk();
        $this->actingAs($this->office, 'sanctum')->postJson("/api/municipal/riders/{$town->id}/approve")->assertStatus(422)->assertJsonPath('errors.vehicle_registration.0', $message);
        $this->assertSame(User::ACCOUNT_STATUS_PENDING, $town->fresh()->account_status);

        // Rejecting or suspending is never blocked; a valid registration, a bicycle and a
        // rider without a Phase A application are approved as before.
        $this->actingAs($this->office, 'sanctum')->postJson("/api/municipal/riders/{$town->id}/suspend", ['remarks' => 'Registration pending'])->assertOk();
        $valid = $this->user(User::ROLE_RIDER, $bansud, User::ACCOUNT_STATUS_PENDING);
        $this->submit($valid, $this->motorized(['vehicle_plate_number' => 'ADM 1234']))->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/riders/{$valid->id}/approve")->assertOk();
        $cyclist = $this->user(User::ROLE_RIDER, $bansud, User::ACCOUNT_STATUS_PENDING);
        $this->submit($cyclist, $this->bicycle())->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/users/{$cyclist->id}/approve")->assertOk();
        $legacy = $this->user(User::ROLE_RIDER, $bansud, User::ACCOUNT_STATUS_PENDING);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/riders/{$legacy->id}/approve")->assertOk();
    }

    public function test_the_rider_updates_a_blocking_registration_without_losing_progress(): void
    {
        config(['rider_onboarding.quick_approve' => true]);
        $rider = $this->applicant();
        $this->submit($rider, $this->motorized(['vehicle_plate_number' => null, 'vehicle_registration_status' => 'in_process', 'vehicle_registration_expiry' => null]))->assertOk();
        $this->actingAs($this->office, 'sanctum')->postJson("/api/onboarding-office/applicants/{$rider->id}/requirements/verify")->assertOk();
        $statusBefore = $rider->riderDetail()->value('application_status');

        $update = fn (array $data) => $this->actingAs($rider, 'sanctum')->post('/api/rider/onboarding/registration', $data, ['Accept' => 'application/json']);
        $update(['vehicle_registration_status' => 'registered'])->assertStatus(422)->assertJsonValidationErrors('vehicle_registration_expiry');
        // Registered now: a plate, or the temporary plate's MV File / conduction sticker number, is needed.
        $update(['vehicle_registration_status' => 'registered', 'vehicle_registration_expiry' => '2027-11-30'])->assertStatus(422)->assertJsonValidationErrors('vehicle_plate_number');
        $update(['vehicle_registration_status' => 'registered', 'vehicle_registration_expiry' => '2027-11-30', 'vehicle_plate_number' => 'A@1'])->assertStatus(422)->assertJsonValidationErrors('vehicle_plate_number');
        $update(['vehicle_registration_status' => 'registered', 'vehicle_registration_expiry' => '2027-11-30', 'vehicle_temporary_id_type' => 'mv_file', 'vehicle_mv_file_number' => '1301-00000123456'])
            ->assertStatus(422)->assertJsonValidationErrors('temporary_plate_photo');
        $update(['vehicle_registration_status' => 'registered', 'vehicle_registration_expiry' => '2027-11-30', 'vehicle_plate_number' => '789 ccc',
            'or_image' => UploadedFile::fake()->image('new-or.jpg')])->assertOk()->assertJsonPath('data.activation_blocker', null);

        $d = $rider->riderDetail()->first();
        $this->assertSame([$statusBefore, '789CCC', 'registered'], [$d->application_status, $d->vehicle_plate_number, $d->vehicle_registration_status]);
        $this->assertNotNull($d->requirements_verified_at); // progress kept
        $this->assertContains('registration_updated', $this->flags($rider));
        $this->actingAs($this->office, 'sanctum')->postJson("/api/onboarding-office/applicants/{$rider->id}/quick-approve", ['services' => ['food']])->assertOk();

        // Nothing to update once the registration no longer blocks activation.
        $ok = $this->applicant();
        $this->submit($ok, $this->motorized(['vehicle_plate_number' => 'OKK 1234']))->assertOk();
        $this->actingAs($ok, 'sanctum')->post('/api/rider/onboarding/registration', ['vehicle_registration_status' => 'registered', 'vehicle_registration_expiry' => '2028-01-01'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', 'Your vehicle registration does not need an update.');
    }
}
