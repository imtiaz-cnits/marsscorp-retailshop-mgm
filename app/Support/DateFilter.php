<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Shared business-date SQL parser and dashboard date range resolver.
 * Never leaks created_at or updated_at when explicit business dates exist.
 */
final class DateFilter
{
    /**
     * Resolve standard dashboard filter ranges.
     *
     * @return array{filterType: string, start: ?string, end: ?string, chartTitle: string}
     */
    public static function resolveRange(string $filterType = 'today', ?string $startDate = null, ?string $endDate = null): array
    {
        $today = Carbon::today()->toDateString();

        return match ($filterType) {
            'today' => [
                'filterType' => 'today',
                'start' => $today,
                'end' => $today,
                'chartTitle' => 'Sales & Profit Trend (Today)',
            ],
            'last_week' => [
                'filterType' => 'last_week',
                'start' => Carbon::today()->subDays(6)->toDateString(),
                'end' => $today,
                'chartTitle' => 'Sales & Profit Trend (Last 7 Days)',
            ],
            'this_month' => [
                'filterType' => 'this_month',
                'start' => Carbon::now()->startOfMonth()->toDateString(),
                'end' => $today,
                'chartTitle' => 'Sales & Profit Trend (This Month)',
            ],
            'last_month' => [
                'filterType' => 'last_month',
                'start' => Carbon::today()->subMonthNoOverflow()->startOfMonth()->toDateString(),
                'end' => Carbon::today()->subMonthNoOverflow()->endOfMonth()->toDateString(),
                'chartTitle' => 'Sales & Profit Trend (Last Month)',
            ],
            'last_30_days' => [
                'filterType' => 'last_30_days',
                'start' => Carbon::today()->subDays(29)->toDateString(),
                'end' => $today,
                'chartTitle' => 'Sales & Profit Trend (Last 30 Days)',
            ],
            'date_wise' => self::resolveCustomRange($startDate, $endDate, $today),
            default => [
                'filterType' => 'all_time',
                'start' => null,
                'end' => null,
                'chartTitle' => 'Sales & Profit Trend (Last 30 Days)',
            ],
        };
    }

    /**
     * @return array{filterType: string, start: string, end: string, chartTitle: string}
     */
    private static function resolveCustomRange(?string $startDate, ?string $endDate, string $fallback): array
    {
        $start = self::parseDateString($startDate) ?? $fallback;
        $end = self::parseDateString($endDate) ?? $start;

        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }

        return [
            'filterType' => 'date_wise',
            'start' => $start,
            'end' => $end,
            'chartTitle' => 'Sales & Profit Trend ('.Carbon::parse($start)->format('d M').' - '.Carbon::parse($end)->format('d M Y').')',
        ];
    }

    public static function parseDateString(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $trimmed = trim($value);
        // Extract date token when an ISO timestamp ("2026-10-06 14:30:00" or "2026-10-06T14:30:00Z") is provided
        $datePart = preg_split('/[\sT]+/', $trimmed)[0] ?? $trimmed;

        // 1. Strict Y-m-d / Y/m/d (including single-digit month/day)
        if (preg_match('/^(\d{4})([-\/])(\d{1,2})\2(\d{1,2})$/', $datePart, $m)) {
            $year = (int) $m[1];
            $month = (int) $m[3];
            $day = (int) $m[4];

            if (! checkdate($month, $day, $year)) {
                return null;
            }

            $iso = sprintf('%04d-%02d-%02d', $year, $month, $day);
            $dt = Carbon::createFromFormat('!Y-m-d', $iso);

            return ($dt !== false && $dt->format('Y-m-d') === $iso) ? $iso : null;
        }

        // 2. Strict d-m-Y / j-n-Y / d/m/Y / j/n/Y (Bangladesh DMY convention — rejects impossible dates like 10/25/2026 or 31-02-2026)
        if (preg_match('/^(\d{1,2})([-\/])(\d{1,2})\2(\d{4})$/', $datePart, $m)) {
            $day = (int) $m[1];
            $month = (int) $m[3];
            $year = (int) $m[4];

            if (! checkdate($month, $day, $year)) {
                return null;
            }

            $iso = sprintf('%04d-%02d-%02d', $year, $month, $day);
            $dt = Carbon::createFromFormat('!Y-m-d', $iso);

            return ($dt !== false && $dt->format('Y-m-d') === $iso) ? $iso : null;
        }

        // 3. Explicit named-month date strings (e.g. "06 Oct 2026", "6 October 2026") with strict round-trip validation
        foreach (['d M Y', 'j M Y', 'd F Y', 'j F Y', 'M d, Y', 'M j, Y', 'F d, Y', 'F j, Y'] as $fmt) {
            try {
                $dt = Carbon::createFromFormat('!'.$fmt, $trimmed);
                if ($dt !== false && strcasecmp($dt->format($fmt), $trimmed) === 0) {
                    return $dt->toDateString();
                }
            } catch (\Throwable) {
            }
        }

        return null;
    }

    /**
     * Standardized MySQL expression for legacy varchar/date columns.
     */
    public static function dateSql(string $column): string
    {
        $col = "TRIM({$column})";
        $tok = "SUBSTRING_INDEX(SUBSTRING_INDEX({$col}, ' ', 1), 'T', 1)";

        return "
            CASE
                WHEN {$col} REGEXP '^[0-9]{4}-[0-9]{1,2}-[0-9]{1,2}' THEN STR_TO_DATE({$tok}, '%Y-%c-%e')
                WHEN {$col} REGEXP '^[0-9]{4}/[0-9]{1,2}/[0-9]{1,2}' THEN STR_TO_DATE({$tok}, '%Y/%c/%e')
                WHEN {$col} REGEXP '^[0-9]{1,2}-[0-9]{1,2}-[0-9]{4}' THEN STR_TO_DATE({$tok}, '%e-%c-%Y')
                WHEN {$col} REGEXP '^[0-9]{1,2}/[0-9]{1,2}/[0-9]{4}' THEN STR_TO_DATE({$tok}, '%e/%c/%Y')
                ELSE NULL
            END
        ";
    }

    public static function applyDateFilter(EloquentBuilder|QueryBuilder $query, string $column, ?string $start, ?string $end): EloquentBuilder|QueryBuilder
    {
        $normStart = $start !== null && trim($start) !== '' ? self::parseDateString($start) : null;
        $normEnd = $end !== null && trim($end) !== '' ? self::parseDateString($end) : null;

        if ($normStart && $normEnd && $normStart > $normEnd) {
            [$normStart, $normEnd] = [$normEnd, $normStart];
        }

        if ($normStart && $normEnd) {
            $query->whereBetween(DB::raw(self::dateSql($column)), [$normStart, $normEnd]);
        } elseif ($normStart) {
            $query->where(DB::raw(self::dateSql($column)), '>=', $normStart);
        } elseif ($normEnd) {
            $query->where(DB::raw(self::dateSql($column)), '<=', $normEnd);
        }

        return $query;
    }

    public static function applyInvoiceDateFilter(EloquentBuilder|QueryBuilder $query, string $column = 'invoice_date', ?string $start = null, ?string $end = null, string $createdCol = 'created_at'): EloquentBuilder|QueryBuilder
    {
        $normStart = $start !== null && trim($start) !== '' ? self::parseDateString($start) : null;
        $normEnd = $end !== null && trim($end) !== '' ? self::parseDateString($end) : null;

        if ($normStart && $normEnd && $normStart > $normEnd) {
            [$normStart, $normEnd] = [$normEnd, $normStart];
        }

        $expr = "COALESCE({$column}, DATE({$createdCol}))";

        if ($normStart && $normEnd) {
            $query->whereBetween(DB::raw($expr), [$normStart, $normEnd]);
        } elseif ($normStart) {
            $query->where(DB::raw($expr), '>=', $normStart);
        } elseif ($normEnd) {
            $query->where(DB::raw($expr), '<=', $normEnd);
        }

        return $query;
    }
}
