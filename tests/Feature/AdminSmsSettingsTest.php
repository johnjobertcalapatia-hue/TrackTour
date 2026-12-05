<?php

namespace Tests\Feature;

use App\Models\SmsMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * System Settings → SMS (2026-12-05): the Bansud Tourism Office sees iProgSMS
 * credits, sending numbers and recent texts, and can send a test text. The
 * token is never returned. iProgSMS is faked here: nothing is really sent.
 */
class AdminSmsSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'sms.driver' => 'iprogsms',
            'sms.iprogsms.token' => 'secret-test-token',
            'sms.iprogsms.base_url' => 'https://www.iprogsms.com/api/v1',
            'sms.cost_per_sms_php' => 1.0,
            'sms.monthly_budget_php' => 300,
            'sms.hourly_cap' => 30,
        ]);
        $this->admin = $this->user(User::ROLE_BANSUD_TOURISM_OFFICE);
    }

    /** Fake iProgSMS (a second Http::fake would only add to the first, so each test picks one). */
    private function iprog(bool $working = true): void
    {
        Http::fake($working ? [
            'www.iprogsms.com/api/v1/account/sms_credits*' => Http::response(['status' => 'success', 'message' => 'Account found.', 'data' => ['load_balance' => '204.0']]),
            'www.iprogsms.com/api/v1/sms_messages' => Http::response(['status' => 200, 'message' => 'SMS successfully queued for delivery.', 'message_id' => 'iSms-TEST01']),
        ] : ['*' => Http::response(['status' => 500, 'message' => 'Invalid Token'], 200)]);
    }

    private function user(string $role): User
    {
        return User::create([
            'name' => 'U '.Str::random(4),
            'email' => Str::lower($role.'.'.Str::random(8)).'@sms.test',
            'password' => 'Password123!',
            'role' => $role,
            'account_status' => User::ACCOUNT_STATUS_APPROVED,
        ]);
    }

    private function sms(string $status, float $cost, string $at): SmsMessage
    {
        $m = SmsMessage::create([
            'purpose' => 'registration_mobile_code', 'recipient_hash' => hash('sha256', '09171234567'),
            'provider' => 'iprogsms', 'status' => $status, 'cost_php' => $cost,
            'provider_message_id' => $status === 'sent' ? 'iSms-'.Str::random(6) : null,
            'error' => $status === 'failed' ? 'iProgSMS: Invalid number' : null,
        ]);
        $m->forceFill(['created_at' => $at])->save();

        return $m;
    }

    public function test_the_dashboard_shows_credits_numbers_and_recent_texts(): void
    {
        $this->iprog();
        $this->travelTo(now()->setDate(2026, 12, 5)->setTime(12, 0));
        $this->sms('sent', 1.0, '2026-12-05 09:00:00');
        $this->sms('failed', 0, '2026-12-05 10:00:00');
        $this->sms('sent', 1.0, '2026-12-02 09:00:00');
        $this->sms('blocked_hourly', 0, '2026-12-03 09:00:00');
        $this->sms('sent', 1.0, '2026-11-20 09:00:00'); // last month

        $response = $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/system/sms')->assertOk()
            ->assertJsonPath('data.provider', 'iprogsms')
            ->assertJsonPath('data.provider_label', 'iProgSMS')
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.sending', true)
            ->assertJsonPath('data.credits', 204)
            ->assertJsonPath('data.today.sent', 1)
            ->assertJsonPath('data.today.failed', 1)
            ->assertJsonPath('data.month.sent', 2)
            ->assertJsonPath('data.month.blocked', 1)
            ->assertJsonPath('data.month.spent_php', 2)
            ->assertJsonPath('data.limits.budget_left_php', 298)
            ->assertJsonPath('data.limits.sms_left_in_budget', 298)
            ->assertJsonCount(5, 'data.recent');

        $this->assertStringNotContainsString('secret-test-token', $response->getContent());
        $this->assertStringNotContainsString('recipient_hash', $response->getContent());
    }

    public function test_credits_are_read_once_a_minute_unless_refreshed(): void
    {
        $this->iprog();
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/system/sms')->assertOk();
        $this->getJson('/api/admin/system/sms')->assertOk();
        Http::assertSentCount(1);

        $this->getJson('/api/admin/system/sms?refresh=1')->assertOk();
        Http::assertSentCount(2);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/account/sms_credits'));
    }

    public function test_unreadable_credits_come_back_empty(): void
    {
        $this->iprog(false);

        $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/system/sms')->assertOk()
            ->assertJsonPath('data.credits', null);
    }

    public function test_without_a_token_nothing_is_sending(): void
    {
        $this->iprog();
        config(['sms.iprogsms.token' => null]);

        $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/system/sms')->assertOk()
            ->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.sending', false)
            ->assertJsonPath('data.credits', null);
        Http::assertNothingSent();
    }

    public function test_a_test_text_is_sent_recorded_and_logged(): void
    {
        $this->iprog();
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/system/sms/test', ['mobile_number' => '+63 917 123 4567'])
            ->assertOk()
            ->assertJsonPath('data.mobile_number', '0917•••4567');

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/sms_messages') && $r['phone_number'] === '639171234567');
        $this->assertDatabaseHas('sms_messages', ['purpose' => 'admin_test', 'status' => 'sent', 'provider_message_id' => 'iSms-TEST01', 'cost_php' => 1.00]);
        $this->assertDatabaseHas('activity_logs', ['user_id' => $this->admin->id, 'action' => 'sms.test_sent']);
    }

    public function test_a_failed_test_text_says_why(): void
    {
        $this->iprog(false);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/system/sms/test', ['mobile_number' => '09171234567'])
            ->assertStatus(503)
            ->assertJsonPath('message', 'The test SMS was not sent: iProgSMS: Invalid Token');
        $this->assertDatabaseHas('sms_messages', ['purpose' => 'admin_test', 'status' => 'failed']);
    }

    public function test_a_test_text_needs_a_valid_number_and_is_rate_limited(): void
    {
        $this->iprog();
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/system/sms/test', ['mobile_number' => '12345'])
            ->assertStatus(422)->assertJsonValidationErrors('mobile_number');

        for ($i = 0; $i < 2; $i++) {
            $this->postJson('/api/admin/system/sms/test', ['mobile_number' => '09171234567'])->assertOk();
        }
        $this->postJson('/api/admin/system/sms/test', ['mobile_number' => '09171234567'])->assertStatus(429);
    }

    public function test_only_the_bansud_office_can_open_it(): void
    {
        $this->iprog();
        foreach ([User::ROLE_TOURISM_OFFICE, User::ROLE_TOURIST, User::ROLE_BUSINESS_OWNER, User::ROLE_RIDER] as $role) {
            $this->actingAs($this->user($role), 'sanctum')->getJson('/api/admin/system/sms')->assertForbidden();
            $this->postJson('/api/admin/system/sms/test', ['mobile_number' => '09171234567'])->assertForbidden();
        }
        Http::assertNothingSent();
    }
}
