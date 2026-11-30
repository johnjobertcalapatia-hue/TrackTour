<?php

namespace Tests\Feature\Auth;

use App\Mail\EmailVerificationOtpMail;
use App\Models\Barangay;
use App\Models\Municipality;
use App\Models\User;
use App\Services\RegistrationEmailCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * Every self-registration (tourist, business owner, rider) must prove the
 * email with the code sent by /api/auth/registration-code. Without the right
 * code nothing is written: no user, no profile, no uploaded ID.
 */
class RegistrationEmailCodeTest extends TestCase
{
    use RefreshDatabase;

    private Municipality $bansud;

    private Barangay $poblacion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bansud = Municipality::create(['name' => 'Bansud', 'district' => '2nd District', 'province' => 'Oriental Mindoro']);
        $this->poblacion = Barangay::create(['municipality_id' => $this->bansud->id, 'name' => 'Poblacion']);
    }

    private function codes(): RegistrationEmailCodeService
    {
        return app(RegistrationEmailCodeService::class);
    }

    private function tourist(string $code, string $email = 'juan@gmail.com'): array
    {
        return [
            'role' => User::ROLE_TOURIST,
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'date_of_birth' => '2000-01-15',
            'email' => $email,
            'mobile_number' => '09171234567',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'otp_code' => $code,
            'mobile_otp_code' => $this->mobileCode('09171234567'),
        ];
    }

    private function owner(string $code, string $email = 'maria@example.com'): array
    {
        return [
            'role' => User::ROLE_BUSINESS_OWNER,
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'date_of_birth' => '1990-03-15',
            'sex' => User::SEX_OPTIONS[0],
            'nationality' => 'Filipino',
            'email' => $email,
            'mobile_number' => '09181234567',
            'municipality_id' => $this->bansud->id,
            'barangay' => 'Poblacion',
            'house_no_street' => 'Poblacion, Bansud, Purok 2',
            'government_id_type' => User::GOVERNMENT_ID_TYPES[0],
            'government_id_number' => 'PSN-1234',
            'valid_id_front' => UploadedFile::fake()->image('front.png'),
            'selfie_holding_id' => UploadedFile::fake()->image('selfie.png'),
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'otp_code' => $code,
            'mobile_otp_code' => $this->mobileCode('09181234567'),
        ];
    }

    private function rider(string $code, string $email = 'pedro@example.com'): array
    {
        return [
            'role' => User::ROLE_RIDER,
            'first_name' => 'Pedro',
            'last_name' => 'Rider',
            'date_of_birth' => '2000-01-15',
            'email' => $email,
            'mobile_number' => '09191234567',
            'municipality_id' => $this->bansud->id,
            'barangay_id' => $this->poblacion->id,
            'house_no_street' => 'Purok 3, Rizal Street',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'confirm_age' => true,
            'agree_terms' => true,
            'agree_privacy' => true,
            'otp_code' => $code,
            'mobile_otp_code' => $this->mobileCode('09191234567'),
        ];
    }

    public static function roles(): array
    {
        return [
            'tourist' => ['tourist', 'juan@gmail.com'],
            'business owner' => ['owner', 'maria@example.com'],
            'rider' => ['rider', 'pedro@example.com'],
        ];
    }

    // ── Sending the code ────────────────────────────────────────────────

    public function test_sending_a_code_emails_it_and_saves_no_account(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/auth/registration-code', ['email' => '  Juan@GMAIL.com ', 'role' => 'tourist'])
            ->assertOk()
            ->assertJsonPath('data.email', 'juan@gmail.com')
            ->assertJsonPath('data.retry_after', RegistrationEmailCodeService::RESEND_COOLDOWN_SECONDS);

        $sent = null;
        Mail::assertSent(EmailVerificationOtpMail::class, function (EmailVerificationOtpMail $mail) use (&$sent) {
            $sent = $mail->otp;

            return $mail->hasTo('juan@gmail.com');
        });
        $this->assertMatchesRegularExpression('/^\d{6}$/', $sent);
        $this->assertStringNotContainsString($sent, $response->getContent());
        $this->assertDatabaseCount('users', 0);

        // The emailed code is what creates the account.
        $this->postJson('/api/register', $this->tourist($sent))->assertCreated();
    }

    public function test_a_registered_email_gets_no_code(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'taken@gmail.com']);

        $this->postJson('/api/auth/registration-code', ['email' => 'Taken@gmail.com', 'role' => 'tourist'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        Mail::assertNothingSent();
    }

    public function test_tourists_need_a_gmail_address_and_the_role_must_be_registrable(): void
    {
        Mail::fake();

        $this->postJson('/api/auth/registration-code', ['email' => 'juan@example.com', 'role' => 'tourist'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
        $this->postJson('/api/auth/registration-code', ['email' => 'admin@example.com', 'role' => 'bansud_tourism_office'])
            ->assertStatus(422)->assertJsonValidationErrors('role');
        $this->postJson('/api/auth/registration-code', ['email' => 'owner@example.com', 'role' => 'business_owner'])
            ->assertOk();

        Mail::assertSent(EmailVerificationOtpMail::class, 1);
    }

    public function test_only_one_code_is_emailed_during_the_cooldown(): void
    {
        Mail::fake();

        $this->postJson('/api/auth/registration-code', ['email' => 'juan@gmail.com', 'role' => 'tourist'])->assertOk();
        $this->postJson('/api/auth/registration-code', ['email' => 'juan@gmail.com', 'role' => 'tourist'])
            ->assertOk()
            ->assertJson(fn ($json) => $json->where('data.retry_after', fn ($s) => $s > 0 && $s <= 60)->etc());

        Mail::assertSent(EmailVerificationOtpMail::class, 1);
    }

    public function test_a_code_that_cannot_be_emailed_answers_503_and_is_not_kept(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new TransportException('SMTP unavailable'));

        $this->postJson('/api/auth/registration-code', ['email' => 'juan@gmail.com', 'role' => 'tourist'])
            ->assertStatus(503);

        $this->assertDatabaseCount('users', 0);
        // No live code was left behind: registration with any code fails.
        $this->postJson('/api/register', $this->tourist('123456'))
            ->assertStatus(422)->assertJsonValidationErrors('otp_code');
    }

    // ── Registration needs the code, for every role ─────────────────────

    /** @dataProvider roles */
    public function test_registration_without_a_code_saves_nothing(string $role, string $email): void
    {
        Storage::fake('local');
        $payload = $this->{$role}('');
        unset($payload['otp_code']);

        $this->postJson('/api/register', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('otp_code');

        $this->assertDatabaseMissing('users', ['email' => $email]);
        $this->assertDatabaseCount('user_profiles', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /** @dataProvider roles */
    public function test_registration_with_a_wrong_code_saves_nothing(string $role, string $email): void
    {
        Storage::fake('local');
        $code = $this->registrationCode($email);
        $wrong = $code === '000000' ? '111111' : '000000';

        $this->postJson('/api/register', $this->{$role}($wrong))
            ->assertStatus(422)
            ->assertJsonValidationErrors('otp_code');

        $this->assertDatabaseMissing('users', ['email' => $email]);
        $this->assertDatabaseCount('user_profiles', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /** @dataProvider roles */
    public function test_the_right_code_creates_a_verified_signed_in_account_once(string $role, string $email): void
    {
        Storage::fake('local');
        $code = $this->registrationCode($email);

        $this->postJson('/api/register', $this->{$role}($code))
            ->assertCreated()
            ->assertJsonStructure(['data' => ['user' => ['id', 'email', 'email_verified_at'], 'token']]);

        $user = User::where('email', $email)->firstOrFail();
        $this->assertNotNull($user->email_verified_at);
        $this->assertNotNull($user->profile);

        // Single use: the same code cannot be used again.
        $this->assertFalse($this->codes()->verify($email, $code));
    }

    public function test_business_owner_id_photos_are_stored_only_for_the_created_account(): void
    {
        Storage::fake('local');

        $this->postJson('/api/register', $this->owner($this->registrationCode('maria@example.com')))->assertCreated();

        $kyc = User::where('email', 'maria@example.com')->firstOrFail()->kyc;
        Storage::disk('local')->assertExists($kyc->valid_id_front);
        Storage::disk('local')->assertExists($kyc->selfie_holding_id);
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    public function test_a_code_sent_to_another_email_cannot_register_this_one(): void
    {
        $code = $this->registrationCode('someone-else@gmail.com');

        $this->postJson('/api/register', $this->tourist($code, 'juan@gmail.com'))
            ->assertStatus(422)->assertJsonValidationErrors('otp_code');

        $this->assertDatabaseCount('users', 0);
        $this->assertTrue($this->codes()->verify('someone-else@gmail.com', $code));
    }

    public function test_a_form_mistake_does_not_burn_the_code(): void
    {
        $code = $this->registrationCode('pedro@example.com');

        $this->postJson('/api/register', array_merge($this->rider($code), ['barangay_id' => 999999]))
            ->assertStatus(422)->assertJsonValidationErrors('barangay_id');

        $this->assertDatabaseCount('users', 0);
        $this->postJson('/api/register', $this->rider($code))->assertCreated();
    }

    public function test_the_verify_endpoint_checks_without_consuming(): void
    {
        $code = $this->registrationCode('juan@gmail.com');

        $this->postJson('/api/auth/registration-code/verify', ['email' => 'juan@gmail.com', 'otp_code' => $code])->assertOk();
        $this->postJson('/api/register', $this->tourist($code))->assertCreated();
    }

    // ── Attempt limit ───────────────────────────────────────────────────

    public function test_five_wrong_codes_lock_the_email_and_refuse_even_the_right_code(): void
    {
        Mail::fake();
        $code = $this->registrationCode('juan@gmail.com');
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = RegistrationEmailCodeService::MAX_ATTEMPTS - 1; $i >= 1; $i--) {
            $this->postJson('/api/auth/registration-code/verify', ['email' => 'juan@gmail.com', 'otp_code' => $wrong])
                ->assertStatus(422)
                ->assertJsonPath('attempts_remaining', $i);
        }
        $this->postJson('/api/auth/registration-code/verify', ['email' => 'juan@gmail.com', 'otp_code' => $wrong])
            ->assertStatus(429);

        $this->postJson('/api/register', $this->tourist($code))->assertStatus(429);
        $this->postJson('/api/auth/registration-code', ['email' => 'juan@gmail.com', 'role' => 'tourist'])->assertStatus(429);
        $this->assertDatabaseCount('users', 0);
        Mail::assertNothingSent();

        // The lock lifts after the lockout window; the old code stays dead.
        $this->travel(RegistrationEmailCodeService::LOCKOUT_MINUTES + 1)->minutes();
        $this->postJson('/api/register', $this->tourist($code))->assertStatus(422);
        $this->postJson('/api/register', $this->tourist($this->registrationCode('juan@gmail.com')))->assertCreated();
    }

    public function test_the_fifth_wrong_code_at_registration_answers_with_the_lock_at_once(): void
    {
        // F2: the attempt that triggers the lock says "locked", not "invalid".
        $code = $this->registrationCode('juan@gmail.com');
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 1; $i < RegistrationEmailCodeService::MAX_ATTEMPTS; $i++) {
            $this->postJson('/api/register', $this->tourist($wrong))
                ->assertStatus(422)->assertJsonValidationErrors('otp_code');
        }
        $this->postJson('/api/register', $this->tourist($wrong))
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many failed attempts. Please try again in 15 minute(s).')
            ->assertJsonPath('retry_after', RegistrationEmailCodeService::LOCKOUT_MINUTES * 60);
        $this->assertDatabaseCount('users', 0);

        // An address with no live code still gets the plain "invalid" reply:
        // the lock is per address and only follows wrong guesses at a code.
        $this->postJson('/api/register', $this->tourist('000000', 'nobody@gmail.com'))
            ->assertStatus(422)->assertJsonValidationErrors('otp_code');
    }

    public function test_a_code_expires(): void
    {
        $code = $this->registrationCode('juan@gmail.com');
        $this->travel(RegistrationEmailCodeService::TTL_MINUTES + 1)->minutes();

        $this->postJson('/api/register', $this->tourist($code))
            ->assertStatus(422)->assertJsonValidationErrors('otp_code');
        $this->assertDatabaseCount('users', 0);
    }

    // ── Guesses without a live code (Stage 3, audit S4) ─────────────────

    public function test_guesses_against_an_address_with_no_code_do_not_lock_it(): void
    {
        Mail::fake();

        for ($i = 0; $i < RegistrationEmailCodeService::MAX_ATTEMPTS + 1; $i++) {
            $this->postJson('/api/auth/registration-code/verify', ['email' => 'juan@gmail.com', 'otp_code' => '123456'])
                ->assertStatus(422)
                ->assertJsonPath('errors.otp_code.0', 'This code has expired or was never sent. Request a new code.')
                ->assertJsonMissingPath('attempts_remaining');
            $this->travel(7)->seconds(); // stay under the per-IP route limit
        }
        for ($i = 0; $i < RegistrationEmailCodeService::MAX_ATTEMPTS + 1; $i++) {
            $this->postJson('/api/register', $this->tourist('123456'))->assertStatus(422);
            $this->travel(7)->seconds();
        }

        $this->assertFalse($this->codes()->isLockedOut('juan@gmail.com'));
        // The owner can still get a code and register.
        $this->postJson('/api/auth/registration-code', ['email' => 'juan@gmail.com', 'role' => 'tourist'])->assertOk();
    }

    public function test_guesses_still_count_while_a_code_is_live(): void
    {
        $code = $this->registrationCode('juan@gmail.com');
        $wrong = $code === '000000' ? '111111' : '000000';

        $this->postJson('/api/auth/registration-code/verify', ['email' => 'juan@gmail.com', 'otp_code' => $wrong])
            ->assertStatus(422)
            ->assertJsonPath('attempts_remaining', RegistrationEmailCodeService::MAX_ATTEMPTS - 1);
    }

    // ── Resend replaces the old code ────────────────────────────────────

    public function test_a_resent_code_replaces_the_previous_one(): void
    {
        Mail::fake();

        $this->postJson('/api/auth/registration-code', ['email' => 'juan@gmail.com', 'role' => 'tourist'])->assertOk();
        $this->travel(RegistrationEmailCodeService::RESEND_COOLDOWN_SECONDS + 1)->seconds();
        $this->postJson('/api/auth/registration-code', ['email' => 'juan@gmail.com', 'role' => 'tourist'])->assertOk();

        $sent = Mail::sent(EmailVerificationOtpMail::class)->map(fn (EmailVerificationOtpMail $mail) => $mail->otp)->values();
        $this->assertCount(2, $sent);
        [$first, $second] = [$sent[0], $sent[1]];

        if ($first !== $second) {
            $this->postJson('/api/register', $this->tourist($first))->assertStatus(422)->assertJsonValidationErrors('otp_code');
        }
        $this->postJson('/api/register', $this->tourist($second))->assertCreated();
    }

    // ── Sending limits (audit S5) ───────────────────────────────────────

    public function test_one_address_gets_at_most_five_codes_a_day(): void
    {
        Mail::fake();

        for ($i = 0; $i < RegistrationEmailCodeService::DAILY_SENDS_PER_EMAIL; $i++) {
            $this->postJson('/api/auth/registration-code', ['email' => 'juan@gmail.com', 'role' => 'tourist'])->assertOk();
            $this->travel(RegistrationEmailCodeService::RESEND_COOLDOWN_SECONDS + 1)->seconds();
        }

        $this->postJson('/api/auth/registration-code', ['email' => 'juan@gmail.com', 'role' => 'tourist'])
            ->assertStatus(429)
            ->assertJson(fn ($json) => $json->where('retry_after', fn ($s) => $s > 0)->etc());
        Mail::assertSent(EmailVerificationOtpMail::class, RegistrationEmailCodeService::DAILY_SENDS_PER_EMAIL);

        // The cap resets after a day.
        $this->travel(1)->days();
        $this->postJson('/api/auth/registration-code', ['email' => 'juan@gmail.com', 'role' => 'tourist'])->assertOk();
    }

    public function test_one_ip_gets_at_most_twenty_codes_a_day(): void
    {
        Mail::fake();

        for ($i = 0; $i < RegistrationEmailCodeService::DAILY_SENDS_PER_IP; $i++) {
            $this->postJson('/api/auth/registration-code', ['email' => "person{$i}@gmail.com", 'role' => 'tourist'])->assertOk();
            $this->travel(13)->seconds(); // stay under the 5-per-minute route limit
        }

        $this->postJson('/api/auth/registration-code', ['email' => 'one-more@gmail.com', 'role' => 'tourist'])->assertStatus(429);
        Mail::assertSent(EmailVerificationOtpMail::class, RegistrationEmailCodeService::DAILY_SENDS_PER_IP);
    }

    public function test_a_cooldown_reply_does_not_count_toward_the_daily_cap(): void
    {
        Mail::fake();

        $this->postJson('/api/auth/registration-code', ['email' => 'juan@gmail.com', 'role' => 'tourist'])->assertOk();
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/registration-code', ['email' => 'juan@gmail.com', 'role' => 'tourist'])->assertOk();
        }
        $this->travel(1)->minutes();
        for ($i = 0; $i < RegistrationEmailCodeService::DAILY_SENDS_PER_EMAIL - 1; $i++) {
            $this->travel(RegistrationEmailCodeService::RESEND_COOLDOWN_SECONDS + 1)->seconds();
            $this->postJson('/api/auth/registration-code', ['email' => 'juan@gmail.com', 'role' => 'tourist'])->assertOk();
        }

        Mail::assertSent(EmailVerificationOtpMail::class, RegistrationEmailCodeService::DAILY_SENDS_PER_EMAIL);
    }

    public function test_registration_is_limited_to_ten_requests_a_minute_per_ip(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/register', $this->tourist('123456'))->assertStatus(422);
        }

        $this->postJson('/api/register', $this->tourist('123456'))->assertStatus(429);
        $this->assertDatabaseCount('users', 0);
    }

    // ── Database cache store: locking and single use (audit section 7) ──

    /**
     * The tests otherwise use the array cache; production uses the database
     * store, whose locks live in cache_locks. Holding the code's lock stands in
     * for a second request that is mid-way through registering.
     */
    public function test_on_the_database_cache_a_held_lock_blocks_a_concurrent_registration(): void
    {
        $this->useDatabaseCache();
        $code = $this->registrationCode('juan@gmail.com');

        // Same key format as RegistrationEmailCodeService::verifyAndConsume().
        $lock = Cache::lock('registration-code:'.hash('sha256', 'juan@gmail.com').':lock', 10);
        $this->assertTrue($lock->get());
        // Really on the database store: the code and the lock are rows.
        $this->assertGreaterThan(0, \Illuminate\Support\Facades\DB::table('cache')->count());
        $this->assertDatabaseCount('cache_locks', 1);

        $this->postJson('/api/register', $this->tourist($code))
            ->assertStatus(422)->assertJsonValidationErrors('otp_code');
        $this->assertDatabaseCount('users', 0);
        $this->assertTrue($this->codes()->hasActiveCode('juan@gmail.com'), 'a blocked attempt leaves the code alone');

        $lock->release();

        $this->postJson('/api/register', $this->tourist($code))->assertCreated();
        $this->postJson('/api/register', $this->tourist($code, 'juan2@gmail.com'))->assertStatus(422);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('cache_locks', 0);
    }

    public function test_on_the_database_cache_a_code_is_consumed_once(): void
    {
        $this->useDatabaseCache();
        $code = $this->registrationCode('juan@gmail.com');
        $this->assertGreaterThan(0, \Illuminate\Support\Facades\DB::table('cache')->count());

        $this->assertTrue($this->codes()->verifyAndConsume('juan@gmail.com', $code));
        $this->assertFalse($this->codes()->verifyAndConsume('juan@gmail.com', $code));
        $this->assertFalse($this->codes()->hasActiveCode('juan@gmail.com'));
    }

    private function useDatabaseCache(): void
    {
        config(['cache.default' => 'database']);
        Cache::forgetDriver('database');
        Cache::setDefaultDriver('database');
    }

    // ── Legacy web routes are gone (audit S1) ───────────────────────────

    public function test_the_legacy_web_registration_endpoints_are_removed(): void
    {
        $this->post('/register', $this->tourist($this->registrationCode('juan@gmail.com')))->assertStatus(405);
        $this->post('/register/save-step', ['data' => ['a' => 'b']])->assertNotFound();
        $this->post('/register/check-unique', ['field' => 'email', 'value' => 'x@gmail.com'])->assertNotFound();
        $this->get('/register/session-data')->assertNotFound();

        $this->assertDatabaseCount('users', 0);
        $this->assertGuest();
        // The sign-up page link still works.
        $this->get('/register')->assertRedirect(config('app.frontend_url').'/register');
    }
}
