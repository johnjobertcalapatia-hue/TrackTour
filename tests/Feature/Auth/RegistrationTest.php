<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_redirects_to_the_spa(): void
    {
        $response = $this->get('/register?role='.User::ROLE_TOURIST);

        $response->assertRedirect(
            config('app.frontend_url').'/register?role='.User::ROLE_TOURIST
        );
    }

    public function test_registration_normalizes_email_case_and_spaces(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/register', [
            'email' => '  Tourist@GMAIL.COM  ',
            'password' => 'TestPass123!',
            'password_confirmation' => 'TestPass123!',
            'role' => User::ROLE_TOURIST,
            'first_name' => 'Test',
            'last_name' => 'User',
            'date_of_birth' => '2000-01-01',
            'mobile_number' => '09171234567',
            'otp_code' => $this->registrationCode('tourist@gmail.com'),
            'mobile_otp_code' => $this->mobileCode('09171234567'),
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.user.email', 'tourist@gmail.com')
            ->assertJsonStructure(['data' => ['token']]);

        $this->assertDatabaseHas('users', [
            'email' => 'tourist@gmail.com',
        ]);
    }

    public function test_tourist_registration_rejects_non_gmail_addresses(): void
    {
        $this->postJson('/api/register', [
            'email' => 'tourist@example.com',
            'password' => 'TestPass123!',
            'password_confirmation' => 'TestPass123!',
            'role' => User::ROLE_TOURIST,
            'first_name' => 'Test',
            'last_name' => 'User',
            'date_of_birth' => '2000-01-01',
            'mobile_number' => '09171234567',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseMissing('users', ['email' => 'tourist@example.com']);
    }
}
