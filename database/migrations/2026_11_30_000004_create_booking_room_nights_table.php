<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hotels Phase 3 (docs/hotels-phase0-audit.md §11.3): which physical room a
 * confirmed hotel reservation uses on each occupied night (the check-out day
 * is not a night). An item with 2 rooms has 2 rows per night.
 *
 * UNIQUE(hotel_room_id, night) is the database backstop against giving one
 * room to two reservations on the same night. The room FK restricts deletes
 * so a room that hosted a stay keeps its history (the app deactivates it
 * instead). Additive only; resorts never get rows here.
 *
 * Depends on 2026_11_30_000003 (hotel_rooms).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_room_nights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained('bookings')->cascadeOnDelete();
            $table->foreignId('booking_item_id')->constrained('booking_items')->cascadeOnDelete();
            $table->foreignId('hotel_room_id')->constrained('hotel_rooms')->restrictOnDelete();
            $table->date('night');
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['hotel_room_id', 'night'], 'booking_room_nights_room_night_unique');
            $table->index(['booking_item_id', 'night']);
            $table->index(['booking_id', 'night']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_room_nights');
    }
};
