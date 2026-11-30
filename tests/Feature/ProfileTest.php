<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $tourist;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->tourist = User::create([
            'email' => 'tourist@gmail.com',
            'password' => Hash::make('Password123!'),
            'role' => 'tourist',
            'account_status' => 'approved',
            'email_verified_at' => now(),
        ]);

        $this->tourist->profile()->create([
            'first_name' => 'Tourist',
            'last_name' => 'User',
            'mobile_number' => '09171234567',
        ]);
    }

    public function test_profile_can_be_viewed(): void
    {
        $response = $this->actingAs($this->tourist, 'sanctum')
            ->getJson('/api/tourist/profile');

        $response
            ->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'email' => 'tourist@gmail.com',
                    'first_name' => 'Tourist',
                    'last_name' => 'User',
                ],
            ]);
    }

    public function test_profile_information_can_be_updated(): void
    {
        $response = $this->actingAs($this->tourist, 'sanctum')
            ->putJson('/api/tourist/profile', [
                'name' => 'Test User',
                'email' => 'updated@gmail.com',
                'mobile_number' => '09179876543',
            ]);

        $response
            ->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Profile updated. Check your Gmail for the verification link.',
            ]);

        $this->assertSame('updated@gmail.com', $this->tourist->fresh()->email);
        $this->assertNull($this->tourist->fresh()->email_verified_at);
        Mail::assertSent(\App\Mail\TouristEmailVerificationLinkMail::class);

        $profile = $this->tourist->fresh()->profile;
        $this->assertSame('Test User', $profile->first_name);
        $this->assertSame('09179876543', $profile->mobile_number);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged(): void
    {
        $response = $this->actingAs($this->tourist, 'sanctum')
            ->putJson('/api/tourist/profile', [
                'name' => 'Test User',
                'email' => $this->tourist->email,
            ]);

        $response->assertOk();

        $verifiedAt = $this->tourist->email_verified_at;
        $this->assertSame('tourist@gmail.com', $this->tourist->fresh()->email);
        $this->assertEquals($verifiedAt, $this->tourist->fresh()->email_verified_at);
        $this->assertSame('Test User', $this->tourist->fresh()->profile->first_name);
    }

    public function test_tourist_cannot_change_profile_email_to_a_non_gmail_address(): void
    {
        $this->actingAs($this->tourist, 'sanctum')
            ->putJson('/api/tourist/profile', [
                'name' => 'Test User',
                'email' => 'tourist@example.com',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertSame('tourist@gmail.com', $this->tourist->fresh()->email);
        $this->assertNotNull($this->tourist->fresh()->email_verified_at);
    }
}