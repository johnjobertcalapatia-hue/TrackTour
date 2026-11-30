<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\ServesTransactionReport;
use App\Http\Controllers\Controller;
use App\Models\Municipality;
use App\Services\Reports\MunicipalityTransactionReport;
use App\Services\Reports\TransactionReportFilters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bansud Tourism Office (Super Admin): transaction reports for any one of the
 * real municipalities, or all of them with per-municipality subtotals.
 * Route group: role:bansud_tourism_office.
 */
class AdminTransactionReportController extends Controller
{
    use ServesTransactionReport;

    public function __construct(private MunicipalityTransactionReport $report) {}

    public function index(Request $request): JsonResponse
    {
        [$filters, $towns] = $this->filters($request);

        return $this->transactionReportResponse($this->report, $filters, $towns);
    }

    /** Excel / PDF of exactly the filtered report: one town or all of them. */
    public function export(Request $request): Response
    {
        [$filters, $towns] = $this->filters($request);

        return $this->transactionReportExport($request, $this->report, $filters, $towns, 'Bansud Tourism Office (Super Admin)');
    }

    /**
     * @return array{0: TransactionReportFilters, 1: list<array{id:int,name:string}>}
     */
    protected function filters(Request $request): array
    {
        // Real municipalities only, where Demonstration Mode's column exists.
        $towns = Municipality::query()
            ->when($this->report->hasDemoColumn('municipalities'), fn ($q) => $q->where('municipalities.is_demo', false))
            ->orderBy('name')->get(['id', 'name'])
            ->map(fn (Municipality $m) => ['id' => (int) $m->id, 'name' => $m->name])->values()->all();
        $ids = array_column($towns, 'id');

        $request->validate([
            'municipality_id' => ['nullable', 'integer', Rule::in($ids)],
        ], [
            'municipality_id.in' => 'Choose one of the municipalities.',
        ]);

        $selected = $request->filled('municipality_id') ? (int) $request->input('municipality_id') : null;

        return [TransactionReportFilters::fromRequest($request, $ids, $selected), $towns];
    }
}
