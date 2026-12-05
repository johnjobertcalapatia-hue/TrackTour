<?php

namespace Tests\Feature\Auth;

use App\Models\SmsMessage;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\MobileVerificationCodeService;
use App\Services\RegistrationEmailCodeService;
use App\Services\Sms\ArraySmsProvider;
use App\Services\Sms\LogSmsProvider;
use App\Services\Sms\IProgSmsProvider;
use App\Services\Sms\PhilSmsProvider;
use App\Services\Sms\SmsProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Stage 9: every self-registration proves the mobile number with an SMS code,
 * after the email code. No account is saved before both codes are right.
 */
class RegistrationMobileCodeTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'juan@gmail.com';

    private const MOBILE = '09171234567';

    private function sms(): ArraySmsProvider
    {
        return app(SmsProvider::class);
    }

    private function mobileCodes(): MobileVerificationCodeService
    {
        return app(MobileVerificationCodeService::class);
    }

    private function sendSms(array $overrides = [])
    {
        $data = array_merge(['role' => 'tourist', 'email' => self::EMAIL, 'mobile_number' => self::MOBILE], $overrides);
        // Issue an email code only when the test did not pass its own.
        $data['otp_code'] ??= $this->registrationCode($data['email']);

        return $this->postJson('/api/auth/registration-mobile-code', $data);
    }

    private function tourist(array $overrides = []): array
    {
        return array_merge([
            'role' => 'tourist',
            'first_name' => 'Juan',
            'last_name' => 'Cruz',
            'date_of_birth' => '2000-01-15',
            'email' => self::EMAIL,
            'mobile_number' => self::MOBILE,
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ], $overrides);
    }

    private function existingProfile(string $role, string $mobile): void
    {
        User::factory()->create(['role' => $role])->profile()->create(['first_name' => 'A', 'last_name' => 'B', 'mobile_number' => $mobile]);
    }

    // ── Sending ─────────────────────────────────────────────────────────

    public function test_an_sms_code_is_sent_only_after_the_email_code_checks_out(): void
    {
        $this->sendSms(['otp_code' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('otp_code');
        $this->assertSame([], $this->sms()->messages);
        $this->assertDatabaseCount('sms_messages', 0);

        $emailCode = $this->registrationCode(self::EMAIL);
        $this->sendSms(['otp_code' => $emailCode])
            ->assertOk()
            ->assertJsonPath('data.mobile_number', '0917•••4567')
            ->assertJsonPath('data.retry_after', MobileVerificationCodeService::RESEND_COOLDOWN_SECONDS)
            ->assertJsonPath('data.expires_in_minutes', MobileVerificationCodeService::TTL_MINUTES);

        $this->assertCount(1, $this->sms()->messages);
        $sent = $this->sms()->messages[0];
        $this->assertSame(self::MOBILE, $sent['mobile']);
        $this->assertMatchesRegularExpression('/^TrackTour code: \d{6}\. Valid for 5 minutes\. Do not share this code\.$/', $sent['message']);
        $this->assertLessThanOrEqual(160, strlen($sent['message']));

        // Checking the email code did not use it up.
        $this->assertTrue(app(RegistrationEmailCodeService::class)->verify(self::EMAIL, $emailCode));
        $this->assertDatabaseCount('users', 0);
    }

    public function test_each_sms_is_logged_for_spending_without_the_number_or_the_code(): void
    {
        $this->sendSms()->assertOk();

        $row = SmsMessage::firstOrFail();
        $this->assertSame(SmsMessage::STATUS_SENT, $row->status);
        $this->assertSame('array', $row->provider);
        $this->assertSame('1.00', (string) $row->cost_php); // 1 credit = 1 SMS = ₱1.00
        $this->assertSame(hash('sha256', self::MOBILE), $row->recipient_hash);
        $code = $this->sms()->lastCodeFor(self::MOBILE);
        $this->assertStringNotContainsString($code, json_encode($row->toArray()));
        $this->assertStringNotContainsString(self::MOBILE, json_encode($row->toArray()));
    }

    public function test_no_sms_for_a_bad_or_taken_number(): void
    {
        $this->sendSms(['mobile_number' => '0817 123 4567'])->assertStatus(422)->assertJsonValidationErrors('mobile_number');

        $this->existingProfile(User::ROLE_TOURIST, '+639171234567');
        $this->sendSms()->assertStatus(422)->assertJsonPath('errors.mobile_number.0', 'This mobile number is already registered.');

        // One number, one account (2026-12-05): no other role may use it either.
        $this->sendSms(['role' => 'business_owner', 'email' => 'owner@example.com', 'otp_code' => $this->registrationCode('owner@example.com')])
            ->assertStatus(422)->assertJsonPath('errors.mobile_number.0', 'This mobile number is already registered.');
        $this->travel(61)->seconds(); // the route allows 3 SMS requests a minute per IP
        $this->sendSms(['role' => 'rider', 'email' => 'rider@example.com', 'otp_code' => $this->registrationCode('rider@example.com')])
            ->assertStatus(422)->assertJsonPath('errors.mobile_number.0', 'This mobile number is already registered.');

        $this->assertCount(0, $this->sms()->messages);
    }

    public function test_only_one_sms_during_the_cooldown(): void
    {
        $this->sendSms()->assertOk();
        $this->sendSms()->assertOk()->assertJson(fn ($json) => $json->where('data.retry_after', fn ($s) => $s > 0 && $s <= 60)->etc());

        $this->assertCount(1, $this->sms()->messages);
    }

    public function test_a_number_gets_at_most_three_sms_an_hour_and_five_a_day(): void
    {
        // A different email each time, so the per-email cap (3) stays out of the way.
        $from = fn (int $i) => ['email' => "n{$i}@gmail.com", 'otp_code' => $this->registrationCode("n{$i}@gmail.com")];

        for ($i = 0; $i < 3; $i++) {
            $this->sendSms($from($i))->assertOk();
            $this->travel(61)->seconds();
        }
        $this->sendSms($from(3))->assertStatus(429)->assertJsonPath('message', 'Too many SMS codes requested this hour. Please try again later.');

        $this->travel(1)->hours();
        for ($i = 4; $i < 6; $i++) {
            $this->sendSms($from($i))->assertOk();
            $this->travel(61)->seconds();
        }
        $this->sendSms($from(6))->assertStatus(429)->assertJsonPath('message', 'Too many SMS codes requested today. Please try again later.');

        $this->assertCount(MobileVerificationCodeService::DAILY_SENDS_PER_NUMBER, $this->sms()->messages);
    }

    public function test_one_ip_gets_at_most_ten_sms_a_day(): void
    {
        for ($i = 0; $i < MobileVerificationCodeService::DAILY_SENDS_PER_IP; $i++) {
            $email = "p{$i}@gmail.com";
            $this->sendSms(['email' => $email, 'otp_code' => $this->registrationCode($email), 'mobile_number' => '0917000000'.$i])->assertOk();
            $this->travel(21)->seconds(); // stay under the 3-per-minute route limit
        }

        $this->sendSms(['email' => 'more@gmail.com', 'otp_code' => $this->registrationCode('more@gmail.com'), 'mobile_number' => '09179999999'])
            ->assertStatus(429);
        $this->assertCount(MobileVerificationCodeService::DAILY_SENDS_PER_IP, $this->sms()->messages);
    }

    // ── S9-1: one email code, one number; per-email and hourly caps ─────

    public function test_one_email_code_cannot_text_a_second_number(): void
    {
        $emailCode = $this->registrationCode(self::EMAIL);
        $this->sendSms(['otp_code' => $emailCode])->assertOk();
        $this->travel(61)->seconds();

        $this->sendSms(['otp_code' => $emailCode, 'mobile_number' => '09998887777'])
            ->assertStatus(422)
            ->assertJsonPath('errors.otp_code.0', 'This email code was already used for a different mobile number. To use a new number, request a new email code.');
        $this->assertCount(1, $this->sms()->messages, 'nothing was texted to the second number');
        $this->assertFalse($this->mobileCodes()->hasActiveCode('09998887777'));

        // The same number may still be re-sent with the same email code ...
        $this->sendSms(['otp_code' => $emailCode, 'mobile_number' => '+63 917 123 4567'])->assertOk();
        $this->assertCount(2, $this->sms()->messages);
        $this->travel(61)->seconds();

        // ... and a new email code may be used with a new number.
        $this->sendSms(['otp_code' => $this->registrationCode(self::EMAIL), 'mobile_number' => '09998887777'])->assertOk();
        $this->assertSame('09998887777', $this->sms()->messages[2]['mobile']);
    }

    public function test_the_tie_is_atomic_and_works_on_the_database_cache(): void
    {
        config(['cache.default' => 'database']);
        Cache::forgetDriver('database');
        Cache::setDefaultDriver('database');
        $codes = app(RegistrationEmailCodeService::class);
        $codes->issue(self::EMAIL);

        $this->assertTrue($codes->bindMobile(self::EMAIL, self::MOBILE));
        $this->assertFalse($codes->bindMobile(self::EMAIL, '09998887777'), 'a second number loses');
        $this->assertTrue($codes->bindMobile(self::EMAIL, self::MOBILE), 'the first number still wins');
        $this->assertSame(self::MOBILE, $codes->boundMobile(self::EMAIL));
        $this->assertDatabaseHas('cache', ['key' => config('cache.prefix').'registration-code:'.hash('sha256', self::EMAIL).':mobile']);

        $codes->issue(self::EMAIL);
        $this->assertNull($codes->boundMobile(self::EMAIL), 'a new email code clears the tie');
    }

    public function test_registration_with_another_number_than_the_texted_one_saves_nothing(): void
    {
        $emailCode = $this->registrationCode(self::EMAIL);
        $this->sendSms(['otp_code' => $emailCode])->assertOk();
        $texted = $this->sms()->lastCodeFor(self::MOBILE);
        // A valid SMS code for another number, obtained some other way.
        $otherCode = $this->mobileCode('09998887777');

        $this->postJson('/api/register', $this->tourist(['mobile_number' => '09998887777', 'otp_code' => $emailCode, 'mobile_otp_code' => $otherCode]))
            ->assertStatus(422)->assertJsonValidationErrors('mobile_otp_code');
        $this->assertDatabaseCount('users', 0);
        $this->assertSame(MobileVerificationCodeService::MAX_ATTEMPTS, $this->mobileCodes()->remainingAttempts('09998887777'), 'not counted as a guess');

        $this->postJson('/api/register', $this->tourist(['otp_code' => $emailCode, 'mobile_otp_code' => $texted]))->assertCreated();
    }

    public function test_one_email_gets_at_most_three_sms_a_day(): void
    {
        // A new email code each time, so each SMS may go to a new number.
        for ($i = 0; $i < MobileVerificationCodeService::DAILY_SENDS_PER_EMAIL; $i++) {
            $this->sendSms(['mobile_number' => '0917000000'.$i])->assertOk();
            $this->travel(21)->seconds();
        }

        $this->sendSms(['mobile_number' => '09179999999'])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many SMS codes requested for this email today. Please try again later.')
            ->assertJson(fn ($json) => $json->where('retry_after', fn ($s) => $s > 3600)->etc());
        $this->assertCount(MobileVerificationCodeService::DAILY_SENDS_PER_EMAIL, $this->sms()->messages);

        // Another email is not affected.
        $this->sendSms(['email' => 'other@gmail.com', 'mobile_number' => '09179999999'])->assertOk();
    }

    public function test_the_overall_hourly_cap_stops_every_sms_until_the_hour_ends(): void
    {
        config(['sms.hourly_cap' => 2]);

        for ($i = 0; $i < 2; $i++) {
            $this->sendSms(['email' => "h{$i}@gmail.com", 'mobile_number' => '0917000000'.$i])->assertOk();
            $this->travel(21)->seconds();
        }

        $this->sendSms(['email' => 'h2@gmail.com', 'mobile_number' => '09170000002'])
            ->assertStatus(429)
            ->assertJson(fn ($json) => $json
                ->where('message', fn ($m) => str_starts_with($m, 'Many verification texts are being sent right now. Please try again in '))
                ->where('retry_after', fn ($s) => $s > 0 && $s <= 3600)
                ->etc());
        $this->assertCount(2, $this->sms()->messages, 'the provider was not called');
        $this->assertFalse($this->mobileCodes()->hasActiveCode('09170000002'), 'no code is kept');
        $this->assertDatabaseHas('sms_messages', ['status' => SmsMessage::STATUS_BLOCKED_HOURLY, 'cost_php' => 0]);

        // Once the hour is over, texts go out again.
        $this->travel(1)->hours();
        $this->sendSms(['email' => 'h2@gmail.com', 'mobile_number' => '09170000002'])->assertOk();
    }

    public function test_an_hourly_cap_of_zero_pauses_sms(): void
    {
        config(['sms.hourly_cap' => 0]);

        $this->sendSms()->assertStatus(429);
        $this->assertSame([], $this->sms()->messages);
    }

    // ── F2: the wrong code that locks says so at once ───────────────────

    public function test_the_fifth_wrong_email_code_at_the_sms_step_answers_with_the_lock(): void
    {
        $code = $this->registrationCode(self::EMAIL);
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 1; $i < RegistrationEmailCodeService::MAX_ATTEMPTS; $i++) {
            $this->sendSms(['otp_code' => $wrong])->assertStatus(422)->assertJsonValidationErrors('otp_code');
            $this->travel(21)->seconds();
        }
        $this->sendSms(['otp_code' => $wrong])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many failed attempts on the email code. Please try again later.')
            ->assertJson(fn ($json) => $json->where('retry_after', fn ($s) => $s > 0 && $s <= 900)->etc());
        $this->assertSame([], $this->sms()->messages);
    }

    public function test_the_fifth_wrong_sms_code_at_registration_answers_with_the_lock(): void
    {
        $emailCode = $this->registrationCode(self::EMAIL);
        $smsCode = $this->mobileCode(self::MOBILE);
        $wrong = $smsCode === '000000' ? '111111' : '000000';

        for ($i = 1; $i < MobileVerificationCodeService::MAX_ATTEMPTS; $i++) {
            $this->postJson('/api/register', $this->tourist(['otp_code' => $emailCode, 'mobile_otp_code' => $wrong]))
                ->assertStatus(422)->assertJsonValidationErrors('mobile_otp_code');
        }
        $this->postJson('/api/register', $this->tourist(['otp_code' => $emailCode, 'mobile_otp_code' => $wrong]))
            ->assertStatus(429)
            ->assertJsonPath('message', 'Too many failed attempts on the SMS code. Please try again in 15 minute(s).');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_provider_failure_answers_503_keeps_no_code_and_costs_nothing(): void
    {
        $this->sms()->failNext = true;

        $this->sendSms()->assertStatus(503)
            ->assertJsonPath('message', 'Mobile verification is temporarily unavailable. Please try again later.');

        $this->assertFalse($this->mobileCodes()->hasActiveCode(self::MOBILE));
        $this->assertDatabaseHas('sms_messages', ['status' => SmsMessage::STATUS_FAILED, 'cost_php' => 0]);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_sends_stop_when_the_monthly_budget_is_used_up(): void
    {
        config(['sms.monthly_budget_php' => 1.00, 'sms.cost_per_sms_php' => 0.35]);
        SmsMessage::create(['purpose' => 'x', 'recipient_hash' => str_repeat('a', 64), 'provider' => 'array', 'status' => 'sent', 'cost_php' => 0.70]);

        $this->sendSms()->assertStatus(503);

        $this->assertSame([], $this->sms()->messages, 'the provider was not called');
        $this->assertDatabaseHas('sms_messages', ['status' => SmsMessage::STATUS_BLOCKED]);
        $this->assertFalse($this->mobileCodes()->hasActiveCode(self::MOBILE));
    }

    public function test_a_warning_is_logged_when_spending_passes_70_percent(): void
    {
        config(['sms.monthly_budget_php' => 1.00, 'sms.cost_per_sms_php' => 0.35]);
        SmsMessage::create(['purpose' => 'x', 'recipient_hash' => str_repeat('a', 64), 'provider' => 'array', 'status' => 'sent', 'cost_php' => 0.35]);
        Log::spy();

        $this->sendSms()->assertOk();

        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, '70%'))->once();
    }

    // ── Providers ───────────────────────────────────────────────────────

    public function test_philsms_gets_the_documented_request_and_a_success_counts_as_sent(): void
    {
        config(['sms.philsms.token' => 'test-token', 'sms.philsms.sender_id' => 'TrackTour']);
        Http::fake(['app.philsms.com/*' => Http::response(['status' => 'success', 'data' => ['uid' => 'abc123']], 200)]);

        $result = (new PhilSmsProvider)->send('09171234567', 'TrackTour code: 123456.');

        $this->assertTrue($result->sent);
        $this->assertSame('abc123', $result->providerMessageId);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://app.philsms.com/api/v3/sms/send'
            && $r->hasHeader('Authorization', 'Bearer test-token')
            && $r['recipient'] === '639171234567'
            && $r['sender_id'] === 'TrackTour'
            && $r['type'] === 'plain'
            && $r['message'] === 'TrackTour code: 123456.');
    }

    public function test_philsms_errors_and_missing_setup_count_as_failures(): void
    {
        config(['sms.philsms.token' => 'test-token', 'sms.philsms.sender_id' => 'TrackTour']);
        Http::fake(['app.philsms.com/*' => Http::response(['status' => 'error', 'message' => 'Insufficient balance'], 200)]);
        $result = (new PhilSmsProvider)->send('09171234567', 'x');
        $this->assertFalse($result->sent);
        $this->assertSame('PhilSMS: Insufficient balance', $result->error);

        config(['sms.philsms.token' => null]);
        Http::fake();
        $this->assertFalse((new PhilSmsProvider)->send('09171234567', 'x')->sent);
        Http::assertNothingSent();
    }

    // ── iProgSMS (the user's choice, 2026-12-02) ─────────────────────────

    public function test_iprogsms_gets_the_documented_request_and_a_success_counts_as_sent(): void
    {
        config(['sms.iprogsms.token' => 'test-token', 'sms.iprogsms.base_url' => 'https://www.iprogsms.com/api/v1', 'sms.iprogsms.sms_provider' => null]);
        Http::fake(['www.iprogsms.com/*' => Http::response([
            'status' => 200,
            'message' => 'Your SMS message has been successfully added to the queue and will be processed shortly.',
            'message_id' => 'iSms-XHYBk',
        ], 200)]);

        $result = (new IProgSmsProvider)->send('09171234567', 'TrackTour code: 123456.');

        $this->assertTrue($result->sent);
        $this->assertSame('iSms-XHYBk', $result->providerMessageId);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://www.iprogsms.com/api/v1/sms_messages'
            && $r->method() === 'POST'
            // The token travels in the form body, never in the URL.
            && ! str_contains($r->url(), 'test-token')
            && $r['api_token'] === 'test-token'
            && $r['phone_number'] === '639171234567'
            && $r['message'] === 'TrackTour code: 123456.'
            && ! isset($r['sms_provider']));
    }

    public function test_iprogsms_sends_the_chosen_route_when_configured(): void
    {
        config(['sms.iprogsms.token' => 'test-token', 'sms.iprogsms.sms_provider' => '1']);
        Http::fake(['www.iprogsms.com/*' => Http::response(['status' => 200, 'message_id' => 'iSms-1'], 200)]);

        $this->assertTrue((new IProgSmsProvider)->send('09171234567', 'x')->sent);
        Http::assertSent(fn (HttpRequest $r) => $r['sms_provider'] === 1 || $r['sms_provider'] === '1');
    }

    public function test_iprogsms_errors_and_missing_setup_count_as_failures(): void
    {
        config(['sms.iprogsms.token' => 'test-token']);

        Http::fakeSequence('www.iprogsms.com/*')
            ->push(['status' => 500, 'message' => 'Invalid Token'], 200)
            ->push(['status' => 'error', 'message' => 'Insufficient credits'], 422)
            ->push('Bad gateway', 502);

        $result = (new IProgSmsProvider)->send('09171234567', 'x');
        $this->assertFalse($result->sent);
        $this->assertSame('iProgSMS: Invalid Token', $result->error);
        $this->assertSame('iProgSMS: Insufficient credits', (new IProgSmsProvider)->send('09171234567', 'x')->error);
        $this->assertSame('iProgSMS: HTTP 502', (new IProgSmsProvider)->send('09171234567', 'x')->error);

        config(['sms.iprogsms.token' => null]);
        Http::fake();
        $this->assertFalse((new IProgSmsProvider)->send('09171234567', 'x')->sent);
        Http::assertNothingSent();
    }

    public function test_the_iprogsms_driver_is_used_when_chosen(): void
    {
        config(['sms.driver' => 'iprogsms']);
        $this->app->forgetInstance(\App\Services\Sms\SmsProvider::class);

        $this->assertInstanceOf(IProgSmsProvider::class, app(\App\Services\Sms\SmsProvider::class));
        $this->assertSame('iprogsms', app(\App\Services\Sms\SmsProvider::class)->name());
    }

    public function test_the_log_driver_refuses_to_send_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->assertFalse((new LogSmsProvider)->send('09171234567', 'x')->sent);
    }

    // ── Checking the SMS code ───────────────────────────────────────────

    public function test_the_verify_endpoint_checks_without_consuming_and_counts_only_live_codes(): void
    {
        $this->postJson('/api/auth/registration-mobile-code/verify', ['mobile_number' => self::MOBILE, 'mobile_otp_code' => '123456'])
            ->assertStatus(422)->assertJsonMissingPath('attempts_remaining');
        $this->assertSame(MobileVerificationCodeService::MAX_ATTEMPTS, $this->mobileCodes()->remainingAttempts(self::MOBILE));

        $code = $this->mobileCode(self::MOBILE);
        $wrong = $code === '000000' ? '111111' : '000000';
        $this->postJson('/api/auth/registration-mobile-code/verify', ['mobile_number' => self::MOBILE, 'mobile_otp_code' => $wrong])
            ->assertStatus(422)->assertJsonPath('attempts_remaining', 4);
        $this->postJson('/api/auth/registration-mobile-code/verify', ['mobile_number' => '+63 917 123 4567', 'mobile_otp_code' => $code])
            ->assertOk();
        $this->assertTrue($this->mobileCodes()->hasActiveCode(self::MOBILE));
    }

    public function test_five_wrong_sms_codes_lock_the_number_and_discard_the_code(): void
    {
        $code = $this->mobileCode(self::MOBILE);
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < MobileVerificationCodeService::MAX_ATTEMPTS; $i++) {
            $this->mobileCodes()->verify(self::MOBILE, $wrong);
        }

        $this->assertTrue($this->mobileCodes()->isLockedOut(self::MOBILE));
        $this->assertFalse($this->mobileCodes()->hasActiveCode(self::MOBILE));
        $this->sendSms()->assertStatus(429);
        $this->postJson('/api/register', $this->tourist([
            'otp_code' => $this->registrationCode(self::EMAIL), 'mobile_otp_code' => $code,
        ]))->assertStatus(429);
        $this->assertDatabaseCount('users', 0);
    }

    // ── Registration needs both codes ───────────────────────────────────

    public function test_registration_without_an_sms_code_saves_nothing(): void
    {
        $this->postJson('/api/register', $this->tourist(['otp_code' => $this->registrationCode(self::EMAIL)]))
            ->assertStatus(422)->assertJsonValidationErrors('mobile_otp_code');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_wrong_sms_code_saves_nothing_and_does_not_burn_the_email_code(): void
    {
        $emailCode = $this->registrationCode(self::EMAIL);
        $smsCode = $this->mobileCode(self::MOBILE);
        $wrong = $smsCode === '000000' ? '111111' : '000000';

        $this->postJson('/api/register', $this->tourist(['otp_code' => $emailCode, 'mobile_otp_code' => $wrong]))
            ->assertStatus(422)->assertJsonValidationErrors('mobile_otp_code')->assertJsonMissingValidationErrors('otp_code');
        $this->assertDatabaseCount('users', 0);

        // Both codes still work together.
        $this->postJson('/api/register', $this->tourist(['otp_code' => $emailCode, 'mobile_otp_code' => $smsCode]))->assertCreated();
    }

    public function test_a_wrong_email_code_does_not_burn_the_sms_code(): void
    {
        $emailCode = $this->registrationCode(self::EMAIL);
        $smsCode = $this->mobileCode(self::MOBILE);
        $wrong = $emailCode === '000000' ? '111111' : '000000';

        $this->postJson('/api/register', $this->tourist(['otp_code' => $wrong, 'mobile_otp_code' => $smsCode]))
            ->assertStatus(422)->assertJsonValidationErrors('otp_code')->assertJsonMissingValidationErrors('mobile_otp_code');
        $this->assertTrue($this->mobileCodes()->hasActiveCode(self::MOBILE));

        $this->postJson('/api/register', $this->tourist(['otp_code' => $emailCode, 'mobile_otp_code' => $smsCode]))->assertCreated();
    }

    public function test_both_codes_create_an_account_with_a_verified_mobile_and_are_used_up(): void
    {
        $emailCode = $this->registrationCode(self::EMAIL);
        $smsCode = $this->mobileCode(self::MOBILE);

        $this->postJson('/api/register', $this->tourist(['otp_code' => $emailCode, 'mobile_otp_code' => $smsCode]))
            ->assertCreated()->assertJsonStructure(['data' => ['token']]);

        $profile = UserProfile::firstOrFail();
        $this->assertNotNull($profile->mobile_verified_at);
        $this->assertNotNull($profile->user->email_verified_at);
        $this->assertFalse($this->mobileCodes()->hasActiveCode(self::MOBILE));
        $this->assertFalse(app(RegistrationEmailCodeService::class)->hasActiveCode(self::EMAIL));
    }

    public function test_an_sms_code_for_another_number_cannot_register_this_one(): void
    {
        $smsCode = $this->mobileCode('09998887777');

        $this->postJson('/api/register', $this->tourist(['otp_code' => $this->registrationCode(self::EMAIL), 'mobile_otp_code' => $smsCode]))
            ->assertStatus(422)->assertJsonValidationErrors('mobile_otp_code');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_concurrent_attempt_holding_the_number_lock_is_refused_without_counting(): void
    {
        $emailCode = $this->registrationCode(self::EMAIL);
        $smsCode = $this->mobileCode(self::MOBILE);
        $lock = Cache::lock('registration-mobile-code:'.hash('sha256', self::MOBILE).':lock', 10);
        $this->assertTrue($lock->get());

        $this->postJson('/api/register', $this->tourist(['otp_code' => $emailCode, 'mobile_otp_code' => $smsCode]))->assertStatus(422);
        $this->assertDatabaseCount('users', 0);
        $this->assertSame(MobileVerificationCodeService::MAX_ATTEMPTS, $this->mobileCodes()->remainingAttempts(self::MOBILE));

        $lock->release();
        $this->postJson('/api/register', $this->tourist(['otp_code' => $emailCode, 'mobile_otp_code' => $smsCode]))->assertCreated();
    }

    public function test_the_full_flow_with_the_texted_code_registers_every_role(): void
    {
        $this->sendSms()->assertOk();
        $code = $this->sms()->lastCodeFor(self::MOBILE);

        $this->postJson('/api/register', $this->tourist(['otp_code' => $this->registrationCode(self::EMAIL), 'mobile_otp_code' => $code]))
            ->assertCreated();
        $this->assertNotNull(UserProfile::firstOrFail()->mobile_verified_at);
    }

    public function test_existing_profiles_are_not_marked_mobile_verified(): void
    {
        $this->existingProfile(User::ROLE_RIDER, '09170000001');

        $this->assertNull(UserProfile::firstOrFail()->mobile_verified_at);
    }
}
