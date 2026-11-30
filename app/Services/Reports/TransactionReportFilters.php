<?php

namespace App\Services\Reports;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The validated filters of a Municipality Transaction Report. One instance
 * drives the on-screen table, the summary figures and both exports, so they
 * always show the same rows (docs/municipality-reports-plan.md §7).
 *
 * Dates are Philippine calendar dates; the UTC range is derived here.
 */
final class TransactionReportFilters
{
    public const TIMEZONE = 'Asia/Manila';

    public const TYPES = ['food', 'fast_delivery', 'ride', 'reservation', 'cashout', 'refund', 'adjustment'];

    public const STATUSES = ['completed', 'unverified', 'pending', 'failed', 'cancelled'];

    public const METHODS = ['cash', 'gcash', 'pay_at_resort'];

    public const MAX_DAYS = 366;

    public const MAX_PER_PAGE = 100;

    /** @param list<int> $municipalityIds */
    private function __construct(
        public readonly Carbon $from,
        public readonly Carbon $to,
        public readonly array $municipalityIds,
        public readonly ?int $municipalityId,
        public readonly ?string $type,
        public readonly ?string $status,
        public readonly ?string $method,
        public readonly int $page,
        public readonly int $perPage,
    ) {}

    /**
     * Validates the request. $municipalityIds are the towns the caller may see
     * (already authorised by the controller); $selected is the single town the
     * caller asked for, or null for all of them.
     *
     * @param  list<int>  $municipalityIds
     */
    public static function fromRequest(Request $request, array $municipalityIds, ?int $selected): self
    {
        $today = now(self::TIMEZONE)->toDateString();
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.now(self::TIMEZONE)->addDay()->toDateString()],
            'type' => ['nullable', 'string', 'in:'.implode(',', self::TYPES)],
            'status' => ['nullable', 'string', 'in:'.implode(',', self::STATUSES)],
            'payment_method' => ['nullable', 'string', 'in:'.implode(',', self::METHODS)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ]);

        $to = Carbon::createFromFormat('Y-m-d', $data['to'] ?? $today, self::TIMEZONE)->startOfDay();
        $from = isset($data['from'])
            ? Carbon::createFromFormat('Y-m-d', $data['from'], self::TIMEZONE)->startOfDay()
            : $to->copy()->subDays(29);

        if ($from->diffInDays($to) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => 'Choose a range of one year or less.']);
        }

        return new self(
            $from,
            $to,
            array_values(array_map('intval', $municipalityIds)),
            $selected,
            $data['type'] ?? null,
            $data['status'] ?? null,
            $data['payment_method'] ?? null,
            (int) ($data['page'] ?? 1),
            (int) ($data['per_page'] ?? 25),
        );
    }

    /** First instant of the period, in UTC (stored timestamps are UTC). */
    public function startUtc(): string
    {
        return $this->from->copy()->startOfDay()->utc()->format('Y-m-d H:i:s');
    }

    /** Last instant of the period, in UTC. */
    public function endUtc(): string
    {
        return $this->to->copy()->endOfDay()->utc()->format('Y-m-d H:i:s');
    }

    /** The filters as shown on the report and written to the export audit log. */
    public function describe(): array
    {
        return [
            'from' => $this->from->toDateString(),
            'to' => $this->to->toDateString(),
            'municipality_id' => $this->municipalityId,
            'type' => $this->type,
            'status' => $this->status,
            'payment_method' => $this->method,
        ];
    }
}
