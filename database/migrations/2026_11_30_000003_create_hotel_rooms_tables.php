<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hotels Phase 2 (docs/hotels-phase0-audit.md): individual physical rooms under
 * a hotel's room types, and maintenance / out-of-order date ranges.
 *
 * Additive only: no existing column changes. Resort inventory stays count-based
 * (resorts never get rows here). A room type without rooms keeps its Phase 1
 * typed count.
 *
 * Hotels Phase 3 decision P3-D4 (2026-11-30): the database itself keeps a room
 * under a room type of the SAME hotel — a composite foreign key
 * (resort_offering_id, business_id) → resort_offerings (id, business_id). That
 * needs a unique index on resort_offerings (id, business_id): an index only,
 * trivially unique because id is the primary key. Folded into this migration
 * because it had only run on scratch databases.
 */
return new class extends Migration
{
    private const OFFERING_KEY = 'resort_offerings_id_business_unique';

    public function up(): void
    {
        Schema::table('resort_offerings', function (Blueprint $table) {
            $table->unique(['id', 'business_id'], self::OFFERING_KEY);
        });

        Schema::create('hotel_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            // The room type: a room-type offering of the SAME hotel (app check + composite FK below).
            $table->unsignedBigInteger('resort_offering_id');
            $table->string('identifier', 30);          // as the hotel writes it: "101", "A-2"
            $table->string('identifier_key', 30);      // trimmed, lower-case: the uniqueness key
            $table->string('floor', 20)->nullable();
            $table->string('status', 20)->default('active'); // active (in service) | inactive
            $table->string('details', 500)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['business_id', 'identifier_key']);
            $table->index(['resort_offering_id', 'status']);
            // P3-D4: a room can only point at a room type of its own hotel. Room types are
            // soft-deleted by the app (and refused while they have rooms), so a hard delete
            // only happens when the business row itself is hard-deleted: cascade, so that
            // never gets stuck on the order InnoDB walks the cascades.
            $table->foreign(['resort_offering_id', 'business_id'], 'hotel_rooms_room_type_same_hotel_fk')
                ->references(['id', 'business_id'])->on('resort_offerings')
                ->cascadeOnDelete()->restrictOnUpdate();
        });

        Schema::create('hotel_room_maintenance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hotel_room_id')->constrained('hotel_rooms')->cascadeOnDelete();
            // Inclusive nights out of service: the room is back the night after end_date.
            $table->date('start_date');
            $table->date('end_date');
            $table->string('reason', 255);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['hotel_room_id', 'start_date', 'end_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotel_room_maintenance');
        Schema::dropIfExists('hotel_rooms');
        Schema::table('resort_offerings', function (Blueprint $table) {
            $table->dropUnique(self::OFFERING_KEY);
        });
    }
};
