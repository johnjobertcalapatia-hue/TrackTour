<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Municipality;
use App\Models\Staff;
use App\Models\StaffRole;
use App\Models\User;
use App\Models\UserProfile;
use App\Support\StaffPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Stage 9 follow-up, S9-2: a number proven by SMS stays "verified" only while
 * it is unchanged. Every endpoint that writes a profile's mobile number checks
 * the registration format and the D3 duplicate rule, and a changed number
 * clears mobile_verified_at. Re-verifying by SMS after an edit is M3.
 */
class MobileNumberProfileChangeTest extends TestCase
{
    use RefreshDatabase;

    private Municipality $town;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->town = Municipality::create(['name' => 'Bansud', 'district' => '2', 'province' => 'Oriental Mindoro']);
    }

    private function account(string $role, ?string $mobile, bool $verified = true, array $attributes = []): User
    {
        $user = User::create(array_merge([
            'email' => $role.'-'.uniqid().'@gmail.com',
            'name' => 'Test',
            'password' => Hash::make('Password123!'),
            'role' => $role,
            'account_status' => 'approved',
            'email_verified_at' => now(),
        ], $attributes));
        $user->profile()->create([
            'first_name' => 'Test',
            'last_name' => 'User',
            'mobile_number' => $mobile,
            'mobile_verified_at' => $verified ? now() : null,
        ]);

        return $user;
    }

    private function as(User $user): self
    {
        return $this->withToken($user->createToken('t')->plainTextToken);
    }

    private function profileOf(User $user): UserProfile
    {
        return UserProfile::where('user_id', $user->id)->firstOrFail();
    }

    // ── The rule lives on the model: any save that changes the digits ───

    public function test_any_save_that_changes_the_number_clears_the_verified_status(): void
    {
        $user = $this->account(User::ROLE_TOURIST, '09171234567');
        $profile = $this->profileOf($user);

        // Same number in another format, or other fields: still verified.
        $profile->update(['mobile_number' => '+63 917 123 4567', 'first_name' => 'Juan']);
        $this->assertNotNull($profile->fresh()->mobile_verified_at);

        $profile->update(['mobile_number' => '09179998888']);
        $this->assertNull($profile->fresh()->mobile_verified_at);

        // Clearing the number clears it too.
        $other = $this->profileOf($this->account(User::ROLE_TOURIST, '09175550000'));
        $other->update(['mobile_number' => null]);
        $this->assertNull($other->fresh()->mobile_verified_at);
    }

    public function test_updateOrCreate_through_the_relation_also_clears_it(): void
    {
        $user = $this->account(User::ROLE_RIDER, '09171234567');

        $user->profile()->updateOrCreate([], ['mobile_number' => '09179998888']);

        $this->assertNull($this->profileOf($user)->mobile_verified_at);
    }

    // ── PUT /api/tourist/profile ─────────────────────────────────────────

    public function test_tourist_profile_number_change_clears_verified_and_is_stored_normalized(): void
    {
        $tourist = $this->account(User::ROLE_TOURIST, '09171234567');

        $this->as($tourist)->putJson('/api/tourist/profile', ['name' => 'Juan', 'email' => $tourist->email, 'mobile_number' => '+63 917 123 4567'])
            ->assertOk();
        $this->assertNotNull($this->profileOf($tourist)->mobile_verified_at, 'same number, other format');

        $this->as($tourist)->putJson('/api/tourist/profile', ['name' => 'Juan', 'email' => $tourist->email, 'mobile_number' => '+63 918-000-1111'])
            ->assertOk();
        $profile = $this->profileOf($tourist);
        $this->assertSame('09180001111', $profile->mobile_number);
        $this->assertNull($profile->mobile_verified_at);
    }

    public function test_tourist_profile_rejects_invalid_and_duplicate_numbers(): void
    {
        $tourist = $this->account(User::ROLE_TOURIST, '09171234567');
        $this->account(User::ROLE_TOURIST, '+639180001111');
        $this->account(User::ROLE_BUSINESS_OWNER, '09182223333');

        foreach (['12345', '0817 123 4567', 'call me', '091712345678'] as $bad) {
            $this->as($tourist)->putJson('/api/tourist/profile', ['name' => 'Juan', 'email' => $tourist->email, 'mobile_number' => $bad])
                ->assertStatus(422)->assertJsonPath('errors.mobile_number.0', 'Enter a valid Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX).');
        }

        $this->as($tourist)->putJson('/api/tourist/profile', ['name' => 'Juan', 'email' => $tourist->email, 'mobile_number' => '09180001111'])
            ->assertStatus(422)->assertJsonPath('errors.mobile_number.0', 'This mobile number is already registered to a tourist account.');

        // D3: tourists are unique among tourists only.
        $this->as($tourist)->putJson('/api/tourist/profile', ['name' => 'Juan', 'email' => $tourist->email, 'mobile_number' => '09182223333'])
            ->assertOk();

        $profile = $this->profileOf($tourist);
        $this->assertSame('09182223333', $profile->mobile_number);
        $this->assertNull($profile->mobile_verified_at);
    }

    public function test_an_unchanged_legacy_shared_number_does_not_block_other_edits(): void
    {
        // Older accounts may share a number (D3: never changed automatically).
        $this->account(User::ROLE_TOURIST, '09171234567', false);
        $tourist = $this->account(User::ROLE_TOURIST, '0917 123 4567');

        $this->as($tourist)->putJson('/api/tourist/profile', ['name' => 'New Name', 'email' => $tourist->email, 'mobile_number' => '0917 123 4567'])
            ->assertOk();
        $this->assertNotNull($this->profileOf($tourist)->mobile_verified_at);
    }

    // ── PUT /api/rider/profile ───────────────────────────────────────────

    public function test_rider_profile_number_change_clears_verified_and_follows_the_rider_rule(): void
    {
        $rider = $this->account(User::ROLE_RIDER, '09171234567', true, ['municipality_id' => $this->town->id]);
        $rider->riderDetail()->create(['current_service' => User::SERVICE_FOOD]);
        $this->account(User::ROLE_TOURIST, '09180001111');

        $this->as($rider)->putJson('/api/rider/profile', ['phone' => '0917-123-4567'])->assertOk();
        $this->assertNotNull($this->profileOf($rider)->mobile_verified_at);

        $this->as($rider)->putJson('/api/rider/profile', ['phone' => '0817123456'])
            ->assertStatus(422)->assertJsonPath('errors.phone.0', 'Enter a valid Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX).');
        // D3: a rider's number is unique across all accounts, not only riders.
        $this->as($rider)->putJson('/api/rider/profile', ['phone' => '+639180001111'])
            ->assertStatus(422)->assertJsonPath('errors.phone.0', 'This mobile number is already registered.');
        $this->assertNotNull($this->profileOf($rider)->mobile_verified_at, 'refused changes keep the status');

        $this->as($rider)->putJson('/api/rider/profile', ['phone' => '+63 918 777 6666'])->assertOk();
        $profile = $this->profileOf($rider);
        $this->assertSame('09187776666', $profile->mobile_number);
        $this->assertNull($profile->mobile_verified_at);
    }

    // ── Staff: their own profile, and the owner's staff screens ─────────

    private function staffMember(?string $mobile = '09171234567'): array
    {
        $owner = $this->account(User::ROLE_BUSINESS_OWNER, '09170000001');
        $business = Business::create([
            'owner_id' => $owner->id,
            'business_category_id' => BusinessCategory::firstOrCreate(['name' => 'Restaurant'])->id,
            'municipality_id' => $this->town->id,
            'business_name' => 'Ekslusibo Grill',
            'status' => 'approved',
            'latitude' => 12.86,
            'longitude' => 121.45,
        ]);
        StaffRole::firstOrCreate(['name' => StaffPermissions::ORDER_PICKUP_ROLE]);
        StaffPermissions::seedRolesWithoutGrants();

        $user = $this->account('staff', $mobile, true, ['email' => 'maria@staff.test']);
        $staff = Staff::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'staff_role_id' => StaffRole::where('name', StaffPermissions::ORDER_PICKUP_ROLE)->value('id'),
            'status' => 'active',
            'mobile_number' => $mobile,
        ]);

        return [$owner, $business, $user, $staff];
    }

    public function test_staff_own_profile_checks_the_format_and_clears_verified_on_change(): void
    {
        [, , $user] = $this->staffMember();

        $this->as($user)->putJson('/api/staff/profile', ['mobile_number' => '12345'])
            ->assertStatus(422)->assertJsonPath('errors.mobile_number.0', 'Enter a valid Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX).');
        $this->assertNotNull($this->profileOf($user)->mobile_verified_at);

        $this->as($user)->putJson('/api/staff/profile', ['mobile_number' => '+63 918 000 1111'])
            ->assertOk()->assertJsonPath('data.mobile_number', '09180001111');
        $profile = $this->profileOf($user);
        $this->assertSame('09180001111', $profile->mobile_number);
        $this->assertNull($profile->mobile_verified_at);
    }

    public function test_owner_staff_update_checks_the_format_and_clears_verified_on_change(): void
    {
        [$owner, , $user, $staff] = $this->staffMember();
        $base = [
            'first_name' => 'Maria', 'last_name' => 'Santos', 'email' => 'maria@staff.test',
            'staff_role_id' => $staff->staff_role_id,
        ];

        $this->as($owner)->putJson("/api/business-owner/staff/{$staff->id}", $base + ['mobile_number' => '0917'])
            ->assertStatus(422)->assertJsonValidationErrors('mobile_number');
        $this->assertNotNull($this->profileOf($user)->mobile_verified_at);

        $this->as($owner)->putJson("/api/business-owner/staff/{$staff->id}", $base + ['mobile_number' => '+639171234567'])->assertOk();
        $this->assertNotNull($this->profileOf($user)->mobile_verified_at, 'same number, other format');

        $this->as($owner)->putJson("/api/business-owner/staff/{$staff->id}", $base + ['mobile_number' => '0918 000 1111'])->assertOk();
        $profile = $this->profileOf($user);
        $this->assertSame('09180001111', $profile->mobile_number);
        $this->assertSame('09180001111', $staff->fresh()->mobile_number);
        $this->assertNull($profile->mobile_verified_at);
    }

    public function test_owner_staff_invite_checks_the_format_and_stores_it_normalized(): void
    {
        [$owner, $business, , $staff] = $this->staffMember();
        $invite = [
            'business_id' => $business->id, 'first_name' => 'Angela', 'last_name' => 'Reyes',
            'email' => 'angela@staff.test', 'staff_role_id' => $staff->staff_role_id,
        ];

        $this->as($owner)->postJson('/api/business-owner/staff', $invite + ['mobile_number' => 'abc'])
            ->assertStatus(422)->assertJsonValidationErrors('mobile_number');

        $this->as($owner)->postJson('/api/business-owner/staff', $invite + ['mobile_number' => '+63 917 555 0000'])->assertCreated();
        $angela = User::where('email', 'angela@staff.test')->firstOrFail();
        $this->assertSame('09175550000', $this->profileOf($angela)->mobile_number);
        $this->assertNull($this->profileOf($angela)->mobile_verified_at);
    }

    // ── Admin: a new Tourism Office account ─────────────────────────────

    public function test_admin_created_office_account_checks_the_format(): void
    {
        $admin = User::create([
            'email' => 'district@bansud.gov.ph', 'name' => 'District', 'password' => Hash::make('Password123!'),
            'role' => User::ROLE_BANSUD_TOURISM_OFFICE, 'account_status' => 'approved', 'municipality_id' => $this->town->id,
        ]);
        $gloria = Municipality::create(['name' => 'Gloria', 'district' => 'District 2', 'province' => 'Oriental Mindoro']);
        $data = [
            'first_name' => 'Maria', 'last_name' => 'Santos', 'email' => 'tourism@gloria.gov.ph',
            'password' => 'Gloria2026!', 'password_confirmation' => 'Gloria2026!',
        ];

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/municipalities/{$gloria->id}/admins", $data + ['mobile_number' => '555-1234'])
            ->assertStatus(422)->assertJsonValidationErrors('mobile_number');

        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/municipalities/{$gloria->id}/admins", $data + ['mobile_number' => '+63 917 000 2222'])
            ->assertCreated();
        $officer = User::where('email', 'tourism@gloria.gov.ph')->firstOrFail();
        $this->assertSame('09170002222', $this->profileOf($officer)->mobile_number);
        $this->assertNull($this->profileOf($officer)->mobile_verified_at);
    }
}
