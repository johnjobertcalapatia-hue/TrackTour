<?php

namespace App\Services\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Municipality Transaction Report: one read-only source for the on-screen
 * table, the summary figures and the Excel / PDF exports.
 *
 * Every amount is read from an existing record; nothing is written. The exact
 * formula of every column is in docs/municipality-reports-plan.md §7. In short:
 * - "recorded" office share = order_settlements.platform_amount;
 * - a ride's office share is only ever "calculated" (GCash) or "owed by driver,
 *   not verified" (cash), never recorded or collected;
 * - TrackTour earnings are unavailable (no allocation records yet);
 * - only rows with counts = 1 add to the totals;
 * - demo towns, businesses, riders and customers are always excluded. Each
 *   exclusion applies where its table has the is_demo column (Demonstration
 *   Mode); a table without the column cannot hold a demo record. The column
 *   check runs once per table per report, never per query or row.
 */
class MunicipalityTransactionReport
{
    /** Order statuses that mean the order was fulfilled. */
    private const DONE = "('completed','delivered')";

    /** Rider earnings ledger entries that are earnings (not cashout movements). */
    private const EARNING_ENTRIES = "('earning_posted','tip_posted','adjustment')";

    /** Money columns, in display order. */
    public const MONEY = [
        'gross', 'paid_amount', 'business_amount', 'rider_amount', 'office_recorded',
        'office_review', 'office_calculated', 'owed_by_driver', 'fees', 'fast_fee',
        'deductions', 'refunds_amount',
    ];

    public const NOTES = [
        'inferred_town' => 'Municipality inferred from the driver\'s current town (no rate snapshot for this ride).',
        'calculated' => 'Calculated from historical records (fare − driver commission), not a recorded entry. Not counted as collected.',
        'owed' => 'Owed by driver, not verified: the driver collected the cash and no remittance is recorded. Not counted as collected.',
        'needs_review' => 'Refunded after settlement: no record of how much of the office share was reversed. Not counted as collected.',
        'no_settlement' => 'No settlement recorded for this restaurant (e.g. a GCash group order is settled to the first restaurant only).',
        'reservation_commission' => 'Reservation commission not yet implemented: ₱0 recorded office share.',
        'refund_not_counted' => 'Refund of an order that was never counted as completed, so it does not reduce the totals.',
    ];

    /**
     * One page of rows, newest first.
     */
    public function paginate(TransactionReportFilters $filters): LengthAwarePaginator
    {
        $page = $this->filtered($filters)
            ->orderByDesc('r.report_at')->orderBy('r.type')->orderByDesc('r.source_id')->orderBy('r.business_id')
            ->paginate($filters->perPage, ['*'], 'page', $filters->page);

        $page->setCollection($page->getCollection()->map(fn ($row) => $this->present($row)));

        return $page;
    }

    /**
     * Every row (for exports), newest first. The caller enforces the row cap.
     */
    public function rows(TransactionReportFilters $filters): Collection
    {
        return $this->filtered($filters)
            ->orderByDesc('r.report_at')->orderBy('r.type')->orderByDesc('r.source_id')->orderBy('r.business_id')
            ->get()
            ->map(fn ($row) => $this->present($row));
    }

    public function count(TransactionReportFilters $filters): int
    {
        return $this->filtered($filters)->count();
    }

    /**
     * Summary totals over the filtered rows, plus a subtotal per municipality.
     */
    public function summary(TransactionReportFilters $filters): array
    {
        $aggregates = implode(', ', [
            'COUNT(*) AS total_transactions',
            'SUM(r.counts) AS completed_transactions',
            "SUM(CASE WHEN r.counts = 1 AND r.type <> 'cashout' THEN r.gross ELSE 0 END) AS total_value",
            'SUM(CASE WHEN r.counts = 1 THEN r.office_recorded ELSE 0 END) AS office_recorded',
            'SUM(CASE WHEN r.counts = 1 THEN r.office_review ELSE 0 END) AS office_review',
            'SUM(CASE WHEN r.counts = 1 THEN r.office_calculated ELSE 0 END) AS office_calculated',
            'SUM(CASE WHEN r.counts = 1 THEN r.owed_by_driver ELSE 0 END) AS owed_by_driver',
            "SUM(CASE WHEN r.counts = 1 OR (r.type = 'refund' AND r.status = 'completed') THEN COALESCE(r.business_amount, 0) ELSE 0 END) AS business_earnings",
            'SUM(CASE WHEN r.counts = 1 THEN COALESCE(r.rider_amount, 0) ELSE 0 END) AS rider_earnings',
            "SUM(CASE WHEN r.counts = 1 AND r.type = 'cashout' THEN r.gross ELSE 0 END) AS cashouts_paid",
            "SUM(CASE WHEN r.counts = 1 AND r.type = 'refund' THEN -r.gross ELSE 0 END) AS refunds",
            'SUM(CASE WHEN r.office_review > 0 THEN 1 ELSE 0 END) AS needs_review',
        ]);

        $totals = $this->filtered($filters)->select(DB::raw($aggregates))->first();
        $byTown = $this->filtered($filters)
            ->select(DB::raw('r.municipality_id, m.name AS municipality_name, '.$aggregates))
            ->groupBy('r.municipality_id', 'm.name')
            ->orderBy('m.name')
            ->get();

        return [
            'totals' => $this->numbers($totals),
            'municipalities' => $byTown->map(fn ($row) => [
                'municipality_id' => (int) $row->municipality_id,
                'municipality' => $row->municipality_name,
            ] + $this->numbers($row))->values()->all(),
            // Unavailable until the earnings allocation records exist (§R Stage 3).
            'tracktour_earnings' => null,
        ];
    }

    private function numbers(?object $row): array
    {
        $out = [];
        foreach (['total_transactions', 'completed_transactions', 'needs_review'] as $key) {
            $out[$key] = (int) ($row->{$key} ?? 0);
        }
        foreach (['total_value', 'office_recorded', 'office_review', 'office_calculated', 'owed_by_driver',
            'business_earnings', 'rider_earnings', 'cashouts_paid', 'refunds'] as $key) {
            $out[$key] = round((float) ($row->{$key} ?? 0), 2);
        }

        return $out;
    }

    /**
     * The union of every transaction source, restricted to the caller's towns,
     * real (non-demo) towns and the filters.
     */
    private function filtered(TransactionReportFilters $f): Builder
    {
        $union = $this->food()
            ->unionAll($this->rides())
            ->unionAll($this->reservations())
            ->unionAll($this->cashouts())
            ->unionAll($this->compensationPayouts())
            ->unionAll($this->refunds())
            ->unionAll($this->cancellationFees());

        $ids = $f->municipalityId !== null ? array_values(array_intersect($f->municipalityIds, [$f->municipalityId])) : $f->municipalityIds;

        return DB::query()->fromSub($union, 'r')
            ->join('municipalities as m', 'm.id', '=', 'r.municipality_id')
            ->tap(fn ($q) => $this->realOnly($q, 'm', 'municipalities'))
            ->whereIn('r.municipality_id', $ids === [] ? [0] : $ids)
            ->whereBetween('r.report_at', [$f->startUtc(), $f->endUtc()])
            ->when($f->type, fn ($q, $type) => $q->where('r.type', $type))
            ->when($f->status, fn ($q, $status) => $q->where('r.status', $status))
            ->when($f->method, fn ($q, $method) => $q->where('r.payment_method', $method))
            ->select('r.*', 'm.name as municipality_name');
    }

    /** Shared report status of an orders row (alias o). */
    private function orderStatus(string $o = 'o'): string
    {
        return "CASE WHEN {$o}.status IN ('cancelled','rejected') THEN 'cancelled'"
            ." WHEN {$o}.payment_status = 'failed' THEN 'failed'"
            ." WHEN {$o}.status IN ".self::DONE." AND {$o}.payment_status IN ('paid','refunded') THEN 'completed'"
            ." WHEN {$o}.status IN ".self::DONE." THEN 'unverified'"
            ." ELSE 'pending' END";
    }

    private function orderReportAt(string $o = 'o'): string
    {
        return "CASE WHEN {$o}.status IN ".self::DONE." THEN COALESCE({$o}.completed_at, {$o}.updated_at)"
            ." WHEN {$o}.status IN ('cancelled','rejected') THEN COALESCE({$o}.cancelled_at, {$o}.updated_at)"
            ." ELSE {$o}.created_at END";
    }

    /** A ride's town: its rate snapshot's town, else the latest driver's town. */
    private function rideSnapshotTown(string $o = 'o'): string
    {
        return "(SELECT s.municipality_id FROM commission_rate_snapshots s WHERE s.order_id = {$o}.id"
            ." AND s.context = 'ride_accepted' ORDER BY s.id DESC LIMIT 1)";
    }

    private function latestDelivery(string $column, string $o = 'o'): string
    {
        return "(SELECT dl.{$column} FROM deliveries dl WHERE dl.order_id = {$o}.id ORDER BY dl.id DESC LIMIT 1)";
    }

    private function riderTown(string $o = 'o'): string
    {
        return '(SELECT u.municipality_id FROM users u WHERE u.id = '.$this->latestDelivery('rider_id', $o).')';
    }

    /** @var array<string, bool> whether each table has the is_demo column (checked once per report) */
    private array $demoColumns = [];

    /** Whether $table has Demonstration Mode's is_demo column. Checked once per table per report. */
    public function hasDemoColumn(string $table): bool
    {
        return $this->demoColumns[$table] ??= Schema::hasColumn($table, 'is_demo');
    }

    /** Keeps only real rows of $alias, where the table can hold demo rows at all. */
    private function realOnly(Builder $q, string $alias, string $table): Builder
    {
        return $this->hasDemoColumn($table) ? $q->where("{$alias}.is_demo", false) : $q;
    }

    /** Excludes rows whose account ($idExpression, a users.id) is a demo account. */
    private function noDemoAccount(Builder $q, string $alias, string $idExpression): Builder
    {
        if (! $this->hasDemoColumn('users')) {
            return $q;
        }

        return $q->whereNotExists(fn ($s) => $s->selectRaw('1')->from("users as {$alias}")
            ->whereRaw("{$alias}.id = {$idExpression}")->where("{$alias}.is_demo", true));
    }

    /** Excludes orders placed by demo accounts (defence in depth). */
    private function realCustomer(Builder $q, string $o = 'o'): Builder
    {
        return $this->noDemoAccount($q, 'cu', "{$o}.user_id");
    }

    private function food(): Builder
    {
        $itemFood = 'oi.unit_price * (oi.quantity - COALESCE(oi.cancelled_quantity, 0))';
        $parts = DB::table('order_items as oi')
            ->join('orders as po', 'po.id', '=', 'oi.order_id')
            ->where('po.order_type', '<>', 'transport')
            ->selectRaw("oi.order_id, COALESCE(oi.business_id, po.business_id) AS business_id, SUM({$itemFood}) AS food")
            ->groupBy('oi.order_id', DB::raw('COALESCE(oi.business_id, po.business_id)'));

        $otherFood = "(SELECT COALESCE(SUM(oi2.unit_price * (oi2.quantity - COALESCE(oi2.cancelled_quantity, 0))), 0)"
            .' FROM order_items oi2 WHERE oi2.order_id = o.id AND oi2.business_id IS NOT NULL AND oi2.business_id <> o.business_id)';
        $lead = 'p.business_id = o.business_id';
        $status = $this->orderStatus();
        $refunded = "EXISTS (SELECT 1 FROM refunds rf WHERE rf.order_id = o.id AND rf.status = 'succeeded')";
        $settled = "os.id IS NOT NULL";
        $riderEarnings = '(SELECT SUM(e.amount) FROM rider_earning_entries e WHERE e.order_id = o.id AND e.entry_type IN '.self::EARNING_ENTRIES.')';

        $q = DB::query()->fromSub($parts, 'p')
            ->join('orders as o', 'o.id', '=', 'p.order_id')
            ->join('businesses as b', 'b.id', '=', 'p.business_id')
            ->leftJoin('order_settlements as os', fn ($j) => $j->on('os.order_id', '=', 'o.id')
                ->on('os.business_id', '=', 'p.business_id')->where('os.status', '=', 'settled'))
            ->whereNull('o.deleted_at')
            ->tap(fn ($q) => $this->realOnly($q, 'b', 'businesses'))
            ->selectRaw(implode(', ', [
                "CASE WHEN o.delivery_speed = 'fast' THEN 'fast_delivery' ELSE 'food' END AS type",
                'o.id AS source_id',
                'p.business_id AS business_id',
                'b.municipality_id AS municipality_id',
                '0 AS municipality_inferred',
                'b.business_name AS party_name',
                'o.order_number AS reference',
                'o.payment_method AS payment_method',
                "{$status} AS status",
                $this->orderReportAt().' AS report_at',
                "CASE WHEN {$lead} THEN o.total - {$otherFood} ELSE p.food END AS gross",
                'NULL AS paid_amount',
                "CASE WHEN {$settled} THEN os.restaurant_amount ELSE NULL END AS business_amount",
                "CASE WHEN {$lead} THEN {$riderEarnings} ELSE NULL END AS rider_amount",
                "CASE WHEN {$settled} AND NOT {$refunded} THEN os.platform_amount ELSE 0 END AS office_recorded",
                "CASE WHEN {$settled} AND {$refunded} THEN os.platform_amount ELSE 0 END AS office_review",
                '0 AS office_calculated',
                '0 AS owed_by_driver',
                "CASE WHEN {$lead} THEN o.system_fee ELSE 0 END AS fees",
                "CASE WHEN {$lead} AND o.delivery_speed = 'fast' THEN o.rider_tip ELSE 0 END AS fast_fee",
                "CASE WHEN {$lead} THEN o.discount ELSE 0 END AS deductions",
                '0 AS refunds_amount',
                "CASE WHEN {$status} = 'completed' THEN 1 ELSE 0 END AS counts",
            ]));

        return $this->realCustomer($q);
    }

    private function rides(): Builder
    {
        $status = $this->orderStatus();
        $commission = $this->latestDelivery('rider_commission');
        $remainder = "COALESCE(o.total - {$commission}, 0)";
        $snapshot = $this->rideSnapshotTown();
        $riderId = $this->latestDelivery('rider_id');

        $q = DB::table('orders as o')
            ->where('o.order_type', 'transport')
            ->whereNull('o.deleted_at')
            ->tap(fn ($q) => $this->noDemoAccount($q, 'du', $riderId))
            ->selectRaw(implode(', ', [
                "'ride' AS type",
                'o.id AS source_id',
                'NULL AS business_id',
                "COALESCE({$snapshot}, {$this->riderTown()}) AS municipality_id",
                "CASE WHEN {$snapshot} IS NULL THEN 1 ELSE 0 END AS municipality_inferred",
                "(SELECT u.name FROM users u WHERE u.id = {$riderId}) AS party_name",
                'o.order_number AS reference',
                'o.payment_method AS payment_method',
                "{$status} AS status",
                $this->orderReportAt().' AS report_at',
                'o.total AS gross',
                'NULL AS paid_amount',
                'NULL AS business_amount',
                '(SELECT SUM(e.amount) FROM rider_earning_entries e WHERE e.order_id = o.id AND e.entry_type IN '.self::EARNING_ENTRIES.') AS rider_amount',
                '0 AS office_recorded',
                '0 AS office_review',
                "CASE WHEN {$status} = 'completed' AND o.payment_method <> 'cash' THEN {$remainder} ELSE 0 END AS office_calculated",
                "CASE WHEN {$status} = 'completed' AND o.payment_method = 'cash' THEN {$remainder} ELSE 0 END AS owed_by_driver",
                '0 AS fees',
                '0 AS fast_fee',
                'o.discount AS deductions',
                '0 AS refunds_amount',
                "CASE WHEN {$status} = 'completed' THEN 1 ELSE 0 END AS counts",
            ]));

        return $this->realCustomer($q);
    }

    private function reservations(): Builder
    {
        $status = "CASE WHEN k.status = 'completed' AND k.payment_status = 'paid' THEN 'completed'"
            ." WHEN k.status = 'completed' THEN 'unverified'"
            ." WHEN k.status IN ('pending','confirmed') THEN 'pending'"
            ." ELSE 'cancelled' END";

        $q = DB::table('bookings as k')
            ->join('businesses as b', 'b.id', '=', 'k.business_id')
            ->whereNull('k.deleted_at')
            ->tap(fn ($q) => $this->realOnly($q, 'b', 'businesses'))
            ->selectRaw(implode(', ', [
                "'reservation' AS type",
                'k.id AS source_id',
                'k.business_id AS business_id',
                'b.municipality_id AS municipality_id',
                '0 AS municipality_inferred',
                'b.business_name AS party_name',
                'k.booking_number AS reference',
                'k.payment_option AS payment_method',
                "{$status} AS status",
                "CASE WHEN k.status = 'completed' THEN COALESCE(k.completed_at, k.updated_at)"
                    ." WHEN k.status IN ('cancelled','rejected','expired','no_show') THEN COALESCE(k.cancelled_at, k.updated_at)"
                    .' ELSE k.created_at END AS report_at',
                'k.total_amount AS gross',
                'k.paid_amount AS paid_amount',
                'NULL AS business_amount',
                'NULL AS rider_amount',
                '0 AS office_recorded',
                '0 AS office_review',
                '0 AS office_calculated',
                '0 AS owed_by_driver',
                '0 AS fees',
                '0 AS fast_fee',
                '0 AS deductions',
                '0 AS refunds_amount',
                "CASE WHEN {$status} = 'completed' THEN 1 ELSE 0 END AS counts",
            ]));

        return $this->realCustomer($q, 'k');
    }

    private function payoutStatus(string $p): string
    {
        return "CASE WHEN {$p}.status = 'paid' THEN 'completed'"
            ." WHEN {$p}.status = 'failed' THEN 'failed'"
            ." WHEN {$p}.status IN ('rejected','cancelled') THEN 'cancelled'"
            ." ELSE 'pending' END";
    }

    private function payoutRows(string $table, string $referenceColumn): Builder
    {
        $status = $this->payoutStatus('p');

        return DB::table("{$table} as p")
            ->join('users as ru', 'ru.id', '=', 'p.rider_id')
            ->tap(fn ($q) => $this->realOnly($q, 'ru', 'users'))
            ->selectRaw(implode(', ', [
                "'cashout' AS type",
                'p.id AS source_id',
                'NULL AS business_id',
                'ru.municipality_id AS municipality_id',
                '0 AS municipality_inferred',
                'ru.name AS party_name',
                "p.{$referenceColumn} AS reference",
                "'gcash' AS payment_method",
                "{$status} AS status",
                'COALESCE(p.paid_at, p.requested_at, p.created_at) AS report_at',
                "CASE WHEN p.status = 'paid' THEN COALESCE(p.paid_amount, p.amount) ELSE p.amount END AS gross",
                'NULL AS paid_amount',
                'NULL AS business_amount',
                'NULL AS rider_amount',
                '0 AS office_recorded',
                '0 AS office_review',
                '0 AS office_calculated',
                '0 AS owed_by_driver',
                '0 AS fees',
                '0 AS fast_fee',
                '0 AS deductions',
                '0 AS refunds_amount',
                "CASE WHEN p.status = 'paid' THEN 1 ELSE 0 END AS counts",
            ]));
    }

    private function cashouts(): Builder
    {
        return $this->payoutRows('rider_payouts', 'payout_number');
    }

    private function compensationPayouts(): Builder
    {
        return $this->payoutRows('rider_compensation_payouts', 'payout_number');
    }

    private function refunds(): Builder
    {
        $snapshot = $this->rideSnapshotTown();
        $orderDone = $this->orderStatus()." = 'completed'";
        $status = "CASE WHEN f.status = 'succeeded' THEN 'completed' WHEN f.status = 'failed' THEN 'failed' ELSE 'pending' END";

        $q = DB::table('refunds as f')
            ->join('orders as o', 'o.id', '=', 'f.order_id')
            ->leftJoin('businesses as b', 'b.id', '=', 'o.business_id')
            ->whereNull('o.deleted_at')
            ->when($this->hasDemoColumn('businesses'), fn ($q) => $q->where(fn ($w) => $w->whereNull('b.id')->orWhere('b.is_demo', false)))
            ->selectRaw(implode(', ', [
                "'refund' AS type",
                'f.id AS source_id',
                'o.business_id AS business_id',
                "CASE WHEN o.order_type = 'transport' THEN COALESCE({$snapshot}, {$this->riderTown()}) ELSE b.municipality_id END AS municipality_id",
                "CASE WHEN o.order_type = 'transport' AND {$snapshot} IS NULL THEN 1 ELSE 0 END AS municipality_inferred",
                "COALESCE(b.business_name, 'Ride') AS party_name",
                'f.refund_number AS reference',
                'COALESCE((SELECT pm.method FROM payments pm WHERE pm.id = f.payment_id), o.payment_method) AS payment_method',
                "{$status} AS status",
                'COALESCE(f.refunded_at, f.created_at) AS report_at',
                '-f.amount AS gross',
                'NULL AS paid_amount',
                '(SELECT SUM(w.amount) FROM restaurant_wallet_transactions w WHERE w.refund_id = f.id) AS business_amount',
                'NULL AS rider_amount',
                '0 AS office_recorded',
                '0 AS office_review',
                '0 AS office_calculated',
                '0 AS owed_by_driver',
                '0 AS fees',
                '0 AS fast_fee',
                '0 AS deductions',
                '-f.amount AS refunds_amount',
                "CASE WHEN f.status = 'succeeded' AND {$orderDone} THEN 1 ELSE 0 END AS counts",
            ]));

        return $this->realCustomer($q);
    }

    private function cancellationFees(): Builder
    {
        $status = "CASE WHEN c.status = 'collected' THEN 'completed'"
            ." WHEN c.status IN ('waived','refunded') THEN 'cancelled'"
            ." ELSE 'pending' END";
        $amount = "CASE WHEN c.status = 'collected' THEN COALESCE(c.received_amount, c.penalty_amount) ELSE c.penalty_amount END";

        return DB::table('ride_cancellation_penalties as c')
            ->join('users as ru', 'ru.id', '=', 'c.compensated_rider_id')
            ->tap(fn ($q) => $this->realOnly($q, 'ru', 'users'))
            ->tap(fn ($q) => $this->noDemoAccount($q, 'tu', 'c.tourist_id'))
            ->selectRaw(implode(', ', [
                "'adjustment' AS type",
                'c.id AS source_id',
                'NULL AS business_id',
                'ru.municipality_id AS municipality_id',
                '0 AS municipality_inferred',
                'ru.name AS party_name',
                'NULL AS reference',
                "CASE WHEN c.collection_method = 'cash' THEN 'cash' WHEN c.collection_method IS NULL THEN NULL ELSE 'gcash' END AS payment_method", // 'online' = PayMongo GCash
                "{$status} AS status",
                'COALESCE(c.collected_at, c.cancelled_at, c.created_at) AS report_at',
                "{$amount} AS gross",
                'NULL AS paid_amount',
                'NULL AS business_amount',
                "CASE WHEN c.status = 'collected' THEN {$amount} ELSE NULL END AS rider_amount",
                '0 AS office_recorded',
                '0 AS office_review',
                '0 AS office_calculated',
                '0 AS owed_by_driver',
                '0 AS fees',
                '0 AS fast_fee',
                '0 AS deductions',
                '0 AS refunds_amount',
                "CASE WHEN c.status = 'collected' THEN 1 ELSE 0 END AS counts",
            ]));
    }

    /** A row as the API and exports show it, with its warning notes. */
    private function present(object $row): array
    {
        $money = fn (string $key) => $row->{$key} === null ? null : round((float) $row->{$key}, 2);
        $notes = [];
        if ((int) $row->municipality_inferred === 1) {
            $notes[] = 'inferred_town';
        }
        if ((float) $row->office_calculated > 0) {
            $notes[] = 'calculated';
        }
        if ((float) $row->owed_by_driver > 0) {
            $notes[] = 'owed';
        }
        if ((float) $row->office_review > 0) {
            $notes[] = 'needs_review';
        }
        if (in_array($row->type, ['food', 'fast_delivery'], true) && $row->status === 'completed' && $row->business_amount === null) {
            $notes[] = 'no_settlement';
        }
        if ($row->type === 'reservation') {
            $notes[] = 'reservation_commission';
        }
        if ($row->type === 'refund' && $row->status === 'completed' && (int) $row->counts === 0) {
            $notes[] = 'refund_not_counted';
        }

        $reportAt = Carbon::parse($row->report_at, 'UTC')->timezone(TransactionReportFilters::TIMEZONE);

        return [
            'key' => $row->type.'-'.$row->source_id.($row->business_id && in_array($row->type, ['food', 'fast_delivery'], true) ? '-'.$row->business_id : ''),
            'type' => $row->type,
            'reference' => $row->reference ?? ($row->type === 'adjustment' ? 'Cancellation fee #'.$row->source_id : '#'.$row->source_id),
            'date' => $reportAt->format('Y-m-d H:i'),
            'municipality_id' => (int) $row->municipality_id,
            'municipality' => $row->municipality_name,
            'municipality_inferred' => (int) $row->municipality_inferred === 1,
            'party' => $row->party_name,
            'payment_method' => $row->payment_method,
            'status' => $row->status,
            'counted' => (int) $row->counts === 1,
            'tracktour_earnings' => null,
            'notes' => $notes,
        ] + array_combine(self::MONEY, array_map($money, self::MONEY));
    }
}
