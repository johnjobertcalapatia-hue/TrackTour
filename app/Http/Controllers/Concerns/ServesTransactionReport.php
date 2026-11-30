<?php

namespace App\Http\Controllers\Concerns;

use App\Models\ActivityLog;
use App\Services\Reports\MunicipalityTransactionReport;
use App\Services\Reports\TransactionReportExporter;
use App\Services\Reports\TransactionReportFilters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The JSON response and the exports of a Municipality Transaction Report,
 * shared by the Bansud (all towns) and the municipal (own town) routes. The
 * controllers only decide which towns the caller may see; both the screen and
 * the exports read the same filtered rows.
 */
trait ServesTransactionReport
{
    /**
     * @param  list<array{id:int,name:string}>  $municipalities  the towns the caller may choose from
     */
    protected function transactionReportResponse(
        MunicipalityTransactionReport $report,
        TransactionReportFilters $filters,
        array $municipalities,
    ): JsonResponse {
        $page = $report->paginate($filters);

        return $this->successResponse([
            'filters' => $filters->describe(),
            'municipalities' => $municipalities,
            'summary' => $report->summary($filters),
            'rows' => $page->items(),
            'notes' => MunicipalityTransactionReport::NOTES,
        ], 'Transaction report.', 200, [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]);
    }

    /**
     * Excel (.xlsx) or PDF export for exactly the filters on screen. Every
     * export is written to the activity log with its filters and row count.
     *
     * @param  list<array{id:int,name:string}>  $municipalities
     */
    protected function transactionReportExport(
        Request $request,
        MunicipalityTransactionReport $report,
        TransactionReportFilters $filters,
        array $municipalities,
        string $office,
    ): Response {
        $format = $request->validate(['format' => ['required', 'string', 'in:xlsx,pdf']])['format'];

        $count = $report->count($filters);
        $limit = $format === 'pdf' ? TransactionReportExporter::$maxPdfRows : TransactionReportExporter::$maxXlsxRows;
        if ($count > $limit) {
            return $this->errorResponse(sprintf(
                'This export would have %s rows; the %s limit is %s. Narrow the dates or filters and try again.',
                number_format($count), $format === 'pdf' ? 'PDF' : 'Excel', number_format($limit)), 422);
        }

        $exporter = app(TransactionReportExporter::class);
        $context = $exporter->context($filters, $municipalities, $request->user(), $office);
        $filename = $exporter->filename($context, $filters, $format);

        ActivityLog::record(
            'reports.transactions.export',
            json_encode([
                'format' => $format,
                'office' => $office,
                'filters' => $filters->describe(),
                'municipality' => $context['municipality'],
                'rows' => $count,
                'exported_at' => now(TransactionReportFilters::TIMEZONE)->toIso8601String(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            null,
            ActivityLog::TYPE_FINANCIAL,
        );

        if ($format === 'pdf') {
            return response($exporter->pdf($filters, $context), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ]);
        }

        return response()->download($exporter->xlsx($filters, $context), $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }
}
