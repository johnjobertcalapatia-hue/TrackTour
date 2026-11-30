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
 * The shared sign-up address form (business owner and rider): province and
 * municipality from the database, barangay from the municipality, "House No.,
 * Street/Sitio/Purok" in house_no_street (no locality repeated in it), and a
 * typed 4-digit ZIP code (no verified ZIP list exists yet).
 */
class RegistrationAddressTest extends TestCase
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

    private function rider(array $overrides = []): array
    {
        return array_merge([
            'role' => User::ROLE_RIDER,
            'first_name' => 'Pedro',
            'last_name' => 'Rider',
            'date_of_birth' => '2000-01-15',
            'email' => 'pedro@example.com',
            'mobile_number' => '09191234567',
            'municipality_id' => $this->bansud->id,
            'barangay_id' => $this->poblacion->id,
            'house_no_street' => '12, Purok 3',
            'zip_code' => '5210',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'confirm_age' => true,
            'agree_terms' => true,
            'agree_privacy' => true,
            'otp_code' => $this->registrationCode('pedro@example.com'),
            'mobile_otp_code' => $this->mobileCode('09191234567'),
        ], $overrides);
    }

    private function owner(array $overrides = []): array
    {
        return array_merge([
            'role' => User::ROLE_BUSINESS_OWNER,
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'date_of_birth' => '1990-03-15',
            'sex' => User::SEX_OPTIONS[0],
            'nationality' => 'Filipino',
            'email' => 'maria@example.com',
            'mobile_number' => '09181234567',
            'municipality_id' => $this->bansud->id,
            'barangay' => 'Poblacion',
            'house_no_street' => 'Sitio Malinis',
            'government_id_type' => User::GOVERNMENT_ID_TYPES[0],
            'government_id_number' => 'PSN-1234',
            'valid_id_front' => UploadedFile::fake()->image('front.png'),
            'selfie_holding_id' => UploadedFile::fake()->image('selfie.png'),
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'otp_code' => $this->registrationCode('maria@example.com'),
            'mobile_otp_code' => $this->mobileCode('09181234567'),
        ], $overrides);
    }

    public function test_the_municipality_list_gives_each_town_its_province(): void
    {
        $this->getJson('/api/municipalities')->assertOk()
            ->assertJsonPath('data.0.name', 'Bansud')
            ->assertJsonPath('data.0.province', 'Oriental Mindoro')
            ->assertJsonPath('data.0.barangays.0.name', 'Poblacion');
    }

    public function test_a_rider_saves_the_street_and_zip_exactly_as_sent(): void
    {
        $this->postJson('/api/register', $this->rider())->assertCreated();

        $profile = UserProfile::firstOrFail();
        $this->assertSame('12, Purok 3', $profile->house_no_street, 'no barangay or town added to the street');
        $this->assertSame('5210', $profile->zip_code);
        $this->assertSame($this->poblacion->id, $profile->barangay_id);
        $this->assertSame($this->bansud->id, $profile->municipality_id);
    }

    public function test_a_rider_needs_a_street_and_the_zip_is_optional(): void
    {
        $this->postJson('/api/register', $this->rider(['house_no_street' => '']))
            ->assertStatus(422)->assertJsonPath('errors.house_no_street.0', 'Street, sitio or purok is required.');
        $this->assertDatabaseCount('users', 0);

        $this->postJson('/api/register', $this->rider(['zip_code' => null]))->assertCreated();
        $this->assertNull(UserProfile::firstOrFail()->zip_code);
    }

    public function test_the_zip_must_be_four_digits_for_both_roles(): void
    {
        foreach (['521', '52100', 'abcd', '52 10'] as $bad) {
            $this->postJson('/api/register', $this->rider(['zip_code' => $bad]))
                ->assertStatus(422)->assertJsonPath('errors.zip_code.0', 'Enter a 4-digit ZIP code.');
            $this->postJson('/api/register', $this->owner(['zip_code' => $bad]))
                ->assertStatus(422)->assertJsonValidationErrors('zip_code');
        }
        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_business_owner_saves_the_street_and_zip_exactly_as_sent(): void
    {
        $this->postJson('/api/register', $this->owner(['zip_code' => '5210']))->assertCreated();

        $profile = UserProfile::firstOrFail();
        $this->assertSame('Sitio Malinis', $profile->house_no_street);
        $this->assertSame('5210', $profile->zip_code);
        $this->assertSame($this->poblacion->id, $profile->barangay_id);
    }
}
