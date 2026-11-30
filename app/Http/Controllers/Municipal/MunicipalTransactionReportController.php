<?php

namespace App\Http\Controllers\Municipal;

use App\Http\Controllers\Concerns\ServesTransactionReport;
use App\Models\ActivityLog;
use App\Services\MunicipalScopeService;
use App\Services\Reports\MunicipalityTransactionReport;
use App\Services\Reports\TransactionReportFilters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A municipal Tourism Office's transaction report: its own municipality only
 * (resolved by `municipal.scope` from the signed-in account). Naming any other
 * municipality is refused with 403 and written to the activity log (MR-D6),
 * never silently replaced by the office's own town.
 */
class MunicipalTransactionReportController extends MunicipalController
{
    use ServesTransactionReport;

    public function __construct(MunicipalScopeService $scope, private MunicipalityTransactionReport $report)
    {
        parent::__construct($scope);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request);

        return $this->transactionReportResponse($this->report, $filters, [
            ['id' => $this->municipalityId($request), 'name' => $this->municipality($request)->name],
        ]);
    }

    /** Excel / PDF of exactly the filtered report, own town only. */
    public function export(Request $request): Response
    {
        $filters = $this->filters($request);
        $town = $this->municipality($request)->name;

        return $this->transactionReportExport($request, $this->report, $filters,
            [['id' => $this->municipalityId($request), 'name' => $town]], "{$town} Tourism Office");
    }

    protected function filters(Request $request): TransactionReportFilters
    {
        $own = $this->municipalityId($request);

        $requested = $request->input('municipality_id');
        if ($request->has('municipality_id') && (! is_scalar($requested) || (string) $requested !== (string) $own)) {
            $asked = is_scalar($requested) ? mb_substr((string) $requested, 0, 40) : 'non-scalar value';
            ActivityLog::record(
                'reports.transactions.denied',
                sprintf('Refused a transaction report for municipality "%s" requested by the %s Tourism Office (path: %s).',
                    $asked, $this->municipality($request)->name, $request->path()),
                $request->user(),
                ActivityLog::TYPE_SECURITY,
            );

            throw new HttpException(403, 'You can only view reports for your own municipality.');
        }

        return TransactionReportFilters::fromRequest($request, [$own], $own);
    }
}
