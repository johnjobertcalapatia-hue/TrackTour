<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\BusinessDocument;
use App\Models\Municipality;
use App\Models\Notification;
use App\Models\User;
use App\Services\OfficeAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Who reviews a business application (2026-12-05): only the Tourism Office of
 * the town the business is in. The Bansud Tourism Office (District Super Admin)
 * approves, rejects and checks documents of Bansud businesses only; a Gloria
 * business is reviewed by the Gloria Tourism Office.
 */
class BusinessReviewByTownTest extends TestCase
{
    use RefreshDatabase;

    private Municipality $bansud;
    private Municipality $gloria;
    private Municipality $roxas;
    private User $bansudAdmin;
    private User $gloriaOffice;
    private User $owner;
    private BusinessCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bansud = Municipality::create(['name' => 'Bansud', 'district' => '2nd', 'province' => 'Oriental Mindoro']);
        $this->gloria = Municipality::create(['name' => 'Gloria', 'district' => '2nd', 'province' => 'Oriental Mindoro']);
        $this->roxas = Municipality::create(['name' => 'Roxas', 'district' => '2nd', 'province' => 'Oriental Mindoro']);
        $this->bansudAdmin = $this->user(User::ROLE_BANSUD_TOURISM_OFFICE, $this->bansud);
        $this->gloriaOffice = $this->user(User::ROLE_TOURISM_OFFICE, $this->gloria);
        $this->user(User::ROLE_TOURISM_OFFICE, $this->roxas);
        $this->owner = $this->user(User::ROLE_BUSINESS_OWNER, $this->gloria);
        $this->category = BusinessCategory::create(['name' => 'Restaurant']);
    }

    public function test_bansud_office_approves_a_bansud_business(): void
    {
        $business = $this->business($this->bansud);

        $this->actingAs($this->bansudAdmin, 'sanctum')
            ->postJson("/api/admin/businesses/{$business->id}/approve")
            ->assertOk();

        $this->assertSame('approved', $business->fresh()->status);
    }

    public function test_bansud_office_cannot_approve_reject_or_check_documents_of_a_gloria_business(): void
    {
        $business = $this->business($this->gloria);
        $document = $this->document($business);
        $message = 'Only the Gloria Tourism Office can review businesses located in Gloria.';

        $this->actingAs($this->bansudAdmin, 'sanctum')
            ->postJson("/api/admin/businesses/{$business->id}/approve")
            ->assertForbidden()->assertJsonPath('message', $message);
        $this->postJson("/api/admin/businesses/{$business->id}/reject", ['remarks' => 'No permit'])
            ->assertForbidden()->assertJsonPath('message', $message);
        $this->putJson("/api/admin/businesses/{$business->id}/documents/{$document->id}/review", ['verification_status' => 'verified'])
            ->assertForbidden()->assertJsonPath('message', $message);

        $this->assertSame('pending', $business->fresh()->status);
        $this->assertSame('pending', $document->fresh()->verification_status);
        $this->assertDatabaseMissing('business_status_logs', ['business_id' => $business->id]);
        $this->assertDatabaseMissing('activity_logs', ['model_type' => Business::class, 'model_id' => $business->id]);
    }

    public function test_bansud_office_cannot_approve_even_when_every_document_is_verified(): void
    {
        $business = $this->business($this->gloria);
        $this->document($business, 'verified');

        $this->actingAs($this->bansudAdmin, 'sanctum')
            ->postJson("/api/admin/businesses/{$business->id}/approve")
            ->assertForbidden();

        $this->assertSame('pending', $business->fresh()->status);
    }

    public function test_gloria_office_reviews_and_approves_a_gloria_business(): void
    {
        $business = $this->business($this->gloria);
        $document = $this->document($business);

        $this->actingAs($this->gloriaOffice, 'sanctum')
            ->putJson("/api/municipal/businesses/{$business->id}/documents/{$document->id}/review", ['verification_status' => 'verified'])
            ->assertOk();
        $this->postJson("/api/municipal/businesses/{$business->id}/approve")->assertOk();

        $this->assertSame('verified', $document->fresh()->verification_status);
        $this->assertSame('approved', $business->fresh()->status);
    }

    public function test_gloria_office_cannot_review_a_roxas_or_bansud_business(): void
    {
        foreach ([$this->roxas, $this->bansud] as $town) {
            $business = $this->business($town);

            $this->actingAs($this->gloriaOffice, 'sanctum')
                ->postJson("/api/municipal/businesses/{$business->id}/approve")
                ->assertNotFound();
            $this->assertSame('pending', $business->fresh()->status);
        }
    }

    public function test_a_municipal_account_assigned_to_bansud_reviews_bansud_businesses(): void
    {
        $bansudTown = $this->user(User::ROLE_TOURISM_OFFICE, $this->bansud);
        $business = $this->business($this->bansud);

        $this->actingAs($bansudTown, 'sanctum')
            ->postJson("/api/municipal/businesses/{$business->id}/approve")
            ->assertOk();

        $this->assertSame('approved', $business->fresh()->status);
    }

    public function test_bansud_office_can_still_suspend_a_town_business(): void
    {
        $business = $this->business($this->gloria, 'approved');

        $this->actingAs($this->bansudAdmin, 'sanctum')
            ->postJson("/api/admin/businesses/{$business->id}/suspend", ['remarks' => 'Safety complaint'])
            ->assertOk();

        $this->assertSame('suspended', $business->fresh()->status);
    }

    public function test_admin_business_page_says_who_reviews_it(): void
    {
        $gloriaBiz = $this->business($this->gloria);
        $bansudBiz = $this->business($this->bansud);

        $this->actingAs($this->bansudAdmin, 'sanctum')
            ->getJson("/api/admin/businesses/{$gloriaBiz->id}")->assertOk()
            ->assertJsonPath('data.can_review', false)
            ->assertJsonPath('data.reviewing_office', 'Gloria Tourism Office');
        $this->getJson("/api/admin/businesses/{$bansudBiz->id}")->assertOk()
            ->assertJsonPath('data.can_review', true)
            ->assertJsonPath('data.reviewing_office', 'Bansud Tourism Office');
    }

    public function test_application_alert_for_a_town_without_an_office_says_one_is_needed(): void
    {
        $pinamalayan = Municipality::create(['name' => 'Pinamalayan', 'district' => '2nd', 'province' => 'Oriental Mindoro']);
        $business = $this->business($pinamalayan);

        app(OfficeAlertService::class)->businessApplication($business, 'submitted');

        $message = Notification::where('user_id', $this->bansudAdmin->id)
            ->where('type', OfficeAlertService::TYPE_BUSINESS_APPLICATION)->value('message');
        $this->assertNotNull($message);
        $this->assertStringContainsString('Pinamalayan has no Tourism Office account yet', $message);
        $this->assertStringContainsString('Municipalities → Accounts', $message);
    }

    public function test_application_alert_for_a_town_with_an_office_has_no_extra_note(): void
    {
        $business = $this->business($this->gloria);

        app(OfficeAlertService::class)->businessApplication($business, 'submitted');

        $message = Notification::where('user_id', $this->gloriaOffice->id)
            ->where('type', OfficeAlertService::TYPE_BUSINESS_APPLICATION)->value('message');
        $this->assertSame("{$business->business_name} in Gloria submitted its application for review.", $message);
    }

    public function test_dashboard_to_do_counts_only_bansud_applications(): void
    {
        $this->business($this->bansud);
        $this->business($this->gloria);
        $this->business($this->roxas);

        $alerts = $this->actingAs($this->bansudAdmin, 'sanctum')
            ->getJson('/api/admin/dashboard/analytics')->assertOk()->json('data.alerts');
        $row = collect($alerts)->firstWhere('key', 'businesses');

        $this->assertSame('Bansud business registrations to review', $row['label']);
        $this->assertSame(1, $row['count']);
    }

    private function user(string $role, Municipality $municipality): User
    {
        return User::create([
            'name' => ucfirst(str_replace('_', ' ', $role)).' '.Str::random(4),
            'email' => Str::lower($role.'.'.Str::random(10)).'@review.test',
            'password' => 'Password123!',
            'role' => $role,
            'account_status' => User::ACCOUNT_STATUS_APPROVED,
            'municipality_id' => $municipality->id,
        ]);
    }

    private function business(Municipality $municipality, string $status = 'pending'): Business
    {
        return Business::create([
            'owner_id' => $this->owner->id,
            'business_category_id' => $this->category->id,
            'municipality_id' => $municipality->id,
            'business_name' => 'Biz '.Str::random(6),
            'business_description' => 'Test business',
            'status' => $status,
        ]);
    }

    private function document(Business $business, string $status = 'pending'): BusinessDocument
    {
        return BusinessDocument::create([
            'business_id' => $business->id,
            'file_path' => 'businesses/documents/permit.pdf',
            'verification_status' => $status,
        ]);
    }
}
