<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\RequiredDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Hotels Phase 1, decision D1: production has no Hotel category. Migration
 * 2026_11_30_000002 adds it by name (never by id) with the Hotel modules and
 * the Resort category's required documents, idempotently, without changing
 * any existing category.
 */
class HotelCategoryMigrationTest extends TestCase
{
    use RefreshDatabase;

    private BusinessCategory $resort;

    protected function setUp(): void
    {
        parent::setUp();
        // Like production: Resort, Attractions, Restaurant, and no Hotel (ids in that order).
        BusinessCategory::query()->delete();
        $this->resort = BusinessCategory::create(['name' => 'Resort']);
        BusinessCategory::create(['name' => 'Attractions']);
        BusinessCategory::create(['name' => 'Restaurant']);
        $this->resortDocument('mayors_permit', "Mayor's Permit", true);
        $this->resortDocument('sanitary_permit', 'Sanitary Permit', false);
        $this->resortDocument('old_permit', 'Old Permit', true, archived: true);
    }

    private function resortDocument(string $code, string $name, bool $required, bool $archived = false): void
    {
        RequiredDocument::create([
            'business_category_id' => $this->resort->id,
            'document_code' => $code,
            'document_name' => $name,
            'is_required' => $required,
            'required_fields' => ['document_number'],
            'archived_at' => $archived ? now() : null,
        ]);
    }

    private function runMigration(): void
    {
        $migration = require database_path('migrations/2026_11_30_000002_add_hotel_business_category.php');
        $migration->up();
    }

    private function hotel(): ?BusinessCategory
    {
        return BusinessCategory::where('name', 'Hotel')->first();
    }

    public function test_adds_hotel_with_its_modules_and_the_resort_documents_and_changes_no_other_category(): void
    {
        $before = BusinessCategory::orderBy('id')->get(['id', 'name', 'archived_at', 'updated_at'])->toArray();

        $this->runMigration();

        $hotel = $this->hotel();
        $this->assertNotNull($hotel);
        $this->assertNull($hotel->archived_at);
        $this->assertGreaterThan(max(array_column($before, 'id')), $hotel->id, 'a new id: no existing record is reused');
        $this->assertSame($before, BusinessCategory::whereKeyNot($hotel->id)->orderBy('id')->get(['id', 'name', 'archived_at', 'updated_at'])->toArray());

        $codes = $hotel->modules()->pluck('code')->all();
        $this->assertContains('room_management', $codes);
        $this->assertContains('reservation_management', $codes);
        $this->assertNotContains('food_ordering', $codes);
        $this->assertSame(0, $hotel->staffRoles()->count(), 'hotel staff roles come in Phase 5');

        $docs = RequiredDocument::where('business_category_id', $hotel->id)->get()->keyBy('document_code');
        $this->assertEqualsCanonicalizing(['mayors_permit', 'sanitary_permit'], $docs->keys()->all());
        $this->assertSame(3, RequiredDocument::where('business_category_id', $this->resort->id)->count(), 'the Resort documents stay');
    }

    public function test_running_twice_changes_nothing(): void
    {
        $this->runMigration();
        $this->runMigration();

        $this->assertSame(1, BusinessCategory::where('name', 'Hotel')->count());
        $this->assertSame(2, RequiredDocument::where('business_category_id', $this->hotel()->id)->count());
    }

    public function test_an_existing_hotel_category_is_used_and_a_combination_category_is_not_a_hotel(): void
    {
        $combo = BusinessCategory::create(['name' => 'Hotel & Restaurant Combination']);
        $existing = BusinessCategory::create(['name' => 'hotel', 'archived_at' => now()]);
        $moduleId = DB::table('business_modules')->where('code', 'business_profile')->value('id');
        $existing->modules()->attach($moduleId);

        $this->runMigration();

        $this->assertSame(1, BusinessCategory::whereRaw('LOWER(name) = ?', ['hotel'])->count());
        $this->assertNull($existing->fresh()->archived_at, 'an archived hotel category is restored');
        $this->assertSame('hotel', $existing->fresh()->name);
        $this->assertSame(['business_profile'], $existing->modules()->pluck('code')->all(), 'the admin\'s module choice is kept');
        $this->assertSame(0, $combo->modules()->count());
        $this->assertSame('Hotel & Restaurant Combination', $combo->fresh()->name);
    }

    public function test_a_fresh_install_without_categories_is_left_to_the_seeders(): void
    {
        RequiredDocument::query()->delete();
        Business::query()->delete();
        BusinessCategory::query()->delete();

        $this->runMigration();

        $this->assertSame(0, BusinessCategory::count());
    }
}
