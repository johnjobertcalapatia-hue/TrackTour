<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 9: one row per SMS attempt, for the monthly spending cap and auditing.
 * No message text or code is stored; the number is a SHA-256 hash.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_messages', function (Blueprint $table) {
            $table->id();
            $table->string('purpose', 50);
            $table->char('recipient_hash', 64)->index();
            $table->string('provider', 30);
            $table->string('status', 20);
            $table->string('provider_message_id', 100)->nullable();
            $table->decimal('cost_php', 8, 2)->default(0);
            $table->string('error', 190)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_messages');
    }
};
