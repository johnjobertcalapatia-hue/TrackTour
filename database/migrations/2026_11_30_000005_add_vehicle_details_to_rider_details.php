<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rider onboarding Phase A (docs/rider-onboarding-vehicle-audit.md): full
 * vehicle and bicycle details, plate handling, separate OR and CR uploads,
 * a vehicle photo, and the Tourism Office's duplicate-plate override.
 *
 * Additive only: new nullable columns on rider_details; nothing renamed or
 * removed. Existing riders keep their data and their combined or_cr_image.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rider_details', function (Blueprint $table) {
            // Plate: the value as the rider typed it (audit) and the comparison key
            // (upper case, no spaces or dashes) used for duplicate detection.
            $table->string('vehicle_plate_original', 30)->nullable()->after('vehicle_plate_number');
            $table->string('vehicle_plate_key', 12)->nullable()->after('vehicle_plate_original')->index();
            // R2 (revised 2026-11-30): a REGISTERED vehicle whose physical plate is not
            // released yet is identified by its MV File Number or conduction sticker
            // number (never treated as a plate). The column keeps its first name.
            $table->string('vehicle_mv_file_number', 30)->nullable()->after('vehicle_plate_key');
            $table->string('vehicle_temporary_id_type', 20)->nullable()->after('vehicle_mv_file_number');
            // Brand typed under "Other" (not in the curated list): flagged for review.
            $table->boolean('vehicle_make_unlisted')->default(false)->after('vehicle_make');
            $table->unsignedSmallInteger('vehicle_engine_cc')->nullable()->after('vehicle_year');
            $table->string('vehicle_color', 30)->nullable()->after('vehicle_engine_cc');
            $table->string('vehicle_fuel_type', 20)->nullable()->after('vehicle_color');
            $table->string('vehicle_chassis_number', 30)->nullable()->after('vehicle_fuel_type');
            $table->string('vehicle_registration_status', 20)->nullable()->after('vehicle_chassis_number');
            $table->date('vehicle_registration_expiry')->nullable()->after('vehicle_registration_status');
            // Private files (local disk), like the existing documents.
            $table->string('vehicle_photo')->nullable()->after('or_cr_image');
            $table->string('or_image')->nullable()->after('vehicle_photo');
            $table->string('cr_image')->nullable()->after('or_image');
            // Photo of the temporary plate (registered vehicle awaiting its physical plate).
            $table->string('temporary_plate_photo')->nullable()->after('cr_image');
            // 2 = submitted with the Phase A form; null = earlier form (kept valid).
            $table->unsignedTinyInteger('vehicle_form_version')->nullable()->after('cr_image');
            // Tourism Office override for a plate already used by another active rider.
            $table->string('plate_override_key', 12)->nullable()->after('vehicle_form_version');
            $table->string('plate_override_reason', 500)->nullable()->after('plate_override_key');
            $table->foreignId('plate_override_by')->nullable()->after('plate_override_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('plate_override_at')->nullable()->after('plate_override_by');
            // Registration policy: when the rider last updated the registration (office flag).
            $table->timestamp('registration_updated_at')->nullable()->after('plate_override_at');
        });
    }

    public function down(): void
    {
        Schema::table('rider_details', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plate_override_by');
            $table->dropIndex(['vehicle_plate_key']);
            $table->dropColumn([
                'vehicle_plate_original', 'vehicle_plate_key', 'vehicle_mv_file_number', 'vehicle_temporary_id_type', 'temporary_plate_photo', 'vehicle_make_unlisted',
                'vehicle_engine_cc', 'vehicle_color', 'vehicle_fuel_type', 'vehicle_chassis_number',
                'vehicle_registration_status', 'vehicle_registration_expiry',
                'vehicle_photo', 'or_image', 'cr_image', 'vehicle_form_version',
                'plate_override_key', 'plate_override_reason', 'plate_override_at', 'registration_updated_at',
            ]);
        });
    }
};
