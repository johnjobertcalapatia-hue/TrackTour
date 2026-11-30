<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 9: when the profile's mobile number was proven by an SMS code. Set
 * only by registration with a verified code. Existing profiles stay NULL:
 * nothing is marked verified without proof (decision D2 / M4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->timestamp('mobile_verified_at')->nullable()->after('mobile_number');
        });
    }

    public function down(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->dropColumn('mobile_verified_at');
        });
    }
};
