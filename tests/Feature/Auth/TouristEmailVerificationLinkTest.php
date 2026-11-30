<?php

namespace Tests\Feature\Auth;

use App\Mail\TouristEmailVerificationLinkMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * The signed link is still used when a tourist changes their email from the
 * profile. New accounts verify with the registration code instead
 * (RegistrationEmailCodeTest).
 */
class TouristEmailVerificationLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_signed_link_verifies_a_tourist_account(): void
    {
        $user = $this->createUnverifiedTourist();
        $url = URL::temporarySignedRoute(
            'api.tourist-email-verification.verify',
            now()->addMinutes(10),
            ['id' => $user->id, 'hash' => sha1($user->email)],
        );

        $this->get($url)->assertRedirect(
            config('app.frontend_url').'/verify-email?mode=link&verified=1'
        );

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_expired_or_tampered_link_does_not_verify_a_tourist_account(): void
    {
        $user = $this->createUnverifiedTourist();

        $expiredUrl = URL::temporarySignedRoute(
            'api.tourist-email-verification.verify',
            now()->subMinute(),
            ['id' => $user->id, 'hash' => sha1($user->email)],
        );
        $this->get($expiredUrl)->assertRedirect(
            config('app.frontend_url').'/verify-email?mode=link&verified=0'
        );

        $tamperedUrl = URL::temporarySignedRoute(
            'api.tourist-email-verification.verify',
            now()->addMinutes(10),
            ['id' => $user->id, 'hash' => sha1('different@gmail.com')],
        );
        $this->get($tamperedUrl)->assertRedirect(
            config('app.frontend_url').'/verify-email?mode=link&verified=0'
        );

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_resend_sends_at_most_one_link_during_the_cooldown(): void
    {
        Mail::fake();
        $user = $this->createUnverifiedTourist();

        $payload = ['email' => $user->email];
        $this->postJson('/api/email/verification-link', $payload)
            ->assertOk();
        $this->postJson('/api/email/verification-link', $payload)
            ->assertOk();

        Mail::assertSent(TouristEmailVerificationLinkMail::class, 1);
    }

    private function createUnverifiedTourist(): User
    {
        return User::create([
            'name' => 'Tourist User',
            'email' => 'tourist@gmail.com',
            'password' => 'Password123!',
            'role' => User::ROLE_TOURIST,
            'account_status' => User::ACCOUNT_STATUS_APPROVED,
            'email_verified_at' => null,
        ]);
    }
}
