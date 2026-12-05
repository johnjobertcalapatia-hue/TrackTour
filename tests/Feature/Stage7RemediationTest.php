<?php

namespace Tests\Feature;

use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Tourist\BookTransportRequest;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\BusinessDocument;
use App\Models\Municipality;
use App\Models\RequiredDocument;
use App\Models\User;
use App\Services\TransportationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Regression tests for the six defects found in Stage 7 staging acceptance
 * testing (2026-12-03) of release 5caa1ea.
 */
class Stage7RemediationTest extends TestCase
{
    use RefreshDatabase;

    private const STRONG = 'NewPassword1!';

    private Municipality $gloria;

    /** Home town: the Bansud office reviews only businesses located here (2026-12-05). */
    private Municipality $bansud;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gloria = Municipality::create(['name' => 'Gloria', 'district' => 'District 2', 'province' => 'Oriental Mindoro']);
        $this->bansud = Municipality::create(['name' => Municipality::HOME_MUNICIPALITY, 'district' => 'District 2', 'province' => 'Oriental Mindoro']);
    }

    private function user(string $role, array $attrs = []): User
    {
        return User::create(array_merge([
            'name' => ucfirst(str_replace('_', ' ', $role)).' '.Str::random(4),
            'email' => Str::lower($role.'.'.Str::random(10)).'@example.com',
            'password' => Hash::make('OldPassword1!'),
            'role' => $role,
            'account_status' => User::ACCOUNT_STATUS_APPROVED,
            'municipality_id' => $this->gloria->id,
            'email_verified_at' => now(),
        ], $attrs));
    }

    // ------------------------------------------------------------------
    // Defect 1: login must not reveal which emails have accounts
    // ------------------------------------------------------------------

    public function test_unknown_email_and_wrong_password_get_the_same_answer(): void
    {
        $this->user(User::ROLE_TOURIST, ['email' => 'known@example.com']);

        $unknown = $this->postJson('/api/login', ['email' => 'nobody@example.com', 'password' => 'Whatever1!']);
        $wrong = $this->postJson('/api/login', ['email' => 'known@example.com', 'password' => 'Whatever1!']);

        $unknown->assertStatus(422);
        $wrong->assertStatus(422);
        $this->assertSame($unknown->json(), $wrong->json());
        $this->assertSame([LoginRequest::FAILED_MESSAGE], $wrong->json('errors.email'));
        $this->assertNull($wrong->json('errors.password'));
        $this->assertStringNotContainsStringIgnoringCase('no account', (string) $unknown->getContent());
    }

    public function test_after_five_failures_known_and_unknown_emails_are_throttled_alike(): void
    {
        $this->user(User::ROLE_TOURIST, ['email' => 'known@example.com']);

        $last = [];
        foreach (['known@example.com', 'nobody@example.com'] as $email) {
            for ($i = 0; $i < 5; $i++) {
                $this->postJson('/api/login', ['email' => $email, 'password' => 'Wrong-pass1!'])
                    ->assertStatus(422)->assertJsonPath('errors.email.0', LoginRequest::FAILED_MESSAGE);
            }
            $last[$email] = $this->postJson('/api/login', ['email' => $email, 'password' => 'Wrong-pass1!']);
            $last[$email]->assertStatus(422);
            // Reset only the route's per-IP limit (10/min, keyed by IP) for the next email.
            \Illuminate\Support\Facades\RateLimiter::clear('auth-login'.sha1('|127.0.0.1'));
        }

        $this->assertSame(
            $last['known@example.com']->json('errors.email'),
            $last['nobody@example.com']->json('errors.email'),
        );
        $this->assertStringStartsWith('Too many failed login attempts', $last['nobody@example.com']->json('errors.email.0'));
    }

    public function test_correct_password_still_logs_in(): void
    {
        $this->user(User::ROLE_TOURIST, ['email' => 'known@example.com']);

        $this->postJson('/api/login', ['email' => 'known@example.com', 'password' => 'OldPassword1!'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token']]);
    }

    // ------------------------------------------------------------------
    // Defects 2 + 3: password reset policy and sign-out everywhere
    // ------------------------------------------------------------------

    private function resetLink(User $user): string
    {
        $token = 'plain-reset-token-'.Str::random(8);
        DB::table('password_resets')->insert(['email' => $user->email, 'token' => Hash::make($token), 'created_at' => now()]);

        return $token;
    }

    public static function weakPasswords(): array
    {
        return [
            'only lowercase' => ['aaaaaaaa'],
            'no symbol' => ['Password123'],
            'no uppercase' => ['password1!'],
            'no number' => ['Password!!'],
            'too short' => ['Pa1!'],
        ];
    }

    #[DataProvider('weakPasswords')]
    public function test_reset_password_enforces_the_registration_policy(string $weak): void
    {
        $user = $this->user(User::ROLE_TOURIST);
        $token = $this->resetLink($user);

        $this->postJson('/api/reset-password', [
            'token' => $token, 'email' => $user->email, 'password' => $weak, 'password_confirmation' => $weak,
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->assertTrue(Hash::check('OldPassword1!', $user->fresh()->password));
    }

    public function test_reset_password_revokes_existing_tokens_and_sessions(): void
    {
        config(['session.driver' => 'database']); // as in production (.env SESSION_DRIVER=database)
        $user = $this->user(User::ROLE_TOURIST);
        $other = $this->user(User::ROLE_TOURIST);
        $oldToken = $user->createToken('api-token')->plainTextToken;
        $otherToken = $other->createToken('api-token')->plainTextToken;
        DB::table('sessions')->insert([
            ['id' => 'sess-user', 'user_id' => $user->id, 'ip_address' => '127.0.0.1', 'user_agent' => 'test', 'payload' => '', 'last_activity' => time()],
            ['id' => 'sess-other', 'user_id' => $other->id, 'ip_address' => '127.0.0.1', 'user_agent' => 'test', 'payload' => '', 'last_activity' => time()],
        ]);

        $this->withToken($oldToken)->getJson('/api/user')->assertOk();
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/reset-password', [
            'token' => $this->resetLink($user), 'email' => $user->email,
            'password' => self::STRONG, 'password_confirmation' => self::STRONG,
        ])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->withToken($oldToken)->getJson('/api/user')->assertUnauthorized();
        $this->assertSame(0, $user->tokens()->count());
        $this->assertDatabaseMissing('sessions', ['id' => 'sess-user']);

        // Other accounts are untouched.
        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)->getJson('/api/user')->assertOk();
        $this->assertDatabaseHas('sessions', ['id' => 'sess-other']);

        // The new password works and gives a fresh, working token.
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => self::STRONG])->assertOk();
    }

    public function test_admin_password_reset_also_revokes_tokens(): void
    {
        $admin = $this->user(User::ROLE_BANSUD_TOURISM_OFFICE);
        $user = $this->user(User::ROLE_TOURIST);
        $user->createToken('api-token');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/users/{$user->id}/reset-password", ['password' => self::STRONG, 'password_confirmation' => self::STRONG])
            ->assertOk();

        $this->assertSame(0, $user->tokens()->count());
    }

    // ------------------------------------------------------------------
    // Defect 4: /api/tourism-office/documents
    // ------------------------------------------------------------------

    public function test_documents_index_lists_category_documents_instead_of_failing(): void
    {
        $admin = $this->user(User::ROLE_BANSUD_TOURISM_OFFICE);
        $office = $this->user(User::ROLE_TOURISM_OFFICE);
        $category = BusinessCategory::create(['name' => 'Restaurant']);
        $this->requiredDoc($category, 'Sanitary Permit', 1);
        $this->requiredDoc($category, "Mayor's Business Permit", 0);

        foreach ([$admin, $office] as $who) {
            $this->actingAs($who, 'sanctum')
                ->getJson('/api/tourism-office/documents')
                ->assertOk()
                ->assertJsonCount(2, 'data')
                ->assertJsonPath('data.0.document_name', "Mayor's Business Permit")
                ->assertJsonPath('data.0.category.name', 'Restaurant');
        }
    }

    public function test_documents_crud_uses_the_current_schema(): void
    {
        $admin = $this->user(User::ROLE_BANSUD_TOURISM_OFFICE);
        $category = BusinessCategory::create(['name' => 'Restaurant']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/tourism-office/documents', ['business_category_id' => $category->id, 'document_name' => 'Sanitary Permit', 'has_expiration' => true])
            ->assertCreated();
        $doc = RequiredDocument::firstOrFail();
        $this->assertSame('sanitary_permit', $doc->document_code);
        $this->assertTrue($doc->is_required);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/tourism-office/category-documents/{$category->id}/documents", ['document_name' => 'Sanitary Permit'])
            ->assertStatus(422);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/tourism-office/documents/{$doc->id}", ['document_name' => 'Sanitary Permit (renewed yearly)', 'is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.document_name', 'Sanitary Permit (renewed yearly)');

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/tourism-office/documents/{$doc->id}")->assertOk();
        $this->assertDatabaseCount('required_documents', 0);
    }

    public function test_document_type_with_uploads_cannot_be_deleted(): void
    {
        $admin = $this->user(User::ROLE_BANSUD_TOURISM_OFFICE);
        $owner = $this->user(User::ROLE_BUSINESS_OWNER);
        $category = BusinessCategory::create(['name' => 'Restaurant']);
        $doc = $this->requiredDoc($category, 'Sanitary Permit');
        $business = $this->business($owner, $category, 'under_review');
        $upload = BusinessDocument::create(['business_id' => $business->id, 'required_document_id' => $doc->id, 'file_path' => 'businesses/documents/x.pdf', 'verification_status' => 'pending']);

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/tourism-office/documents/{$doc->id}")->assertStatus(422);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/tourism-office/category-documents/{$category->id}/documents/{$doc->id}")->assertStatus(422);

        $this->assertDatabaseHas('required_documents', ['id' => $doc->id]);
        $this->assertDatabaseHas('business_document_uploads', ['id' => $upload->id]);
    }

    public function test_documents_writes_stay_bansud_only(): void
    {
        $office = $this->user(User::ROLE_TOURISM_OFFICE);
        $category = BusinessCategory::create(['name' => 'Restaurant']);

        $this->actingAs($office, 'sanctum')
            ->postJson('/api/tourism-office/documents', ['business_category_id' => $category->id, 'document_name' => 'X'])
            ->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Defect 5: no approval of drafts or incomplete applications
    // ------------------------------------------------------------------

    private function requiredDoc(BusinessCategory $category, string $name, int $order = 0, bool $required = true): RequiredDocument
    {
        return RequiredDocument::create([
            'business_category_id' => $category->id,
            'document_name' => $name,
            'document_code' => Str::slug($name, '_'),
            'is_required' => $required,
            'has_expiration' => false,
            'required_fields' => ['document_number'],
            'is_active' => true,
            'sort_order' => $order,
        ]);
    }

    private function business(User $owner, BusinessCategory $category, string $status, ?Municipality $town = null): Business
    {
        return Business::create([
            'owner_id' => $owner->id,
            'business_category_id' => $category->id,
            'municipality_id' => ($town ?? $this->gloria)->id,
            'business_name' => 'Biz '.Str::random(6),
            'business_description' => 'Test business',
            'status' => $status,
        ]);
    }

    public function test_draft_rejected_and_approved_businesses_cannot_be_approved(): void
    {
        $admin = $this->user(User::ROLE_BANSUD_TOURISM_OFFICE);
        $owner = $this->user(User::ROLE_BUSINESS_OWNER);
        $category = BusinessCategory::create(['name' => 'Souvenir Shop']); // no required documents

        foreach (['under_review', 'rejected', 'approved'] as $status) {
            $business = $this->business($owner, $category, $status, $this->bansud);
            $this->actingAs($admin, 'sanctum')
                ->postJson("/api/admin/businesses/{$business->id}/approve")
                ->assertStatus(422);
            $this->assertSame($status, $business->fresh()->status);
            $this->assertDatabaseMissing('business_status_logs', ['business_id' => $business->id, 'status' => 'approved']);
        }
    }

    public function test_full_application_flow_requires_submission_and_every_required_document(): void
    {
        Storage::fake('local');
        $admin = $this->user(User::ROLE_BANSUD_TOURISM_OFFICE);
        $office = $this->user(User::ROLE_TOURISM_OFFICE);
        $owner = $this->user(User::ROLE_BUSINESS_OWNER);
        $category = BusinessCategory::create(['name' => 'Restaurant']);
        $permit = $this->requiredDoc($category, "Mayor's Business Permit", 0);
        $sanitary = $this->requiredDoc($category, 'Sanitary Permit', 1);
        $optional = $this->requiredDoc($category, 'Lease Contract', 2, required: false);
        $otherCategoryDoc = $this->requiredDoc(BusinessCategory::create(['name' => 'Resort']), 'ECC');
        $business = $this->business($owner, $category, 'under_review');

        // A Gloria business: the Bansud office may not review it at all.
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/businesses/{$business->id}/approve")->assertStatus(403);

        // Draft: not approvable, even by its own town's office.
        $this->actingAs($office, 'sanctum')->postJson("/api/municipal/businesses/{$business->id}/approve")->assertStatus(422);

        // Submitting with a required document missing is refused.
        $this->upload($owner, $business, $permit)->assertSuccessful();
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/business-owner/businesses/{$business->id}/verification/submit")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Sanitary Permit') && ! str_contains($m, 'Lease Contract'));
        $this->assertSame('under_review', $business->fresh()->status);

        // Another category's document type does not count and is refused.
        $this->upload($owner, $business, $otherCategoryDoc)->assertStatus(422);

        $this->upload($owner, $business, $sanitary)->assertSuccessful();
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/business-owner/businesses/{$business->id}/verification/submit")
            ->assertOk();
        $this->assertSame('pending', $business->fresh()->status);

        // Submitted but documents not yet approved by the office.
        $this->actingAs($office, 'sanctum')
            ->postJson("/api/municipal/businesses/{$business->id}/approve")
            ->assertStatus(422);

        foreach (BusinessDocument::where('business_id', $business->id)->get() as $doc) {
            $this->actingAs($office, 'sanctum')
                ->putJson("/api/municipal/businesses/{$business->id}/documents/{$doc->id}/review", ['verification_status' => 'verified'])
                ->assertOk();
        }

        $this->actingAs($office, 'sanctum')
            ->postJson("/api/municipal/businesses/{$business->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
        $this->assertDatabaseHas('required_documents', ['id' => $optional->id]);
    }

    public function test_a_verified_document_sent_back_blocks_approval_again(): void
    {
        $admin = $this->user(User::ROLE_BANSUD_TOURISM_OFFICE);
        $owner = $this->user(User::ROLE_BUSINESS_OWNER);
        $category = BusinessCategory::create(['name' => 'Restaurant']);
        $permit = $this->requiredDoc($category, "Mayor's Business Permit");
        $business = $this->business($owner, $category, 'pending', $this->bansud);
        BusinessDocument::create(['business_id' => $business->id, 'required_document_id' => $permit->id, 'file_path' => 'x.pdf', 'verification_status' => 'flagged']);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/businesses/{$business->id}/approve")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, "Mayor's Business Permit"));
        $this->assertSame('pending', $business->fresh()->status);
    }

    public function test_suspended_business_with_complete_documents_can_be_reinstated(): void
    {
        $admin = $this->user(User::ROLE_BANSUD_TOURISM_OFFICE);
        $owner = $this->user(User::ROLE_BUSINESS_OWNER);
        $category = BusinessCategory::create(['name' => 'Restaurant']);
        $permit = $this->requiredDoc($category, "Mayor's Business Permit");
        $business = $this->business($owner, $category, 'suspended', $this->bansud);
        BusinessDocument::create(['business_id' => $business->id, 'required_document_id' => $permit->id, 'file_path' => 'x.pdf', 'verification_status' => 'verified']);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/businesses/{$business->id}/approve")
            ->assertOk();
        $this->assertSame('approved', $business->fresh()->status);
    }

    private function upload(User $owner, Business $business, RequiredDocument $doc)
    {
        return $this->actingAs($owner, 'sanctum')->post(
            "/api/business-owner/businesses/{$business->id}/documents",
            [
                'required_document_id' => $doc->id,
                'file' => UploadedFile::fake()->create('qa-test-document.pdf', 20, 'application/pdf'),
                'document_number' => 'QA-'.$doc->id,
            ],
            ['Accept' => 'application/json'],
        );
    }

    // ------------------------------------------------------------------
    // Defect 6: per-vehicle passenger capacity
    // ------------------------------------------------------------------

    private function bookingErrors(string $vehicle, int $passengers): array
    {
        $request = BookTransportRequest::create('/api/tourist/transport/book', 'POST', [
            'pickup_lat' => 12.9787, 'pickup_lng' => 121.4692,
            'destination_lat' => 12.9830, 'destination_lng' => 121.4722,
            'vehicle_type' => $vehicle, 'passenger_count' => $passengers, 'payment_method' => 'cash',
        ]);

        return Validator::make($request->all(), $request->rules())->errors()->get('passenger_count');
    }

    public static function capacities(): array
    {
        return [
            'motorcycle 2' => ['motorcycle', 2, false],
            'motorcycle 5' => ['motorcycle', 5, false],
            'motorcycle 1' => ['motorcycle', 1, true],
            'tricycle 3' => ['tricycle', 3, true],
            'tricycle 4' => ['tricycle', 4, false],
            'car 4' => ['car', 4, true],
            'car 5' => ['car', 5, false],
            'van 8' => ['van', 8, true],
            'van 9' => ['van', 9, false],
        ];
    }

    #[DataProvider('capacities')]
    public function test_booking_validation_enforces_vehicle_capacity(string $vehicle, int $passengers, bool $allowed): void
    {
        $errors = $this->bookingErrors($vehicle, $passengers);

        $allowed ? $this->assertSame([], $errors) : $this->assertNotEmpty($errors);
    }

    public function test_create_ride_refuses_over_capacity_even_without_the_form_request(): void
    {
        $this->expectException(ValidationException::class);

        app(TransportationService::class)->createRide([
            'pickup_lat' => 12.9787, 'pickup_lng' => 121.4692,
            'destination_lat' => 12.9830, 'destination_lng' => 121.4722,
            'vehicle_type' => 'motorcycle', 'passenger_count' => 5, 'payment_method' => 'cash',
        ]);
    }

    public function test_vehicle_types_report_the_enforced_capacity(): void
    {
        $types = collect(app(TransportationService::class)->getVehicleTypes())->pluck('max_passengers', 'slug')->all();

        $this->assertSame(TransportationService::MAX_PASSENGERS, $types);
    }
}
