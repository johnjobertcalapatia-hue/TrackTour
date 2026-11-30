<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ride_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_id')->constrained()->cascadeOnDelete();
            $table->foreignId('rider_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('assignment_generation');
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['delivery_id', 'assignment_generation'],
                'ride_conversations_delivery_generation_unique',
            );
            $table->index(
                ['delivery_id', 'rider_id', 'superseded_at'],
                'ride_conversations_current_assignment_index',
            );
        });

        Schema::create('ride_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ride_conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sender_id')->constrained('users')->restrictOnDelete();
            $table->text('message');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(
                ['ride_conversation_id', 'id'],
                'ride_messages_conversation_cursor_index',
            );
            $table->index(
                ['ride_conversation_id', 'sender_id', 'read_at'],
                'ride_messages_unread_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ride_messages');
        Schema::dropIfExists('ride_conversations');
    }
};
