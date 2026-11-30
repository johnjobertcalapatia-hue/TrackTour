<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Municipal Office plan Stage 5 (decision D4): local notices. A notice with a
 * municipality was published by that municipal Tourism Office and reaches only
 * its own business owners, staff and riders. Null = a Bansud network notice
 * (every existing notice), unchanged.
 *
 * Deleting a municipality deletes its local notices (cascade): they must never
 * turn into network-wide notices.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('system_notices', function (Blueprint $table) {
            $table->foreignId('municipality_id')->nullable()->after('audience')->constrained()->cascadeOnDelete();
            $table->index(['municipality_id', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::table('system_notices', function (Blueprint $table) {
            $table->dropIndex(['municipality_id', 'ends_at']);
            $table->dropConstrainedForeignId('municipality_id');
        });
    }
};
