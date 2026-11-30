<?php

namespace Tests\Feature;

use App\Models\FormDraft;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Drafts never hold passwords or one-time codes (Stage 3, audit S2). The
 * frontend strips them; the server is the backstop on save and on read.
 */
class FormDraftSensitiveFieldsTest extends TestCase
{
    use RefreshDatabase;

    public function test_saving_a_draft_drops_passwords_and_codes(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_BUSINESS_OWNER]);
        $this->actingAs($user);

        $this->postJson('/api/drafts', [
            'draft_key' => 'register-tourist',
            'form_id' => 'register',
            'fields' => [
                'first_name' => 'Juan',
                'password' => 'Secret#123',
                'password_confirmation' => 'Secret#123',
                'current_password' => 'Old#123',
                'otp_code' => '123456',
            ],
        ])->assertOk();

        $stored = FormDraft::where('user_id', $user->id)->firstOrFail()->fields;
        $this->assertSame(['first_name' => 'Juan'], $stored);
    }

    public function test_an_older_draft_holding_a_password_is_returned_without_it(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_BUSINESS_OWNER]);
        FormDraft::create([
            'user_id' => $user->id,
            'draft_key' => 'legacy',
            'form_id' => 'register',
            'fields' => ['first_name' => 'Juan', 'password' => 'Secret#123', 'otp_code' => '654321'],
            'version' => 1,
        ]);
        $this->actingAs($user);

        $this->getJson('/api/drafts/legacy')
            ->assertOk()
            ->assertJsonPath('data.fields.first_name', 'Juan')
            ->assertJsonMissingPath('data.fields.password')
            ->assertJsonMissingPath('data.fields.otp_code');

        // Reading does not rewrite the stored row (no silent data change).
        $this->assertArrayHasKey('password', FormDraft::where('draft_key', 'legacy')->firstOrFail()->fields);
    }
}
