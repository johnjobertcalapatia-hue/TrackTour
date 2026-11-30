<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hotel business category in every environment (Hotels Phase 1, 2026-11-30;
 * docs/hotels-phase0-audit.md decision D1).
 *
 * BusinessCategorySeeder creates "Hotel" on a fresh install, but production's
 * categories were not created by the seeder (last read: Resort, Attractions,
 * Restaurant), so the deployed system has no Hotel to register under.
 *
 * Does nothing on a fresh install (no categories yet: the seeders add Hotel).
 *
 * Idempotent and additive only; matched by name, never by id; no existing
 * category is changed (an archived "Hotel" is restored):
 *  - creates "Hotel" unless a hotel category already exists;
 *  - gives it the Hotel module list only if it has no modules yet;
 *  - copies the Resort category's active required documents only if it has no
 *    required documents yet (lodging permits like the office set for resorts).
 * Staff roles are not attached here: hotel roles and permissions are Phase 5 (D7).
 */
return new class extends Migration
{
    private const NAME = 'Hotel';

    /** Names that already mean "hotel" (not "Hotel & Restaurant Combination"). */
    private const EXISTING_NAMES = ['hotel', 'hotels'];

    /** Resort category names, for copying required documents. */
    private const RESORT_NAMES = ['Resort', 'Resorts'];

    /** Same as BusinessModuleSeeder's 'Hotel' list. */
    private const MODULES = [
        'business_profile', 'room_management', 'room_availability',
        'reservation_management', 'check_in_out',
        'staff_management', 'promotions', 'reports', 'customer_reviews',
        'expenses',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('business_categories')) {
            return;
        }
        if (! DB::table('business_categories')->exists()) {
            return;
        }

        $now = now();
        $categoryId = $this->findOrCreateCategory($now);

        $this->attachModules($categoryId, $now);
        $this->copyResortDocuments($categoryId, $now);
    }

    public function down(): void
    {
        // Reference data: nothing to undo (a hotel business may already use it).
    }

    private function findOrCreateCategory($now): int
    {
        $existing = DB::table('business_categories')
            ->whereIn(DB::raw('LOWER(name)'), self::EXISTING_NAMES)
            ->orderByRaw('archived_at IS NOT NULL') // prefer an active one
            ->first();

        if ($existing) {
            if ($existing->archived_at !== null) {
                DB::table('business_categories')->where('id', $existing->id)
                    ->update(['archived_at' => null, 'updated_at' => $now]);
            }

            return (int) $existing->id;
        }

        return (int) DB::table('business_categories')->insertGetId([
            'name' => self::NAME,
            'description' => 'Hotel accommodation services',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function attachModules(int $categoryId, $now): void
    {
        if (! Schema::hasTable('business_type_module') || ! Schema::hasTable('business_modules')) {
            return;
        }
        if (DB::table('business_type_module')->where('business_category_id', $categoryId)->exists()) {
            return; // an admin already chose this category's modules
        }

        $moduleIds = DB::table('business_modules')->whereIn('code', self::MODULES)->pluck('id');

        DB::table('business_type_module')->insertOrIgnore($moduleIds->map(fn ($id) => [
            'business_category_id' => $categoryId,
            'business_module_id' => $id,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all());
    }

    private function copyResortDocuments(int $categoryId, $now): void
    {
        if (! Schema::hasTable('required_documents')) {
            return;
        }
        if (DB::table('required_documents')->where('business_category_id', $categoryId)->exists()) {
            return;
        }

        $resortId = DB::table('business_categories')
            ->whereIn('name', self::RESORT_NAMES)
            ->whereNull('archived_at')
            ->value('id');
        if (! $resortId) {
            return; // the office can add the Hotel documents in the admin panel
        }

        $rows = DB::table('required_documents')
            ->where('business_category_id', $resortId)
            ->whereNull('archived_at')
            ->get()
            ->map(function ($doc) use ($categoryId, $now) {
                $row = (array) $doc;
                unset($row['id']);
                $row['business_category_id'] = $categoryId;
                $row['created_at'] = $now;
                $row['updated_at'] = $now;

                return $row;
            })
            ->all();

        if ($rows) {
            DB::table('required_documents')->insert($rows);
        }
    }
};
