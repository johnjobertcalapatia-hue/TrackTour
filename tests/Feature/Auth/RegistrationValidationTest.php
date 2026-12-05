<?php

namespace Tests\Feature\Auth;

use App\Models\Barangay;
use App\Models\Municipality;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Stage 3 registration rules (audit section 5): minimum ages, no future
 * birthdates, Philippine mobile format stored as 09XXXXXXXXX, and mobile
 * uniqueness: riders across every account, tourists and business owners only
 * within their own role.
 */
class RegistrationValidationTest extends TestCase
{
    use RefreshDatabase;

    private Municipality $bansud;

    private Barangay $poblacion;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->bansud = Municipality::create(['name' => 'Bansud', 'district' => '2nd District', 'province' => 'Oriental Mindoro']);
        $this->poblacion = Barangay::create(['municipality_id' => $this->bansud->id, 'name' => 'Poblacion']);
    }

    private function payload(string $role, array $overrides = []): array
    {
        $email = $overrides['email'] ?? match ($role) {
            'tourist' => 'juan@gmail.com',
            'business_owner' => 'maria@example.com',
            'rider' => 'pedro@example.com',
        };

        $base = [
            'role' => $role,
            'email' => $email,
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'mobile_number' => '09171234567',
        ];

        $base += match ($role) {
            'tourist' => ['first_name' => 'Juan', 'last_name' => 'Cruz', 'date_of_birth' => '2000-01-15'],
            'business_owner' => [
                'first_name' => 'Maria', 'last_name' => 'Santos', 'date_of_birth' => '1990-03-15',
                'sex' => User::SEX_OPTIONS[0], 'nationality' => 'Filipino',
                'municipality_id' => $this->bansud->id, 'barangay' => 'Poblacion', 'house_no_street' => 'Purok 2, Poblacion',
                'government_id_type' => User::GOVERNMENT_ID_TYPES[0], 'government_id_number' => 'PSN-1',
                'valid_id_front' => UploadedFile::fake()->image('front.png'),
                'selfie_holding_id' => UploadedFile::fake()->image('selfie.png'),
            ],
            'rider' => [
                'first_name' => 'Pedro', 'last_name' => 'Rider', 'date_of_birth' => '2000-01-15',
                'municipality_id' => $this->bansud->id, 'barangay_id' => $this->poblacion->id, 'house_no_street' => 'Purok 3, Rizal Street',
                'confirm_age' => true, 'agree_terms' => true, 'agree_privacy' => true,
            ],
        };

        $data = array_merge($base, $overrides);
        $data['otp_code'] ??= $this->registrationCode($data['email']);
        $data['mobile_otp_code'] ??= $this->mobileCode((string) \App\Support\PhilippineMobile::normalize((string) $data['mobile_number']));

        return $data;
    }

    private function existingAccount(string $role, string $mobile): User
    {
        $user = User::factory()->create(['role' => $role]);
        $user->profile()->create(['first_name' => 'Existing', 'last_name' => 'Person', 'mobile_number' => $mobile]);

        return $user;
    }

    public static function minimumAges(): array
    {
        return [
            'tourist 13' => ['tourist', 13],
            'business owner 18' => ['business_owner', 18],
            'rider 18' => ['rider', 18],
        ];
    }

    // ── Ages and birthdates ─────────────────────────────────────────────

    /** @dataProvider minimumAges */
    public function test_exactly_the_minimum_age_is_accepted(string $role, int $age): void
    {
        $this->postJson('/api/register', $this->payload($role, [
            'date_of_birth' => now()->subYears($age)->toDateString(),
        ]))->assertCreated();
    }

    /** @dataProvider minimumAges */
    public function test_one_day_short_of_the_minimum_age_is_rejected(string $role, int $age): void
    {
        $this->postJson('/api/register', $this->payload($role, [
            'date_of_birth' => now()->subYears($age)->addDay()->toDateString(),
        ]))->assertStatus(422)
            ->assertJsonPath('errors.date_of_birth.0', "You must be at least {$age} years old to register.");

        $this->assertDatabaseCount('users', 0);
    }

    /** @dataProvider minimumAges */
    public function test_a_future_birthdate_is_rejected(string $role): void
    {
        $this->postJson('/api/register', $this->payload($role, [
            'date_of_birth' => now()->addDay()->toDateString(),
        ]))->assertStatus(422)
            ->assertJsonPath('errors.date_of_birth.0', 'Birthdate cannot be in the future.');
    }

    /** @dataProvider minimumAges */
    public function test_birthdate_is_required_and_must_be_a_date(string $role): void
    {
        $this->postJson('/api/register', $this->payload($role, ['date_of_birth' => '']))
            ->assertStatus(422)->assertJsonValidationErrors('date_of_birth');
        $this->postJson('/api/register', $this->payload($role, ['date_of_birth' => 'not-a-date']))
            ->assertStatus(422)->assertJsonValidationErrors('date_of_birth');
    }

    // ── Mobile format ───────────────────────────────────────────────────

    /** @dataProvider minimumAges */
    public function test_a_non_philippine_mobile_number_is_rejected(string $role): void
    {
        foreach (['12345', '0817 123 4567', '+1 415 555 0100', '917123456', '091712345678'] as $bad) {
            $this->postJson('/api/register', $this->payload($role, ['mobile_number' => $bad]))
                ->assertStatus(422)
                ->assertJsonPath('errors.mobile_number.0', 'Enter a valid Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX).');
        }

        $this->assertDatabaseCount('users', 0);
    }

    /** @dataProvider minimumAges */
    public function test_a_plus63_number_with_separators_is_stored_as_09(string $role): void
    {
        $this->postJson('/api/register', $this->payload($role, ['mobile_number' => '+63 917-123-4567']))
            ->assertCreated();

        $this->assertSame('09171234567', UserProfile::first()->mobile_number);
    }

    // ── Mobile uniqueness ───────────────────────────────────────────────

    public function test_a_tourist_cannot_reuse_another_tourists_number_however_it_is_written(): void
    {
        $this->existingAccount(User::ROLE_TOURIST, '+639171234567');

        $this->postJson('/api/register', $this->payload('tourist', ['mobile_number' => '0917 123 4567']))
            ->assertStatus(422)
            ->assertJsonPath('errors.mobile_number.0', 'This mobile number is already registered.');
    }

    /**
     * One number, one account (user decision 2026-12-05): a number held by any
     * account, of any role, cannot sign up again for any role. Before, a
     * tourist and a business owner could share one number (D3, per role).
     *
     * @dataProvider signUpRoles
     */
    public function test_no_sign_up_may_use_a_number_held_by_any_account(string $role): void
    {
        $holders = [User::ROLE_TOURIST, User::ROLE_BUSINESS_OWNER, User::ROLE_RIDER, 'staff', User::ROLE_TOURISM_OFFICE, User::ROLE_BANSUD_TOURISM_OFFICE];
        foreach ($holders as $i => $holder) {
            $number = '0917123456'.$i;
            $this->existingAccount($holder, '+63'.substr($number, 1));

            $this->postJson('/api/register', $this->payload($role, ['mobile_number' => $number]))
                ->assertStatus(422)
                ->assertJsonPath('errors.mobile_number.0', 'This mobile number is already registered.');
        }
        $this->assertSame(count($holders), User::count(), 'no account was created');
    }

    public static function signUpRoles(): array
    {
        return ['tourist' => ['tourist'], 'business owner' => ['business_owner'], 'rider' => ['rider']];
    }

    public function test_a_business_owner_cannot_reuse_another_business_owners_number(): void
    {
        $this->existingAccount(User::ROLE_BUSINESS_OWNER, '0917-123-4567');

        $this->postJson('/api/register', $this->payload('business_owner'))
            ->assertStatus(422)
            ->assertJsonPath('errors.mobile_number.0', 'This mobile number is already registered.');
    }

    public function test_a_rider_cannot_use_a_number_held_by_any_account(): void
    {
        foreach ([User::ROLE_TOURIST, User::ROLE_BUSINESS_OWNER, User::ROLE_RIDER] as $i => $role) {
            $number = '0917123456'.$i;
            $this->existingAccount($role, '+63'.substr($number, 1));

            $this->postJson('/api/register', $this->payload('rider', ['mobile_number' => $number]))
                ->assertStatus(422)
                ->assertJsonPath('errors.mobile_number.0', 'This mobile number is already registered.');
        }
    }

    public function test_existing_duplicate_numbers_are_left_untouched(): void
    {
        $a = $this->existingAccount(User::ROLE_TOURIST, '09170000000');
        $b = $this->existingAccount(User::ROLE_TOURIST, '09170000000');

        $this->postJson('/api/register', $this->payload('tourist', ['mobile_number' => '09170000000']))->assertStatus(422);

        $this->assertSame('09170000000', $a->profile->fresh()->mobile_number);
        $this->assertSame('09170000000', $b->profile->fresh()->mobile_number);
        $this->assertSame(2, User::count());
    }

    // ── Municipality and barangay relationship ──────────────────────────

    public function test_barangays_must_belong_to_the_selected_municipality(): void
    {
        $gloria = Municipality::create(['name' => 'Gloria', 'district' => '2nd District', 'province' => 'Oriental Mindoro']);
        $malamig = Barangay::create(['municipality_id' => $gloria->id, 'name' => 'Malamig']);

        $this->postJson('/api/register', $this->payload('rider', ['barangay_id' => $malamig->id]))
            ->assertStatus(422)->assertJsonValidationErrors('barangay_id');
        $this->postJson('/api/register', $this->payload('business_owner', ['barangay' => 'Malamig']))
            ->assertStatus(422)->assertJsonValidationErrors('barangay');
    }

    // ── Names ───────────────────────────────────────────────────────────

    /** @dataProvider minimumAges */
    public function test_names_are_saved_with_a_capital_first_letter(string $role): void
    {
        $names = $role === 'rider'
            ? ['first_name' => 'juan carlos', 'last_name' => 'dela cruz']
            : ['first_name' => 'juan carlos', 'middle_name' => 'peña', 'last_name' => 'dela cruz-santos'];

        $this->postJson('/api/register', $this->payload($role, $names))->assertCreated();

        $profile = UserProfile::firstOrFail();
        $this->assertSame('Juan Carlos', $profile->first_name);
        $this->assertSame($role === 'rider' ? 'Dela Cruz' : 'Dela Cruz-Santos', $profile->last_name);
        if ($role !== 'rider') {
            $this->assertSame('Peña', $profile->middle_name);
        }
    }

    public function test_tourist_and_owner_names_must_be_letters(): void
    {
        foreach (['tourist', 'business_owner'] as $role) {
            $this->postJson('/api/register', $this->payload($role, ['first_name' => 'Juan2', 'last_name' => 'Cruz!']))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['first_name', 'last_name']);
        }

        $this->postJson('/api/register', $this->payload('tourist', ['first_name' => 'Ma.', 'last_name' => "O'Neil-Peña"]))
            ->assertCreated();
    }
}
