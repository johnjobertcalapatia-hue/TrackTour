<?php

use Illuminate\Database\Migrations\Migration;

/**
 * NEUTRALIZED (Stage 3 of the registration verification work, 2026-11-29).
 *
 * This migration used to set email_verified_at for every user without one.
 * That marked accounts verified without any evidence that their owners had
 * verified their inboxes, so it was withdrawn (decision D2): no environment
 * that has not already run it may mark accounts verified.
 *
 * It ran once, on the local development database only (batch 51), and
 * changed six accounts: user IDs 5, 7, 8, 9, 12 and 16. The list is recorded
 * in docs/EMAIL-OTP.md, together with how it was identified. Those records
 * were left as they are.
 *
 * The file is kept, now doing nothing, so that local migration history stays
 * consistent and the production VPS records it without changing any account.
 * A future change to verification status must list exactly which accounts it
 * changes and be approved separately.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Intentionally empty: see the class comment.
    }

    public function down(): void
    {
        // Intentionally empty.
    }
};
