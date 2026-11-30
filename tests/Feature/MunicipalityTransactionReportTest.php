<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Business;
use App\Models\BusinessCategory;
use App\Models\Municipality;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Municipality Transaction Reports (docs/municipality-reports-plan.md §7).
 *
 * Fixed transactions with totals worked out by hand. Every record is inserted
 * directly so the figures come only from the fixtures. Report period:
 * 1–30 November 2026, Philippine time.
 */
class MunicipalityTransactionReportTest extends TestCase
{
    use RefreshDatabase;

    protected const PERIOD = 'from=2026-11-01&to=2026-11-30';

    /** @var array<string, Municipality> */
    protected array $towns = [];

    /** @var array<string, User> one Tourism Office account per town */
    protected array $offices = [];

    protected User $bansudAdmin;

    protected User $tourist;

    protected BusinessCategory $category;

    protected Business $gloriaGrill;

    protected Business $roxasCafe;

    protected Business $gloriaResort;

    protected User $gloriaDriver;

    protected int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-01 04:00:00', 'UTC'));

        foreach (['Bansud', 'Bongabong', 'Bulalacao', 'Gloria', 'Mansalay', 'Pinamalayan', 'Roxas'] as $name) {
            $this->towns[$name] = Municipality::create(['name' => $name, 'district' => 'District', 'province' => 'Oriental Mindoro']);
            $this->offices[$name] = $this->user(User::ROLE_TOURISM_OFFICE, $this->towns[$name]);
        }
        $this->bansudAdmin = $this->user(User::ROLE_BANSUD_TOURISM_OFFICE, $this->towns['Bansud']);
        $this->tourist = $this->user(User::ROLE_TOURIST, null);
        $this->category = BusinessCategory::create(['name' => 'Restaurant']);

        $this->gloriaGrill = $this->business($this->towns['Gloria'], 'Gloria Grill');
        $this->roxasCafe = $this->business($this->towns['Roxas'], 'Roxas Cafe');
        $this->gloriaResort = $this->business($this->towns['Gloria'], 'Gloria Resort');
        $this->gloriaDriver = $this->user(User::ROLE_RIDER, $this->towns['Gloria']);

        $this->seedGloriaAndRoxas();
        $this->seedExtraRecords();
    }

    // ── Fixtures ──────────────────────────────────────────────────────────

    /**
     * Gloria — expected (hand-computed), November PH time:
     *  rows 20 (incl. the ride cancelled before the fee), completed 11, value 2980, office recorded 118, needs review 1
     *  (₱10), calculated 120, owed by driver 60, business 722, rider 430,
     *  cashouts paid 500, refunds 30.
     * Roxas — rows 2, completed 2, value 500, office 99, business 396, rider 25.
     */
    protected function seedGloriaAndRoxas(): void
    {
        $g = $this->gloriaGrill;
        $nov = '2026-11-15 02:00:00';

        // G1 cash food, completed 00:30 PH on 1 Nov (16:30 UTC on 31 Oct): inside.
        $o = $this->order($g, 'cash', 'completed', 'paid', ['subtotal' => 100, 'system_fee' => 10, 'delivery_fee' => 50, 'total' => 160], '2026-10-31 16:30:00');
        $this->item($o, null, 100);
        $this->settlement($o, $g, 'cod', 110, 88, 22);
        $this->riderEntry($o, 50);

        // G2 GCash food.
        $o = $this->order($g, 'gcash', 'completed', 'paid', ['subtotal' => 200, 'system_fee' => 20, 'delivery_fee' => 40, 'total' => 260], $nov);
        $this->item($o, null, 200);
        $this->settlement($o, $g, 'gcash', 260, 200, 20);
        $this->riderEntry($o, 40);

        // G3 Fast Delivery (GCash): the ₱50 Fast fee is the rider's (tip).
        $o = $this->order($g, 'gcash', 'completed', 'paid', ['subtotal' => 100, 'system_fee' => 10, 'delivery_fee' => 40, 'rider_tip' => 50, 'total' => 200, 'delivery_speed' => 'fast'], $nov);
        $this->item($o, null, 100);
        $this->settlement($o, $g, 'gcash', 200, 100, 10);
        $this->riderEntry($o, 40);
        $this->riderEntry($o, 50, 'tip_posted');

        // G4 cash group order, lead Gloria Grill (₱300) + Roxas Cafe (₱200).
        $o = $this->order($g, 'cash', 'completed', 'paid', ['subtotal' => 500, 'system_fee' => 50, 'delivery_fee' => 60, 'total' => 610], $nov);
        $this->item($o, $g, 300);
        $this->item($o, $this->roxasCafe, 200);
        $this->settlement($o, $g, 'cod', 330, 264, 66);
        $this->settlement($o, $this->roxasCafe, 'cod', 220, 176, 44);
        $this->riderEntry($o, 60);

        // G5 GCash ride with a rate snapshot (Gloria): office share calculated, 200 − 80.
        $o = $this->ride('gcash', 'completed', 'paid', 200, 80, $nov, $this->towns['Gloria']);
        $this->riderEntry($o, 80);

        // G6 cash ride, no snapshot (town inferred from the driver): owed 100 − 40.
        $o = $this->ride('cash', 'completed', 'paid', 100, 40, $nov, null);
        $this->riderEntry($o, 40);

        // G7 cancelled, G8 pending, G9 failed payment, G10 ride completed but unpaid.
        $o = $this->order($g, 'cash', 'cancelled', 'pending', ['subtotal' => 300, 'total' => 300], null, ['cancelled_at' => $nov]);
        $this->item($o, null, 300);
        $o = $this->order($g, 'gcash', 'preparing', 'pending', ['subtotal' => 90, 'total' => 90], null, ['created_at' => $nov]);
        $this->item($o, null, 90);
        $o = $this->order($g, 'gcash', 'pending', 'failed', ['subtotal' => 70, 'total' => 70], null, ['created_at' => $nov]);
        $this->item($o, null, 70);
        $o = $this->ride('gcash', 'completed', 'pending', 150, 60, $nov, $this->towns['Gloria']);
        $this->riderEntry($o, 60); // not counted: the payment is not verified

        // G11 GCash food refunded ₱30 after settlement: office ₱10 needs review.
        $o = $this->order($g, 'gcash', 'completed', 'paid', ['subtotal' => 100, 'system_fee' => 10, 'delivery_fee' => 40, 'total' => 150], $nov);
        $this->item($o, null, 100);
        $settlement = $this->settlement($o, $g, 'gcash', 150, 100, 10);
        $this->riderEntry($o, 40);
        $refund = $this->refund($o, 30, 'succeeded', $nov);
        $this->walletDeduction($g, $settlement, $refund, -30);

        // G13 cancelled GCash order, refunded in full: never counted either way.
        $o = $this->order($g, 'gcash', 'cancelled', 'refunded', ['subtotal' => 120, 'total' => 120], null, ['cancelled_at' => $nov]);
        $this->item($o, null, 120);
        $this->refund($o, 120, 'succeeded', $nov);

        // G14 completed, paid reservation; G15 confirmed (pending).
        $this->booking($this->gloriaResort, 'completed', 'paid', 1500, 1500, $nov);
        $this->booking($this->gloriaResort, 'confirmed', 'unpaid', 800, 0, null, $nov);

        // G16 cashout paid, G17 cashout pending.
        $this->payout($this->gloriaDriver, 'paid', 500, $nov);
        $this->payout($this->gloriaDriver, 'pending', 200, null, $nov);

        // G18 ride cancellation fee collected online: 100% to the rider.
        $this->cancellationFee($this->gloriaDriver, 'collected', 30, $nov);

        // Outside the period: 23:30 PH on 31 Oct, and 00:30 PH on 1 Dec.
        foreach (['2026-10-31 15:30:00', '2026-11-30 16:30:00'] as $at) {
            $o = $this->order($g, 'cash', 'completed', 'paid', ['subtotal' => 999, 'total' => 999], $at);
            $this->item($o, null, 999);
            $this->settlement($o, $g, 'cod', 999, 799.2, 199.8);
        }

        // Roxas R1 cash food.
        $r = $this->roxasCafe;
        $o = $this->order($r, 'cash', 'completed', 'paid', ['subtotal' => 250, 'system_fee' => 25, 'delivery_fee' => 25, 'total' => 300], $nov);
        $this->item($o, null, 250);
        $this->settlement($o, $r, 'cod', 275, 220, 55);
        $this->riderEntry($o, 25);
    }

    /**
     * Hook for extra records. The Demonstration Mode test (MunicipalityTransactionReportDemoTest)
     * adds demo records here and re-runs every test in this class, which must still pass.
     */
    protected function seedExtraRecords(): void {}

    // ── Totals ────────────────────────────────────────────────────────────

    public function test_gloria_office_sees_its_hand_computed_totals(): void
    {
        $data = $this->report($this->offices['Gloria'], '/api/municipal/reports/transactions?'.self::PERIOD.'&per_page=100')
            ->assertOk()
            ->assertJsonPath('meta.total', 20)
            ->json('data');

        $this->assertEquals([
            'total_transactions' => 20,
            'completed_transactions' => 11,
            'needs_review' => 1,
            'total_value' => 2980.0,
            'office_recorded' => 118.0,
            'office_review' => 10.0,
            'office_calculated' => 120.0,
            'owed_by_driver' => 60.0,
            'business_earnings' => 722.0,
            'rider_earnings' => 430.0,
            'cashouts_paid' => 500.0,
            'refunds' => 30.0,
        ], $data['summary']['totals']);
        $this->assertNull($data['summary']['tracktour_earnings']);
        $this->assertSame([['id' => $this->towns['Gloria']->id, 'name' => 'Gloria']], $data['municipalities']);

        $rows = collect($data['rows']);
        $this->assertTrue($rows->every(fn ($r) => $r['municipality'] === 'Gloria' && $r['tracktour_earnings'] === null));
        $this->assertFalse($rows->contains(fn ($r) => in_array((float) $r['gross'], [999.0, 5000.0, 7000.0, 9000.0, 3000.0], true)));

        // The group order: Gloria's lead row keeps the order-level amounts.
        $lead = $rows->firstWhere('gross', 410);
        $this->assertEquals(264.0, $lead['business_amount']);
        $this->assertEquals(66.0, $lead['office_recorded']);
        $this->assertEquals(60.0, $lead['rider_amount']);
        $this->assertEquals(50.0, $lead['fees']);

        $ride = $rows->first(fn ($r) => $r['type'] === 'ride' && $r['payment_method'] === 'cash');
        $this->assertEquals(60.0, $ride['owed_by_driver']);
        $this->assertEquals(0.0, $ride['office_recorded']);
        $this->assertSame(['inferred_town', 'owed'], $ride['notes']);

        $gcashRide = $rows->first(fn ($r) => $r['type'] === 'ride' && $r['status'] === 'completed' && $r['payment_method'] === 'gcash');
        $this->assertEquals(120.0, $gcashRide['office_calculated']);
        $this->assertSame(['calculated'], $gcashRide['notes']);

        $this->assertSame(['reservation_commission'], $rows->firstWhere('gross', 1500)['notes']);
        $this->assertSame(['refund_not_counted'], $rows->firstWhere('gross', -120)['notes']);
        $this->assertSame(['needs_review'], $rows->first(fn ($r) => $r['office_review'] == 10)['notes']);
        $this->assertSame(1, $rows->where('status', 'unverified')->count()); // G10
        $this->assertSame(1, $rows->where('status', 'failed')->count()); // G9
        $this->assertSame(2, $rows->where('status', 'cancelled')->where('type', 'food')->count()); // G7, G13
        $this->assertSame(1, $rows->where('status', 'cancelled')->where('type', 'ride')->count()); // the fee's ride
        $this->assertFalse($rows->where('status', '<>', 'completed')->contains('counted', true));
    }

    public function test_roxas_office_sees_only_its_share_of_the_group_order(): void
    {
        $data = $this->report($this->offices['Roxas'], '/api/municipal/reports/transactions?'.self::PERIOD)
            ->assertOk()->json('data');

        $totals = $data['summary']['totals'];
        $this->assertSame(2, $totals['total_transactions']);
        $this->assertEquals(500.0, (float) $totals['total_value']);
        $this->assertEquals(99.0, (float) $totals['office_recorded']);
        $this->assertEquals(396.0, (float) $totals['business_earnings']);
        $this->assertEquals(25.0, (float) $totals['rider_earnings']);

        $part = collect($data['rows'])->firstWhere('gross', 200);
        $this->assertEquals(176.0, $part['business_amount']);
        $this->assertNull($part['rider_amount']);
        $this->assertEquals(0.0, $part['fees']);
    }

    public function test_bansud_sees_all_towns_with_subtotals_that_add_up(): void
    {
        $data = $this->report($this->bansudAdmin, '/api/admin/reports/transactions?'.self::PERIOD)
            ->assertOk()->json('data');

        $totals = $data['summary']['totals'];
        $this->assertSame(22, $totals['total_transactions']);
        $this->assertSame(13, $totals['completed_transactions']);
        $this->assertEquals(3480.0, (float) $totals['total_value']);
        $this->assertEquals(217.0, (float) $totals['office_recorded']);
        $this->assertEquals(1118.0, (float) $totals['business_earnings']);
        $this->assertEquals(455.0, (float) $totals['rider_earnings']);

        $byTown = collect($data['summary']['municipalities'])->keyBy('municipality');
        $this->assertSame(['Gloria', 'Roxas'], $byTown->keys()->all());
        foreach (['total_transactions', 'total_value', 'office_recorded', 'business_earnings', 'rider_earnings', 'owed_by_driver'] as $key) {
            $this->assertEqualsWithDelta($totals[$key], $byTown->sum($key), 0.001, $key);
        }

        // Seven real towns to choose from; the demo town is not one of them.
        $this->assertSame(['Bansud', 'Bongabong', 'Bulalacao', 'Gloria', 'Mansalay', 'Pinamalayan', 'Roxas'], array_column($data['municipalities'], 'name'));

        // One town: identical to that office's own report.
        $gloria = $this->report($this->bansudAdmin, '/api/admin/reports/transactions?'.self::PERIOD.'&municipality_id='.$this->towns['Gloria']->id)
            ->assertOk()->json('data.summary.totals');
        $own = $this->report($this->offices['Gloria'], '/api/municipal/reports/transactions?'.self::PERIOD)->json('data.summary.totals');
        $this->assertEquals($own, $gloria);

        $this->report($this->bansudAdmin, '/api/admin/reports/transactions?municipality_id=999999')
            ->assertStatus(422)->assertJsonValidationErrors('municipality_id');
    }

    // ── Filters and paging ────────────────────────────────────────────────

    public function test_filters_and_pages_use_the_same_rows_as_the_summary(): void
    {
        $base = '/api/municipal/reports/transactions?'.self::PERIOD;
        $office = $this->offices['Gloria'];

        $rides = $this->report($office, $base.'&type=ride')->assertOk()->json('data');
        $this->assertCount(4, $rides['rows']); // G5, G6, G10 + the ride cancelled before the fee
        $this->assertSame(4, $rides['summary']['totals']['total_transactions']);
        $this->assertEquals(300.0, (float) $rides['summary']['totals']['total_value']);
        $this->assertSame('ride', $rides['filters']['type']);

        $cash = $this->report($office, $base.'&payment_method=cash&status=completed')->assertOk()->json('data');
        $this->assertTrue(collect($cash['rows'])->every(fn ($r) => $r['payment_method'] === 'cash' && $r['status'] === 'completed'));
        $this->assertSame(3, $cash['summary']['totals']['total_transactions']); // G1, G4, G6

        $fast = $this->report($office, $base.'&type=fast_delivery')->json('data');
        $this->assertEquals(50.0, $fast['rows'][0]['fast_fee']);
        $this->assertEquals(90.0, $fast['rows'][0]['rider_amount']);

        $page1 = $this->report($office, $base.'&per_page=5&page=1')->assertOk();
        $page4 = $this->report($office, $base.'&per_page=5&page=4')->assertOk();
        $page1->assertJsonPath('meta.total', 20)->assertJsonPath('meta.last_page', 4);
        $this->assertCount(5, $page4->json('data.rows'));
        $this->assertEquals($page1->json('data.summary'), $page4->json('data.summary'));
        $keys = collect(range(1, 4))->flatMap(fn ($p) => $this->report($office, $base."&per_page=5&page={$p}")->json('data.rows.*.key'));
        $this->assertSame(20, $keys->unique()->count());

        $this->report($office, $base.'&type=bogus')->assertStatus(422);
        $this->report($office, '/api/municipal/reports/transactions?from=2024-01-01&to=2026-01-01')->assertStatus(422);
        $this->report($office, $base.'&per_page=500')->assertStatus(422);
    }

    public function test_philippine_day_boundaries_decide_the_period(): void
    {
        $data = $this->report($this->offices['Gloria'], '/api/municipal/reports/transactions?from=2026-12-01&to=2026-12-01')
            ->assertOk()->json('data');
        $this->assertSame(1, $data['summary']['totals']['total_transactions']);
        $this->assertSame('2026-12-01 00:30', $data['rows'][0]['date']);

        $oct = $this->report($this->offices['Gloria'], '/api/municipal/reports/transactions?from=2026-10-31&to=2026-10-31')->json('data');
        $this->assertSame('2026-10-31 23:30', $oct['rows'][0]['date']);
        $this->assertSame(1, $oct['summary']['totals']['total_transactions']);
    }

    // ── Access ────────────────────────────────────────────────────────────

    public function test_each_of_the_seven_offices_sees_only_its_own_municipality(): void
    {
        foreach ($this->offices as $name => $office) {
            $own = $this->report($office, '/api/municipal/reports/transactions?'.self::PERIOD)->assertOk()->json('data');
            $this->assertSame([$name], array_column($own['municipalities'], 'name'), $name);
            $this->assertTrue(collect($own['rows'])->every(fn ($r) => $r['municipality'] === $name), $name);

            $this->report($office, '/api/municipal/reports/transactions?municipality_id='.$this->towns[$name]->id)->assertOk();

            foreach ($this->towns as $otherName => $other) {
                if ($otherName === $name) {
                    continue;
                }
                $this->report($office, '/api/municipal/reports/transactions?'.self::PERIOD.'&municipality_id='.$other->id)
                    ->assertForbidden()
                    ->assertJsonMissingPath('data.rows');
            }

            // A town office never reaches the Bansud (all towns) route.
            $this->report($office, '/api/admin/reports/transactions')->assertForbidden();
        }
    }

    public function test_a_cross_town_request_is_logged(): void
    {
        $this->report($this->offices['Roxas'], '/api/municipal/reports/transactions?municipality_id='.$this->towns['Bansud']->id)
            ->assertForbidden();
        $this->report($this->offices['Roxas'], '/api/municipal/reports/transactions?municipality_id[]=1')->assertForbidden();

        $logs = ActivityLog::where('action', 'reports.transactions.denied')->get();
        $this->assertCount(2, $logs);
        $this->assertSame($this->offices['Roxas']->id, $logs[0]->user_id);
        $this->assertSame(ActivityLog::TYPE_SECURITY, $logs[0]->type);
        $this->assertStringContainsString('"'.$this->towns['Bansud']->id.'"', $logs[0]->description);
        $this->assertStringContainsString('Roxas Tourism Office', $logs[0]->description);
    }

    public function test_signed_out_visitors_cannot_open_any_report(): void
    {
        // Before any actingAs(): a test login carries over to later requests.
        $this->getJson('/api/admin/reports/transactions')->assertUnauthorized();
        $this->getJson('/api/municipal/reports/transactions')->assertUnauthorized();
    }

    public function test_other_accounts_cannot_open_any_report(): void
    {
        $accounts = [
            $this->tourist,
            $this->gloriaDriver,
            User::find($this->gloriaGrill->owner_id),
            $this->user('staff', $this->towns['Gloria']),
        ];
        foreach ($accounts as $user) {
            $this->report($user, '/api/admin/reports/transactions')->assertForbidden();
            $this->report($user, '/api/municipal/reports/transactions')->assertForbidden();
        }
    }

    public function test_the_demo_column_check_runs_once_per_table_not_per_query(): void
    {
        $schemaQueries = 0;
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$schemaQueries) {
            if (str_contains($query->sql, 'pragma_table_xinfo') || str_contains($query->sql, 'information_schema')) {
                $schemaQueries++;
            }
        });

        // One request = list + count + summary + subtotals: at most one check each for users, businesses, municipalities.
        $this->report($this->bansudAdmin, '/api/admin/reports/transactions?'.self::PERIOD)->assertOk();
        $this->assertLessThanOrEqual(3, $schemaQueries);

        $report = app(\App\Services\Reports\MunicipalityTransactionReport::class);
        $filters = \App\Services\Reports\TransactionReportFilters::fromRequest(
            \Illuminate\Http\Request::create('/', 'GET', ['from' => '2026-11-01', 'to' => '2026-11-30']),
            [$this->towns['Gloria']->id], null);
        $schemaQueries = 0;
        $report->paginate($filters);
        $report->summary($filters);
        $report->rows($filters);
        $report->count($filters);
        // users, businesses, municipalities: exactly one check each across four report calls.
        $this->assertSame(3, $schemaQueries, 'checked once per table for the whole report');
    }

    // ── Exports ───────────────────────────────────────────────────────────

    public function test_the_excel_export_has_the_same_rows_and_totals_as_the_screen(): void
    {
        $url = '/api/municipal/reports/transactions/export?format=xlsx&'.self::PERIOD;
        $response = $this->report($this->offices['Gloria'], $url)->assertOk();

        $this->assertStringContainsString('spreadsheetml', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('tracktour-transactions-gloria-2026-11-01-to-2026-11-30.xlsx', $response->headers->get('Content-Disposition'));

        $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->baseResponse->getFile()->getPathname());
        $summary = $book->getSheetByName('Summary');
        $values = [];
        foreach ($summary->getRowIterator() as $row) {
            $values[(string) $summary->getCell('A'.$row->getRowIndex())->getValue()] = $summary->getCell('B'.$row->getRowIndex())->getValue();
        }
        $this->assertSame('Gloria', $values['Municipality']);
        $this->assertSame('November 1, 2026 – November 30, 2026', $values['Reporting period']);
        $this->assertSame('Gloria Tourism Office', $values['Reporting office']);
        $this->assertEquals(2980, $values['Total transaction value']);
        $this->assertEquals(118, $values['Tourism Office earnings (recorded; TrackTour period share not yet deducted)']);
        $this->assertStringStartsWith('—', $values['TrackTour system earnings']);
        $this->assertEquals(60, $values['WARNING Owed by driver, not verified (not collected)']);
        $this->assertArrayNotHasKey('Subtotals by municipality', $values);

        $rows = $book->getSheetByName('Transactions');
        $last = $rows->getHighestRow();
        $this->assertSame(20 + 2, $last); // heading + 20 rows + totals
        $headings = $rows->rangeToArray('A1:'.$rows->getHighestColumn().'1')[0];
        $bottom = fn (string $heading) => $rows->getCell([array_search($heading, $headings, true) + 1, $last])->getCalculatedValue();
        $this->assertEquals(2980, $bottom('Gross amount'));
        $this->assertEquals(118, $bottom('Tourism Office share (recorded)'));
        $this->assertEquals(722, $bottom('Business earnings (not office income)'));
        $this->assertEquals(430, $bottom('Rider earnings (not office income)'));
        $this->assertEquals(120, $bottom('Office share (calculated, not collected)'));

        // Same filters as the screen: only rides.
        $rides = $this->report($this->offices['Gloria'], $url.'&type=ride')->assertOk();
        $this->assertSame(4 + 2, \PhpOffice\PhpSpreadsheet\IOFactory::load($rides->baseResponse->getFile()->getPathname())
            ->getSheetByName('Transactions')->getHighestRow());
    }

    public function test_bansud_all_town_export_has_subtotals_and_the_pdf_is_a_pdf(): void
    {
        $xlsx = $this->report($this->bansudAdmin, '/api/admin/reports/transactions/export?format=xlsx&'.self::PERIOD)->assertOk();
        $summary = \PhpOffice\PhpSpreadsheet\IOFactory::load($xlsx->baseResponse->getFile()->getPathname())->getSheetByName('Summary');
        $labels = array_map(fn ($r) => $r[0], $summary->toArray());
        $this->assertContains('Subtotals by municipality', $labels);
        $this->assertContains('Gloria', $labels);
        $this->assertContains('Roxas', $labels);

        $pdf = $this->report($this->bansudAdmin, '/api/admin/reports/transactions/export?format=pdf&'.self::PERIOD.'&municipality_id='.$this->towns['Roxas']->id)
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('tracktour-transactions-roxas-', $pdf->headers->get('Content-Disposition'));
    }

    public function test_every_export_is_logged_with_its_filters(): void
    {
        $this->report($this->offices['Gloria'], '/api/municipal/reports/transactions/export?format=pdf&type=ride&'.self::PERIOD)->assertOk();

        $log = ActivityLog::where('action', 'reports.transactions.export')->sole();
        $this->assertSame($this->offices['Gloria']->id, $log->user_id);
        $this->assertSame(ActivityLog::TYPE_FINANCIAL, $log->type);
        $entry = json_decode($log->description, true);
        $this->assertSame('pdf', $entry['format']);
        $this->assertSame('Gloria Tourism Office', $entry['office']);
        $this->assertSame(['from' => '2026-11-01', 'to' => '2026-11-30', 'municipality_id' => $this->towns['Gloria']->id, 'type' => 'ride', 'status' => null, 'payment_method' => null], $entry['filters']);
        $this->assertSame(4, $entry['rows']);
        $this->assertNotEmpty($entry['exported_at']);
    }

    public function test_exports_follow_the_same_access_rules_and_limits(): void
    {
        $base = '/api/municipal/reports/transactions/export?format=xlsx&'.self::PERIOD;

        $this->report($this->offices['Gloria'], $base.'&municipality_id='.$this->towns['Roxas']->id)->assertForbidden();
        $this->report($this->offices['Gloria'], '/api/admin/reports/transactions/export?format=xlsx')->assertForbidden();
        $this->report($this->tourist, $base)->assertForbidden();
        $this->report($this->offices['Gloria'], '/api/municipal/reports/transactions/export?'.self::PERIOD)->assertStatus(422);
        $this->report($this->offices['Gloria'], '/api/municipal/reports/transactions/export?format=csv&'.self::PERIOD)->assertStatus(422);

        \App\Services\Reports\TransactionReportExporter::$maxPdfRows = 5;
        try {
            $this->report($this->offices['Gloria'], '/api/municipal/reports/transactions/export?format=pdf&'.self::PERIOD)
                ->assertStatus(422)
                ->assertJsonPath('message', 'This export would have 20 rows; the PDF limit is 5. Narrow the dates or filters and try again.');
        } finally {
            \App\Services\Reports\TransactionReportExporter::$maxPdfRows = 2000;
        }

        $this->assertSame(1, ActivityLog::where('action', 'reports.transactions.denied')->count());
        $this->assertSame(0, ActivityLog::where('action', 'reports.transactions.export')->count());
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    protected function report(User $user, string $url): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'sanctum')->getJson($url);
    }

    protected function user(string $role, ?Municipality $town, bool $demo = false): User
    {
        $user = new User([
            'name' => ucfirst($role).' '.Str::random(4),
            'email' => Str::lower($role.'.'.Str::random(10)).'@example.com',
            'password' => 'Password123!',
            'role' => $role,
            'account_status' => User::ACCOUNT_STATUS_APPROVED,
            'municipality_id' => $town?->id,
        ]);
        if ($demo) {
            $user->forceFill(['is_demo' => true]); // Demonstration Mode column
        }
        $user->save();

        return $user;
    }

    protected function business(Municipality $town, string $name): Business
    {
        return Business::create([
            'owner_id' => $this->user(User::ROLE_BUSINESS_OWNER, $town)->id,
            'business_category_id' => $this->category->id,
            'municipality_id' => $town->id,
            'business_name' => $name,
            'status' => 'approved',
        ]);
    }

    protected function order(Business $business, string $method, string $status, string $payment, array $money, ?string $completedAt, array $extra = [], ?User $customer = null): int
    {
        $this->seq++;

        return DB::table('orders')->insertGetId(array_merge([
            'order_number' => 'TST-'.$this->seq,
            'business_id' => $business->id,
            'user_id' => ($customer ?? $this->tourist)->id,
            'customer_name' => 'Test',
            'order_type' => 'delivery',
            'delivery_speed' => 'standard',
            'payment_method' => $method,
            'payment_status' => $payment,
            'status' => $status,
            'subtotal' => 0, 'delivery_fee' => 0, 'rider_tip' => 0, 'system_fee' => 0, 'discount' => 0,
            'completed_at' => $completedAt,
            'created_at' => $completedAt ?? '2026-11-15 01:00:00',
            'updated_at' => $completedAt ?? '2026-11-15 01:00:00',
        ], $money, $extra));
    }

    protected function ride(string $method, string $status, string $payment, float $fare, float $commission, string $completedAt, ?Municipality $snapshotTown, ?User $driver = null): int
    {
        $this->seq++;
        $id = DB::table('orders')->insertGetId([
            'order_number' => 'TRP-'.$this->seq,
            'user_id' => $this->tourist->id,
            'customer_name' => 'Test',
            'order_type' => 'transport',
            'payment_method' => $method,
            'payment_status' => $payment,
            'status' => $status,
            'subtotal' => 0, 'delivery_fee' => 0, 'rider_tip' => 0, 'system_fee' => 0, 'discount' => 0,
            'total' => $fare,
            'completed_at' => $completedAt,
            'created_at' => $completedAt,
            'updated_at' => $completedAt,
        ]);
        DB::table('deliveries')->insert([
            'order_id' => $id,
            'rider_id' => ($driver ?? $this->gloriaDriver)->id,
            'rider_commission' => $commission,
            'status' => 'delivered',
            'created_at' => $completedAt,
            'updated_at' => $completedAt,
        ]);
        if ($snapshotTown) {
            DB::table('commission_rate_snapshots')->insert([
                'order_id' => $id,
                'municipality_id' => $snapshotTown->id,
                'context' => 'ride_accepted',
                'rates' => '{}',
                'fingerprint' => str_repeat('a', 64),
                'captured_at' => $completedAt,
                'created_at' => $completedAt,
                'updated_at' => $completedAt,
            ]);
        }

        return $id;
    }

    protected function item(int $orderId, ?Business $business, float $subtotal): void
    {
        DB::table('order_items')->insert([
            'order_id' => $orderId,
            'business_id' => $business?->id,
            'product_name' => 'Dish',
            'quantity' => 1,
            'unit_price' => $subtotal,
            'subtotal' => $subtotal,
            'status' => 'ready',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function settlement(int $orderId, Business $business, string $source, float $base, float $restaurant, float $platform): int
    {
        return DB::table('order_settlements')->insertGetId([
            'settlement_number' => 'STL-'.$orderId.'-'.$business->id,
            'order_id' => $orderId,
            'business_id' => $business->id,
            'source' => $source,
            'payment_method' => $source === 'cod' ? 'cash' : 'gcash',
            'settlement_base' => $base,
            'restaurant_amount' => $restaurant,
            'platform_amount' => $platform,
            'status' => 'settled',
            'settled_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function riderEntry(int $orderId, float $amount, string $type = 'earning_posted'): void
    {
        $this->seq++;
        DB::table('rider_earning_entries')->insert([
            'rider_id' => $this->gloriaDriver->id,
            'order_id' => $orderId,
            'entry_type' => $type,
            'bucket' => 'earned',
            'amount' => $amount,
            'actor_role' => 'system',
            'idempotency_key' => 'test-'.$this->seq,
            'created_at' => now(),
        ]);
    }

    protected function refund(int $orderId, float $amount, string $status, string $at): int
    {
        $this->seq++;

        return DB::table('refunds')->insertGetId([
            'refund_number' => 'RF-'.$this->seq,
            'order_id' => $orderId,
            'user_id' => $this->tourist->id,
            'amount' => $amount,
            'status' => $status,
            'refunded_at' => $status === 'succeeded' ? $at : null,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    protected function walletDeduction(Business $business, int $settlementId, int $refundId, float $amount): void
    {
        $wallet = DB::table('restaurant_wallets')->where('business_id', $business->id)->value('id')
            ?? DB::table('restaurant_wallets')->insertGetId(['business_id' => $business->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('restaurant_wallet_transactions')->insert([
            'transaction_number' => 'RWT-REF-'.$refundId,
            'wallet_id' => $wallet,
            'business_id' => $business->id,
            'order_settlement_id' => $settlementId,
            'refund_id' => $refundId,
            'type' => 'refund_deduction',
            'amount' => $amount,
            'available_balance_before' => 100, 'available_balance_after' => 100 + $amount,
            'pending_balance_before' => 0, 'pending_balance_after' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function booking(Business $business, string $status, string $payment, float $total, float $paid, ?string $completedAt, ?string $createdAt = null): void
    {
        $this->seq++;
        DB::table('bookings')->insert([
            'booking_number' => 'BK-'.$this->seq,
            'business_id' => $business->id,
            'user_id' => $this->tourist->id,
            'customer_name' => 'Test',
            'booking_type' => 'resort',
            'status' => $status,
            'payment_status' => $payment,
            'payment_option' => 'pay_at_resort',
            'subtotal' => $total,
            'total_amount' => $total,
            'paid_amount' => $paid,
            'check_in_date' => '2026-11-14',
            'completed_at' => $completedAt,
            'created_at' => $createdAt ?? $completedAt,
            'updated_at' => $createdAt ?? $completedAt,
        ]);
    }

    protected function payout(User $rider, string $status, float $amount, ?string $paidAt, ?string $requestedAt = null): void
    {
        $this->seq++;
        DB::table('rider_payouts')->insert([
            'rider_id' => $rider->id,
            'payout_number' => 'PO-'.$this->seq,
            'amount' => $amount,
            'status' => $status,
            'paid_amount' => $status === 'paid' ? $amount : null,
            'paid_at' => $paidAt,
            'requested_at' => $requestedAt ?? $paidAt,
            'created_at' => $requestedAt ?? $paidAt,
            'updated_at' => $requestedAt ?? $paidAt,
        ]);
    }

    protected function cancellationFee(User $rider, string $status, float $amount, string $at): void
    {
        $ride = $this->ride('gcash', 'cancelled', 'pending', 0, 0, $at, null);
        DB::table('ride_cancellation_penalties')->insert([
            'cancelled_order_id' => $ride,
            'delivery_id' => DB::table('deliveries')->where('order_id', $ride)->value('id'),
            'tourist_id' => $this->tourist->id,
            'compensated_rider_id' => $rider->id,
            'penalty_amount' => $amount,
            'seconds_after_acceptance' => 300,
            'status' => $status,
            'collection_method' => 'online',
            'received_amount' => $amount,
            'collected_at' => $at,
            'cancelled_at' => $at,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }
}
