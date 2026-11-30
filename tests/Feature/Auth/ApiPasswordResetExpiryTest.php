<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * POST /api/reset-password must refuse reset links older than 60 minutes
 * (config auth.passwords.users.expire). Regression for the Carbon 3 bug where
 * now()->diffInMinutes($past) is negative, so links never expired.
 */
class ApiPasswordResetExpiryTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-11-29 12:00:00';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW));
        $this->user = User::factory()->create([
            'email' => 'reset@example.com',
            'password' => Hash::make('OldPassword1!'),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A reset link issued $ageSeconds ago (stored as forgotPassword() stores it). */
    private function linkIssuedSecondsAgo(int $ageSeconds): string
    {
        $token = 'plain-reset-token-123';
        DB::table('password_resets')->insert([
            'email' => $this->user->email,
            'token' => Hash::make($token),
            'created_at' => Carbon::parse(self::NOW)->subSeconds($ageSeconds),
        ]);

        return $token;
    }

    private function reset(string $token)
    {
        return $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => $this->user->email,
            'password' => 'NewPassword1!',
            'password_confirmation' => 'NewPassword1!',
        ]);
    }

    public static function acceptedAges(): array
    {
        return [
            '5 minutes' => [5 * 60],
            '59 minutes 59 seconds' => [59 * 60 + 59],
            'exactly 60 minutes (boundary)' => [60 * 60],
        ];
    }

    public static function expiredAges(): array
    {
        return [
            '60 minutes 1 second' => [60 * 60 + 1],
            '2 hours' => [2 * 60 * 60],
            '30 days' => [30 * 24 * 60 * 60],
        ];
    }

    /** @dataProvider acceptedAges */
    public function test_a_link_up_to_60_minutes_old_resets_the_password(int $ageSeconds): void
    {
        $token = $this->linkIssuedSecondsAgo($ageSeconds);

        $this->reset($token)->assertOk();

        $this->assertTrue(Hash::check('NewPassword1!', $this->user->fresh()->password));
        $this->assertDatabaseMissing('password_resets', ['email' => $this->user->email]);
    }

    /** @dataProvider expiredAges */
    public function test_a_link_older_than_60_minutes_is_rejected(int $ageSeconds): void
    {
        $token = $this->linkIssuedSecondsAgo($ageSeconds);

        $this->reset($token)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Reset token has expired. Please request a new one.');

        $this->assertTrue(Hash::check('OldPassword1!', $this->user->fresh()->password), 'password unchanged');
        $this->assertDatabaseMissing('password_resets', ['email' => $this->user->email]);
    }

    public function test_a_wrong_token_is_still_rejected(): void
    {
        $this->linkIssuedSecondsAgo(60);

        $this->reset('not-the-token')->assertStatus(422)->assertJsonPath('message', 'Invalid or expired reset token.');
        $this->assertTrue(Hash::check('OldPassword1!', $this->user->fresh()->password));
    }
}
