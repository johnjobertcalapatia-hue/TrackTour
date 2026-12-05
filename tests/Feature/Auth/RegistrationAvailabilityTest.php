<?php

namespace Tests\Feature\Auth;

use App\Mail\EmailVerificationOtpMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Sign-up forms report a taken email or mobile number on the form itself
 * (2026-12-05): an on-type probe for the number (/auth/check-mobile, next to
 * /auth/check-email), and the email-code step refuses a taken number before
 * any code is sent. Same rule as the SMS step (D3): a rider's number is unique
 * across all accounts, a tourist's or business owner's within its role.
 */
class RegistrationAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private function existingProfile(string $role, string $mobile, array $user = []): User
    {
        $owner = User::factory()->create(['role' => $role, ...$user]);
        $owner->profile()->create(['first_name' => 'A', 'last_name' => 'B', 'mobile_number' => $mobile]);

        return $owner;
    }

    public function test_check_mobile_reports_a_free_number(): void
    {
        $this->postJson('/api/auth/check-mobile', ['role' => 'tourist', 'mobile_number' => '+63 917 123 4567'])
            ->assertOk()
            ->assertJson(['success' => true, 'data' => ['mobile_number' => '09171234567', 'available' => true, 'message' => null]]);
    }

    /** One number, one account (2026-12-05): a number on any account is taken for every sign-up. */
    public function test_check_mobile_reports_a_number_held_by_any_account(): void
    {
        $this->existingProfile(User::ROLE_TOURIST, '+639171234567');
        $this->existingProfile('staff', '09181234567');

        foreach (['tourist', 'business_owner', 'rider'] as $role) {
            foreach (['0917-123-4567', '09181234567'] as $number) {
                $this->postJson('/api/auth/check-mobile', ['role' => $role, 'mobile_number' => $number])
                    ->assertOk()
                    ->assertJsonPath('data.available', false)
                    ->assertJsonPath('data.message', 'This mobile number is already registered.');
            }
        }
    }

    public function test_check_mobile_validates_its_input(): void
    {
        $this->postJson('/api/auth/check-mobile', ['role' => 'tourist', 'mobile_number' => '0817 123 4567'])
            ->assertStatus(422)->assertJsonValidationErrors('mobile_number');
        $this->postJson('/api/auth/check-mobile', ['role' => 'bansud_tourism_office', 'mobile_number' => '09171234567'])
            ->assertStatus(422)->assertJsonValidationErrors('role');
        $this->postJson('/api/auth/check-mobile', [])->assertStatus(422)->assertJsonValidationErrors(['role', 'mobile_number']);
    }

    public function test_check_mobile_has_its_own_rate_limit(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/auth/check-mobile', ['role' => 'tourist', 'mobile_number' => '09171234567'])->assertOk();
        }
        $this->postJson('/api/auth/check-mobile', ['role' => 'tourist', 'mobile_number' => '09171234567'])->assertStatus(429);
        $this->postJson('/api/auth/check-email', ['email' => 'still-fine@gmail.com'])->assertOk();
    }

    public function test_the_email_code_is_not_sent_for_a_taken_number(): void
    {
        Mail::fake();
        $this->existingProfile(User::ROLE_TOURIST, '09171234567');

        $this->postJson('/api/auth/registration-code', ['role' => 'tourist', 'email' => 'juan@gmail.com', 'mobile_number' => '09171234567'])
            ->assertStatus(422)
            ->assertJsonPath('errors.mobile_number.0', 'This mobile number is already registered.');

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_a_taken_email_and_a_taken_number_are_reported_together(): void
    {
        Mail::fake();
        $this->existingProfile(User::ROLE_RIDER, '09171234567', ['email' => 'juan@gmail.com']);

        $this->postJson('/api/auth/registration-code', ['role' => 'rider', 'email' => 'juan@gmail.com', 'mobile_number' => '09171234567'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'This email is already registered.')
            ->assertJsonPath('errors.mobile_number.0', 'This mobile number is already registered.');
    }

    public function test_the_email_code_is_sent_for_a_free_number_or_without_one(): void
    {
        Mail::fake();
        $this->existingProfile(User::ROLE_TOURIST, '09171234567');

        // A free number, and one held by another role is not free (one number, one account).
        $this->postJson('/api/auth/registration-code', ['role' => 'business_owner', 'email' => 'owner@example.com', 'mobile_number' => '09181234567'])
            ->assertOk();
        $this->postJson('/api/auth/registration-code', ['role' => 'business_owner', 'email' => 'owner2@example.com', 'mobile_number' => '09171234567'])
            ->assertStatus(422)->assertJsonPath('errors.mobile_number.0', 'This mobile number is already registered.');
        // Older clients send no number: unchanged.
        $this->postJson('/api/auth/registration-code', ['role' => 'tourist', 'email' => 'juan@gmail.com'])
            ->assertOk();

        $sent = collect([EmailVerificationOtpMail::class])->sum(fn ($mail) => Mail::sent($mail)->count() + Mail::queued($mail)->count());
        $this->assertSame(2, $sent);
    }

    public function test_a_badly_formatted_number_sends_no_code(): void
    {
        Mail::fake();

        $this->postJson('/api/auth/registration-code', ['role' => 'tourist', 'email' => 'juan@gmail.com', 'mobile_number' => '12345'])
            ->assertStatus(422)->assertJsonValidationErrors('mobile_number');

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }
}
