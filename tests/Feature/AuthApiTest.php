<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    private array $validTouristData = [
        'first_name' => 'Juan',
        'last_name' => 'Tourist',
        'email' => 'tourist@gmail.com',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
        'date_of_birth' => '2000-01-15',
        'mobile_number' => '09171234567',
        'role' => 'tourist',
    ];

    private array $validRiderData = [
        'name' => 'Pedro Rider',
        'email' => 'rider@example.com',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
        'role' => 'rider',
        'municipality_id' => 1,
    ];

    public function test_user_can_register_as_tourist(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/register', $this->validTouristData + [
            'otp_code' => $this->registrationCode('tourist@gmail.com'),
            'mobile_otp_code' => $this->mobileCode('09171234567'),
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'user' => ['id', 'email', 'role', 'account_status'],
                    'token',
                ],
            ])
            ->assertJson([
                'success' => true,
                'data' => [
                    'user' => [
                        'email' => 'tourist@gmail.com',
                        'role' => 'tourist',
                        'account_status' => 'approved',
                    ],
                ],
            ]);

        // The account exists only because the emailed code was right.
        $user = User::where('email', 'tourist@gmail.com')->firstOrFail();
        $this->assertNotNull($user->email_verified_at);
        $this->assertDatabaseCount('personal_access_tokens', 1);
        Mail::assertNothingSent();
    }

    public function test_rider_registration_rejects_a_barangay_from_another_municipality(): void
    {
        $bansud = \App\Models\Municipality::create(['name' => 'Bansud', 'district' => '1st', 'province' => 'Oriental Mindoro']);
        $gloria = \App\Models\Municipality::create(['name' => 'Gloria', 'district' => '1st', 'province' => 'Oriental Mindoro']);
        $gloriaBarangay = \App\Models\Barangay::create(['municipality_id' => $gloria->id, 'name' => 'Malamig']);
        $this->postJson('/api/register', [
            'first_name' => 'Pedro', 'last_name' => 'Rider', 'date_of_birth' => '2000-01-15',
            'email' => 'rider2@example.com', 'password' => 'Password123!', 'password_confirmation' => 'Password123!',
            'role' => 'rider', 'municipality_id' => $bansud->id, 'barangay_id' => $gloriaBarangay->id,
            'mobile_number' => '09171234567', 'otp_code' => $this->registrationCode('rider2@example.com'), 'mobile_otp_code' => $this->mobileCode('09171234567'),
            'confirm_age' => true, 'agree_terms' => true, 'agree_privacy' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('barangay_id');
    }

    public function test_user_can_register_as_rider(): void
    {
        $municipality = \App\Models\Municipality::create([
            'name' => 'Bansud',
            'district' => '1st',
            'province' => 'Oriental Mindoro',
        ]);

        $response = $this->postJson('/api/register', [
            'first_name' => 'Pedro',
            'last_name' => 'Rider',
            'date_of_birth' => '2000-01-15',
            'email' => 'rider@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => 'rider',
            'municipality_id' => $municipality->id,
            'barangay_id' => \App\Models\Barangay::create(['municipality_id' => $municipality->id, 'name' => 'Poblacion'])->id,
            'house_no_street' => 'Purok 3, Rizal Street',
            'mobile_number' => '09171234567',
            'otp_code' => $this->registrationCode('rider@example.com'),
            'mobile_otp_code' => $this->mobileCode('09171234567'),
            'referral_code' => null,
            'confirm_age' => true,
            'agree_terms' => true,
            'agree_privacy' => true,
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'user' => ['id', 'email', 'role'],
                    'token',
                ],
            ])
            ->assertJson([
                'success' => true,
                'data' => [
                    'user' => [
                        'email' => 'rider@example.com',
                        'role' => 'rider',
                    ],
                ],
            ]);

        $this->assertDatabaseHas('users', [
            'email' => 'rider@example.com',
            'role' => 'rider',
        ]);
    }

    public function test_user_can_login(): void
    {
        User::create([
            'email' => 'login@example.com',
            'password' => Hash::make('Password123!'),
            'role' => 'tourist',
            'account_status' => 'approved',
            'email_verified_at' => now(),
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'login@example.com',
            'password' => 'Password123!',
        ]);

        $response->assertOk()
            ->assertJsonStructure([
                'success',
                'message',
                'data' => [
                    'user' => ['id', 'email', 'role'],
                    'token',
                ],
            ])
            ->assertJson([
                'success' => true,
                'data' => [
                    'user' => [
                        'email' => 'login@example.com',
                    ],
                ],
            ]);
    }

    public function test_unverified_tourists_cannot_login_or_receive_a_token(): void
    {
        User::create([
            'email' => 'unverified@gmail.com',
            'password' => Hash::make('Password123!'),
            'role' => 'tourist',
            'account_status' => 'approved',
            'email_verified_at' => null,
        ]);

        $this->postJson('/api/login', [
            'email' => 'unverified@gmail.com',
            'password' => 'Password123!',
        ])->assertForbidden()
            ->assertJsonPath('email_verified', false)
            ->assertJsonPath('requires_verification', true);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_unverified_non_tourist_accounts_can_still_login(): void
    {
        User::create([
            'email' => 'owner@example.com',
            'password' => Hash::make('Password123!'),
            'role' => User::ROLE_BUSINESS_OWNER,
            'account_status' => User::ACCOUNT_STATUS_APPROVED,
            'email_verified_at' => null,
        ]);

        $this->postJson('/api/login', [
            'email' => 'owner@example.com',
            'password' => 'Password123!',
        ])->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_unverified_tourist_cannot_use_an_existing_api_token(): void
    {
        $user = User::create([
            'email' => 'legacy-unverified@gmail.com',
            'password' => Hash::make('Password123!'),
            'role' => 'tourist',
            'account_status' => 'approved',
            'email_verified_at' => null,
        ]);
        $token = $user->createToken('legacy-token')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/user')
            ->assertUnauthorized()
            ->assertJsonPath('requires_verification', true);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/logout')
            ->assertOk();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_user_cannot_login_with_invalid_credentials(): void
    {
        User::create([
            'email' => 'login@example.com',
            'password' => Hash::make('Password123!'),
            'role' => 'tourist',
            'account_status' => 'approved',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'login@example.com',
            'password' => 'WrongPassword!',
        ]);

        // One generic answer on 'email' for unknown email and wrong password
        // alike (no account enumeration, Stage 7 defect 1).
        $response->assertStatus(422)
            ->assertJsonValidationErrors(['email' => \App\Http\Requests\Auth\LoginRequest::FAILED_MESSAGE])
            ->assertJsonMissingValidationErrors('password');
    }

    public function test_user_can_logout(): void
    {
        $user = User::create([
            'email' => 'logout@example.com',
            'password' => Hash::make('Password123!'),
            'role' => 'tourist',
            'account_status' => 'approved',
        ]);

        $token = $user->createToken('api-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/logout');

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Logged out successfully.',
            ]);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_user_can_get_profile(): void
    {
        $user = User::create([
            'email' => 'profile@example.com',
            'password' => Hash::make('Password123!'),
            'role' => 'tourist',
            'account_status' => 'approved',
            'email_verified_at' => now(),
        ]);

        $token = $user->createToken('api-token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/user');

        $response->assertOk()
            ->assertJson([
                'success' => true,
                'data' => [
                    'email' => 'profile@example.com',
                    'role' => 'tourist',
                ],
            ]);
    }

    public function test_authenticated_routes_require_token(): void
    {
        $response = $this->getJson('/api/user');

        $response->assertStatus(401)
            ->assertJson([
                'message' => 'Unauthenticated.',
            ]);
    }
}
