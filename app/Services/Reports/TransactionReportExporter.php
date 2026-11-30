<?php

namespace App\Services\Reports;

use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Excel (.xlsx) and PDF exports of a Municipality Transaction Report. Both
 * read the same rows and summary as the on-screen report, for exactly the
 * filters on screen (docs/municipality-reports-plan.md §2.3).
 */
class TransactionReportExporter
{
    /** Exports above these sizes are refused: narrow the filters instead (tests may lower them). */
    public static int $maxXlsxRows = 10000;

    public static int $maxPdfRows = 2000;

    public const PESO_FORMAT = '"₱"#,##0.00;-"₱"#,##0.00';

    /** Row columns in export order: key => heading. */
    public const COLUMNS = [
        'date' => 'Date (PH time)',
        'reference' => 'Reference',
        'type' => 'Type',
        'municipality' => 'Municipality',
        'party' => 'Business / rider',
        'payment_method' => 'Payment method',
        'status' => 'Status',
        'counted' => 'Counted in totals',
        'gross' => 'Gross amount',
        'paid_amount' => 'Paid (reservations)',
        'business_amount' => 'Business earnings (not office income)',
        'rider_amount' => 'Rider earnings (not office income)',
        'office_recorded' => 'Tourism Office share (recorded)',
        'office_calculated' => 'Office share (calculated, not collected)',
        'owed_by_driver' => 'Owed by driver (not verified)',
        'office_review' => 'Office share (needs review)',
        'tracktour_earnings' => 'TrackTour earnings',
        'fees' => 'System fee',
        'fast_fee' => 'Fast Delivery fee',
        'deductions' => 'Discounts',
        'refunds_amount' => 'Refunds',
        'notes' => 'Notes',
    ];

    /** Money columns summed in the totals row (counted rows only). */
    private const SUMMED = ['gross', 'business_amount', 'rider_amount', 'office_recorded', 'office_calculated',
        'owed_by_driver', 'office_review', 'fees', 'fast_fee', 'deductions', 'refunds_amount'];

    public function __construct(private MunicipalityTransactionReport $report) {}

    /**
     * Report header information shared by both formats.
     *
     * @param  list<array{id:int,name:string}>  $towns
     */
    public function context(TransactionReportFilters $filters, array $towns, User $user, string $office): array
    {
        $town = $filters->municipalityId === null
            ? 'All municipalities'
            : (collect($towns)->firstWhere('id', $filters->municipalityId)['name'] ?? 'Municipality');

        $describe = fn (?string $value, array $labels, string $all) => $value === null ? $all : ($labels[$value] ?? $value);

        return [
            'title' => 'TrackTour — Municipality Transaction Report',
            'municipality' => $town,
            'period' => $filters->from->format('F j, Y').' – '.$filters->to->format('F j, Y'),
            'filters' => [
                'Municipality' => $town,
                'Transaction type' => $describe($filters->type, self::TYPE_LABELS, 'All transactions'),
                'Payment method' => $describe($filters->method, self::METHOD_LABELS, 'All methods'),
                'Transaction status' => $describe($filters->status, self::STATUS_LABELS, 'All statuses'),
            ],
            'generated_at' => now(TransactionReportFilters::TIMEZONE)->format('F j, Y g:i A').' (Philippine time)',
            'office' => $office,
            'user' => $user->name,
            'all_towns' => $filters->municipalityId === null && count($filters->municipalityIds) > 1,
        ];
    }

    public const TYPE_LABELS = [
        'food' => 'Food order', 'fast_delivery' => 'Fast Delivery', 'ride' => 'Ride', 'reservation' => 'Reservation',
        'cashout' => 'Cashout', 'refund' => 'Refund', 'adjustment' => 'Cancellation fee',
    ];

    public const STATUS_LABELS = [
        'completed' => 'Completed', 'unverified' => 'Payment not verified', 'pending' => 'Pending',
        'failed' => 'Failed', 'cancelled' => 'Cancelled',
    ];

    public const METHOD_LABELS = ['cash' => 'Cash', 'gcash' => 'GCash', 'pay_at_resort' => 'Pay at resort'];

    public function filename(array $context, TransactionReportFilters $filters, string $extension): string
    {
        return sprintf('tracktour-transactions-%s-%s-to-%s.%s',
            Str::slug($context['municipality']), $filters->from->toDateString(), $filters->to->toDateString(), $extension);
    }

    /** Builds the .xlsx file and returns its path (a temporary file). */
    public function xlsx(TransactionReportFilters $filters, array $context): string
    {
        $rows = $this->report->rows($filters);
        $summary = $this->report->summary($filters);

        $book = new Spreadsheet;
        $book->getProperties()->setCreator('TrackTour')->setTitle($context['title'])->setSubject($context['municipality']);

        $this->summarySheet($book->getActiveSheet(), $context, $summary);
        $this->rowsSheet($book->createSheet(), $rows);
        $book->setActiveSheetIndex(0);

        $path = tempnam(sys_get_temp_dir(), 'tt-xlsx');
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    /** Builds the PDF and returns its bytes. */
    public function pdf(TransactionReportFilters $filters, array $context): string
    {
        $rows = $this->report->rows($filters);
        $summary = $this->report->summary($filters);
        $counted = $rows->where('counted', true);

        $pdf = Pdf::loadView('exports.transaction-report', [
            'context' => $context,
            'summary' => $summary,
            'rows' => $rows,
            // Gross excludes cashouts (money paid out), as the summary's transaction value does.
            'bottom' => collect(self::SUMMED)->mapWithKeys(fn ($key) => [$key => round(
                ($key === 'gross' ? $counted->where('type', '<>', 'cashout') : $counted)->sum(fn ($r) => (float) ($r[$key] ?? 0)), 2)]),
            'notes' => MunicipalityTransactionReport::NOTES,
            'types' => self::TYPE_LABELS,
            'statuses' => self::STATUS_LABELS,
            'methods' => self::METHOD_LABELS,
        ])->setPaper('a4', 'landscape');

        // "Page X of Y" needs the final page count, so it is drawn after rendering.
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $font = $pdf->getDomPDF()->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text($canvas->get_width() - 95, $canvas->get_height() - 24, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 7, [0.42, 0.45, 0.5]);

        return $pdf->output();
    }

    private function summarySheet($sheet, array $context, array $summary): void
    {
        $sheet->setTitle('Summary');
        $sheet->setCellValue('A1', $context['title']);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $r = 3;
        foreach ([
            'Municipality' => $context['municipality'],
            'Reporting period' => $context['period'],
        ] + $context['filters'] + [
            'Generated' => $context['generated_at'],
            'Reporting office' => $context['office'],
            'Generated by' => $context['user'],
        ] as $label => $value) {
            $sheet->setCellValue("A{$r}", $label);
            $sheet->setCellValueExplicit("B{$r}", (string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->getStyle("A{$r}")->getFont()->setBold(true);
            $r++;
        }

        $r++;
        $sheet->setCellValue("A{$r}", 'Summary (completed transactions with a verified payment only)');
        $sheet->getStyle("A{$r}")->getFont()->setBold(true);
        $r++;
        $totals = $summary['totals'];
        $lines = [
            ['Total transactions', $totals['total_transactions'], false],
            ['Completed and counted', $totals['completed_transactions'], false],
            ['Total transaction value', $totals['total_value'], true],
            ['Tourism Office earnings (recorded; TrackTour period share not yet deducted)', $totals['office_recorded'], true],
            ['TrackTour system earnings', '— (not available: allocation records not built)', false],
            ['Business earnings (not office income)', $totals['business_earnings'], true],
            ['Rider earnings (not office income)', $totals['rider_earnings'], true],
            ['Cashouts paid (money paid out, not revenue)', $totals['cashouts_paid'], true],
            ['Refunds', $totals['refunds'], true],
            ['WARNING Office share calculated from historical records (not collected)', $totals['office_calculated'], true],
            ['WARNING Owed by driver, not verified (not collected)', $totals['owed_by_driver'], true],
            ['WARNING Office share needing review (not collected)', $totals['office_review'], true],
            ['Rows needing review', $totals['needs_review'], false],
        ];
        foreach ($lines as [$label, $value, $isMoney]) {
            $sheet->setCellValue("A{$r}", $label);
            $sheet->setCellValue("B{$r}", $value);
            if ($isMoney) {
                $sheet->getStyle("B{$r}")->getNumberFormat()->setFormatCode(self::PESO_FORMAT);
            }
            if (str_starts_with($label, 'WARNING')) {
                $sheet->getStyle("A{$r}:B{$r}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFF7D6');
            }
            $r++;
        }

        if ($context['all_towns'] && $summary['municipalities'] !== []) {
            $r++;
            $sheet->setCellValue("A{$r}", 'Subtotals by municipality');
            $sheet->getStyle("A{$r}")->getFont()->setBold(true);
            $r++;
            $heads = ['Municipality', 'Transactions', 'Value', 'Office (recorded)', 'Business', 'Rider', 'Calculated', 'Owed by driver'];
            $keys = [null, 'total_transactions', 'total_value', 'office_recorded', 'business_earnings', 'rider_earnings', 'office_calculated', 'owed_by_driver'];
            foreach ($heads as $i => $head) {
                $sheet->setCellValue([$i + 1, $r], $head);
            }
            $sheet->getStyle("A{$r}:H{$r}")->getFont()->setBold(true);
            $r++;
            foreach ($summary['municipalities'] as $town) {
                foreach ($keys as $i => $key) {
                    $sheet->setCellValue([$i + 1, $r], $key === null ? $town['municipality'] : $town[$key]);
                }
                $sheet->getStyle("C{$r}:H{$r}")->getNumberFormat()->setFormatCode(self::PESO_FORMAT);
                $r++;
            }
        }

        $r++;
        $sheet->setCellValue("A{$r}", 'Notes');
        $sheet->getStyle("A{$r}")->getFont()->setBold(true);
        foreach (MunicipalityTransactionReport::NOTES as $note) {
            $r++;
            $sheet->setCellValue("A{$r}", $note);
        }

        $sheet->getColumnDimension('A')->setWidth(72);
        foreach (['B', 'C', 'D', 'E', 'F', 'G', 'H'] as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }

    private function rowsSheet($sheet, Collection $rows): void
    {
        $sheet->setTitle('Transactions');
        $keys = array_keys(self::COLUMNS);
        foreach (array_values(self::COLUMNS) as $i => $heading) {
            $sheet->setCellValue([$i + 1, 1], $heading);
        }
        $lastCol = Coordinate::stringFromColumnIndex(count($keys));
        $sheet->getStyle("A1:{$lastCol}1")->getFont()->setBold(true);
        $sheet->freezePane('A2');

        $r = 2;
        foreach ($rows as $row) {
            foreach ($keys as $i => $key) {
                $value = match ($key) {
                    'type' => self::TYPE_LABELS[$row['type']] ?? $row['type'],
                    'status' => self::STATUS_LABELS[$row['status']] ?? $row['status'],
                    'payment_method' => $row['payment_method'] === null ? '' : (self::METHOD_LABELS[$row['payment_method']] ?? $row['payment_method']),
                    'counted' => $row['counted'] ? 'Yes' : 'No',
                    'municipality' => $row['municipality'].($row['municipality_inferred'] ? ' (inferred)' : ''),
                    'tracktour_earnings' => '—',
                    'notes' => implode(' ', array_map(fn ($n) => MunicipalityTransactionReport::NOTES[$n] ?? $n, $row['notes'])),
                    default => $row[$key],
                };
                if (is_string($value)) {
                    $sheet->setCellValueExplicit([$i + 1, $r], $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue([$i + 1, $r], $value);
                }
            }
            $r++;
        }
        $lastRow = $r - 1;

        // Totals at the bottom: counted rows only, the same rule as the summary.
        $countedCol = Coordinate::stringFromColumnIndex(array_search('counted', $keys, true) + 1);
        $typeCol = Coordinate::stringFromColumnIndex(array_search('type', $keys, true) + 1);
        $sheet->setCellValue("A{$r}", 'Totals (counted rows; gross excludes cashouts)');
        $sheet->getStyle("A{$r}:{$lastCol}{$r}")->getFont()->setBold(true);
        foreach (self::SUMMED as $key) {
            $col = Coordinate::stringFromColumnIndex(array_search($key, $keys, true) + 1);
            $cashouts = $key === 'gross' ? ",{$typeCol}2:{$typeCol}{$lastRow},\"<>Cashout\"" : '';
            $sheet->setCellValue("{$col}{$r}", $lastRow >= 2
                ? "=SUMIFS({$col}2:{$col}{$lastRow},{$countedCol}2:{$countedCol}{$lastRow},\"Yes\"{$cashouts})"
                : 0);
        }

        $first = Coordinate::stringFromColumnIndex(array_search('gross', $keys, true) + 1);
        $lastMoney = Coordinate::stringFromColumnIndex(array_search('refunds_amount', $keys, true) + 1);
        $sheet->getStyle("{$first}2:{$lastMoney}{$r}")->getNumberFormat()->setFormatCode(self::PESO_FORMAT);
        foreach (range(1, count($keys)) as $i) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
        }
    }
}
