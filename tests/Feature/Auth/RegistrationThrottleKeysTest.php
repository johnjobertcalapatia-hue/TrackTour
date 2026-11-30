<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Each sign-up step has its own throttle counter (2026-11-30). With plain
 * `throttle:N,1` they all shared one per-IP counter, so checking the email and
 * sending/verifying the email code used up the SMS route's 3 per minute and the
 * SMS step answered 429 before any text was sent.
 */
class RegistrationThrottleKeysTest extends TestCase
{
    use RefreshDatabase;

    public function test_earlier_sign_up_steps_do_not_use_up_the_sms_steps_limit(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/api/auth/check-email', ['email' => "someone{$i}@gmail.com"])->assertStatus(200);
        }
        $this->postJson('/api/auth/registration-code/verify', [])->assertStatus(422);
        $this->postJson('/api/auth/registration-code/verify', [])->assertStatus(422);

        // Reaches validation (422), not the throttle (429). Nothing is texted: the payload is empty.
        $this->postJson('/api/auth/registration-mobile-code', [])->assertStatus(422);
    }

    public function test_the_sms_step_still_has_its_own_three_per_minute_limit(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/registration-mobile-code', [])->assertStatus(422);
        }
        $this->postJson('/api/auth/registration-mobile-code', [])->assertStatus(429);
        $this->postJson('/api/auth/check-email', ['email' => 'still-fine@gmail.com'])->assertStatus(200);
    }
}
