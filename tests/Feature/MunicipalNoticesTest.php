<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Municipality;
use App\Models\Notification;
use App\Models\Staff;
use App\Models\SystemNotice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Municipal Office plan Stage 5 (decision D4): a municipal Tourism Office reads
 * its own notifications, sees Bansud's notices, and publishes local notices to
 * its own business owners, staff and riders (never tourists, never another
 * town). Bansud sees and can cancel every notice.
 */
class MunicipalNoticesTest extends TestCase
{
    use RefreshDatabase;

    private Municipality $gloria;
    private Municipality $bansud;
    private User $gloriaOffice;
    private User $bansudAdmin;
    private User $gloriaOwner;
    private User $gloriaStaff;
    private User $gloriaRider;
    private User $bansudOwner;
    private User $bansudRider;
    private User $tourist;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bansud = Municipality::create(['name' => 'Bansud', 'district' => '2nd', 'province' => 'Oriental Mindoro']);
        $this->gloria = Municipality::create(['name' => 'Gloria', 'district' => '2nd', 'province' => 'Oriental Mindoro']);
        $this->gloriaOffice = $this->user('tourism_office', $this->gloria);
        $this->bansudAdmin = $this->user('bansud_tourism_office', $this->bansud);

        // A Gloria business whose owner's account says Bansud: the business decides.
        $this->gloriaOwner = $this->user('business_owner', $this->bansud);
        $cafe = Business::create(['owner_id' => $this->gloriaOwner->id, 'municipality_id' => $this->gloria->id, 'business_name' => 'Aelia Cafe', 'status' => 'approved']);
        $this->gloriaStaff = $this->user('staff', null);
        Staff::create(['business_id' => $cafe->id, 'user_id' => $this->gloriaStaff->id, 'status' => 'active']);
        $this->gloriaRider = $this->user('rider', $this->gloria);

        $this->bansudOwner = $this->user('business_owner', $this->bansud);
        Business::create(['owner_id' => $this->bansudOwner->id, 'municipality_id' => $this->bansud->id, 'business_name' => 'Bansud Grill', 'status' => 'approved']);
        $this->bansudRider = $this->user('rider', $this->bansud);
        $this->tourist = $this->user('tourist', $this->gloria);
    }

    private function user(string $role, ?Municipality $m): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => Str::lower($role.'.'.Str::random(8)).'@notice.test',
            'password' => 'x', 'role' => $role, 'account_status' => 'approved', 'municipality_id' => $m?->id,
        ]);
    }

    private function notice(string $audience, array $extra = []): array
    {
        return array_merge([
            'title' => 'Fiesta road closure', 'message' => 'The plaza road is closed for the fiesta.', 'audience' => $audience,
            'starts_at' => now('Asia/Manila')->addHour()->format('Y-m-d\TH:i'), 'ends_at' => now('Asia/Manila')->addDay()->format('Y-m-d\TH:i'),
        ], $extra);
    }

    private function recipients(int $noticeId): array
    {
        return Notification::where('type', 'local_notice')->get()
            ->filter(fn ($n) => (int) (is_array($n->data) ? $n->data['notice_id'] : json_decode($n->data, true)['notice_id']) === $noticeId)
            ->pluck('user_id')->sort()->values()->all();
    }

    public function test_a_local_notice_reaches_the_towns_owners_staff_and_riders_only(): void
    {
        $res = $this->actingAs($this->gloriaOffice, 'sanctum')->postJson('/api/municipal/system-notices', $this->notice('partners'))
            ->assertCreated()
            ->assertJsonPath('data.municipality.name', 'Gloria')
            ->assertJsonPath('data.recipients_count', 3);

        $this->assertSame(
            collect([$this->gloriaOwner->id, $this->gloriaStaff->id, $this->gloriaRider->id])->sort()->values()->all(),
            $this->recipients($res->json('data.id')),
        );
        $sample = Notification::where('user_id', $this->gloriaRider->id)->where('type', 'local_notice')->sole();
        $this->assertSame('Gloria Tourism Office: Fiesta road closure', $sample->title);
        $this->assertStringContainsString('Notice period:', $sample->message);
    }

    public function test_audiences_pick_owners_and_staff_or_riders(): void
    {
        $this->actingAs($this->gloriaOffice, 'sanctum');
        $owners = $this->postJson('/api/municipal/system-notices', $this->notice('business_owners'))->assertCreated()->json('data.id');
        $riders = $this->postJson('/api/municipal/system-notices', $this->notice('riders'))->assertCreated()->json('data.id');

        $this->assertSame(collect([$this->gloriaOwner->id, $this->gloriaStaff->id])->sort()->values()->all(), $this->recipients($owners));
        $this->assertSame([$this->gloriaRider->id], $this->recipients($riders));
    }

    public function test_a_municipal_office_cannot_address_tourists_or_everyone(): void
    {
        $this->actingAs($this->gloriaOffice, 'sanctum');
        foreach (['tourists', 'everyone'] as $audience) {
            $this->postJson('/api/municipal/system-notices', $this->notice($audience))->assertUnprocessable()->assertJsonValidationErrors('audience');
        }
        $this->assertSame(0, SystemNotice::count());
    }

    public function test_banners_show_local_notices_only_to_people_of_that_town(): void
    {
        $this->actingAs($this->gloriaOffice, 'sanctum')->postJson('/api/municipal/system-notices', $this->notice('partners'))->assertCreated();
        $this->actingAs($this->bansudAdmin, 'sanctum')->postJson('/api/admin/system-notices', $this->notice('everyone', ['title' => 'Database upgrade']))->assertCreated();

        $titles = fn (User $u) => collect($this->actingAs($u, 'sanctum')->getJson('/api/system-notices/active')->assertOk()->json('data'))->pluck('title')->sort()->values()->all();

        foreach ([$this->gloriaOwner, $this->gloriaStaff, $this->gloriaRider] as $u) {
            $this->assertSame(['Database upgrade', 'Fiesta road closure'], $titles($u));
        }
        foreach ([$this->bansudOwner, $this->bansudRider, $this->tourist] as $u) {
            $this->assertSame(['Database upgrade'], $titles($u));
        }
    }

    public function test_the_office_sees_bansuds_notices_and_its_own_but_not_another_towns(): void
    {
        $bongabong = Municipality::create(['name' => 'Bongabong', 'district' => '2nd', 'province' => 'Oriental Mindoro']);
        $bongabongOffice = $this->user('tourism_office', $bongabong);
        $this->actingAs($bongabongOffice, 'sanctum')->postJson('/api/municipal/system-notices', $this->notice('riders', ['title' => 'Bongabong only']))->assertCreated();
        $this->actingAs($this->bansudAdmin, 'sanctum')->postJson('/api/admin/system-notices', $this->notice('riders', ['title' => 'Database upgrade']))->assertCreated();
        $this->actingAs($this->gloriaOffice, 'sanctum')->postJson('/api/municipal/system-notices', $this->notice('riders'))->assertCreated();

        $list = collect($this->actingAs($this->gloriaOffice, 'sanctum')->getJson('/api/municipal/system-notices')->assertOk()->json('data'));
        $this->assertSame(['Database upgrade', 'Fiesta road closure'], $list->pluck('title')->sort()->values()->all());

        // Bansud oversees every notice, each labelled with who published it.
        $all = collect($this->actingAs($this->bansudAdmin, 'sanctum')->getJson('/api/admin/system-notices')->assertOk()->json('data'));
        $this->assertCount(3, $all);
        $this->assertSame('Bongabong', $all->firstWhere('title', 'Bongabong only')['municipality']['name']);
        $this->assertNull($all->firstWhere('title', 'Database upgrade')['municipality']);
    }

    public function test_cancel_own_local_notices_only_and_bansud_can_cancel_any(): void
    {
        $own = $this->actingAs($this->gloriaOffice, 'sanctum')->postJson('/api/municipal/system-notices', $this->notice('riders'))->json('data.id');
        $bansudNotice = $this->actingAs($this->bansudAdmin, 'sanctum')->postJson('/api/admin/system-notices', $this->notice('riders', ['title' => 'Database upgrade']))->json('data.id');

        $this->actingAs($this->gloriaOffice, 'sanctum')->postJson("/api/municipal/system-notices/{$bansudNotice}/cancel")->assertNotFound();
        $this->assertNull(SystemNotice::find($bansudNotice)->cancelled_at);
        $this->actingAs($this->gloriaOffice, 'sanctum')->postJson("/api/municipal/system-notices/{$own}/cancel")->assertOk();
        $this->assertNotNull(SystemNotice::find($own)->cancelled_at);

        $other = $this->actingAs($this->gloriaOffice, 'sanctum')->postJson('/api/municipal/system-notices', $this->notice('riders', ['title' => 'Second']))->json('data.id');
        $this->actingAs($this->bansudAdmin, 'sanctum')->postJson("/api/admin/system-notices/{$other}/cancel")->assertOk();
    }

    public function test_the_office_reads_its_own_notifications_inbox(): void
    {
        Notification::create(['user_id' => $this->gloriaOffice->id, 'title' => 'Mine', 'message' => 'x', 'type' => 'system_maintenance']);
        Notification::create(['user_id' => $this->bansudAdmin->id, 'title' => 'Not mine', 'message' => 'x', 'type' => 'system_maintenance']);

        $this->actingAs($this->gloriaOffice, 'sanctum');
        $this->assertSame(['Mine'], collect($this->getJson('/api/municipal/notifications')->assertOk()->json('data'))->pluck('title')->all());
        $this->postJson('/api/municipal/notifications/mark-all-read')->assertOk();
        $this->assertNotNull(Notification::where('title', 'Mine')->value('read_at'));
        $this->assertNull(Notification::where('title', 'Not mine')->value('read_at'));
    }

    public function test_bansud_network_notices_are_unchanged(): void
    {
        $this->actingAs($this->bansudAdmin, 'sanctum')->postJson('/api/admin/system-notices', $this->notice('riders', ['title' => 'Database upgrade']))
            ->assertCreated()->assertJsonPath('data.municipality', null)->assertJsonPath('data.recipients_count', 2);
        $this->assertSame('Scheduled maintenance: Database upgrade', Notification::where('user_id', $this->bansudRider->id)->value('title'));
    }

    public function test_routes_are_closed_across_portals(): void
    {
        $this->actingAs($this->gloriaOffice, 'sanctum')->postJson('/api/admin/system-notices', $this->notice('everyone'))->assertForbidden();
        $this->actingAs($this->bansudAdmin, 'sanctum')->getJson('/api/municipal/system-notices')->assertForbidden();
        $this->actingAs($this->gloriaRider, 'sanctum')->postJson('/api/municipal/system-notices', $this->notice('riders'))->assertForbidden();
        $this->assertSame(0, SystemNotice::count());
    }
}
