<?php

namespace App\Services\Shared;

use Illuminate\Support\Facades\DB;

/**
 * Atomic, monotonic document-number allocator backed by `document_sequences`.
 *
 * Eliminates:
 *  - Empty-table race conditions (`lockForUpdate()->max('id')` returning NULL to concurrent transactions).
 *  - Post-delete number reuse/collisions.
 *  - AB-BA InnoDB lock cycles caused by locking `orders`/`purchases` MAX(id) after locking products.
 *
 * Canonical lock order: ALWAYS invoked at Step 0 inside a transaction (before locking party/header/detail/product rows).
 */
class DocumentSequenceService
{
    public function nextFormatted(
        string $scope,
        string $prefix,
        int $padLength,
        string $table,
        string $column,
        ?string $regexPattern = null,
    ): string {
        $normalizedScope = substr(trim($scope), 0, 64);
        if ($normalizedScope === '') {
            throw new \InvalidArgumentException('Document sequence scope must be a non-empty string.');
        }

        $now = now();

        // Seed the scope row idempotently so FOR UPDATE always locks a concrete row even on empty tables.
        DB::table('document_sequences')->insertOrIgnore([
            'scope' => $normalizedScope,
            'last_number' => 0,
            'updated_at' => $now,
        ]);

        // Acquire exclusive row lock on this scope (Step 0 in canonical lock order).
        $row = DB::table('document_sequences')
            ->where('scope', $normalizedScope)
            ->lockForUpdate()
            ->first();

        $storedLast = (int) ($row->last_number ?? 0);

        // Ensure counter is never behind existing live data (both max primary key and max parsed numeric suffix).
        $maxId = (int) (DB::table($table)->max('id') ?? 0);
        $maxSuffix = $this->findMaxNumericSuffix($table, $column, $prefix, $regexPattern);

        $next = max($storedLast, $maxId, $maxSuffix) + 1;
        $candidate = $this->formatNumber($prefix, $next, $padLength);

        // Guard against any legacy manually-inserted collision in $table.$column.
        while (DB::table($table)->where($column, $candidate)->exists()) {
            $next++;
            $candidate = $this->formatNumber($prefix, $next, $padLength);
        }

        DB::table('document_sequences')
            ->where('scope', $normalizedScope)
            ->update([
                'last_number' => $next,
                'updated_at' => $now,
            ]);

        return $candidate;
    }

    private function findMaxNumericSuffix(
        string $table,
        string $column,
        string $prefix,
        ?string $regexPattern,
    ): int {
        $escapedPrefix = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix);

        if ($regexPattern === null) {
            $prefixLen = strlen($prefix);
            $max = DB::table($table)
                ->whereNotNull($column)
                ->where($column, 'like', $escapedPrefix . '%')
                ->whereRaw("SUBSTRING(`{$column}`, ?) REGEXP '^[0-9]+$'", [$prefixLen + 1])
                ->selectRaw("MAX(CAST(SUBSTRING(`{$column}`, ?) AS UNSIGNED)) AS max_num", [$prefixLen + 1])
                ->value('max_num');

            return (int) ($max ?? 0);
        }

        $max = 0;
        $values = DB::table($table)
            ->whereNotNull($column)
            ->where($column, 'like', $escapedPrefix . '%')
            ->pluck($column);

        foreach ($values as $value) {
            if (preg_match($regexPattern, (string) $value, $matches) === 1 && isset($matches[1]) && ctype_digit($matches[1])) {
                $num = (int) $matches[1];
                if ($num > $max) {
                    $max = $num;
                }
            }
        }

        return $max;
    }

    private function formatNumber(string $prefix, int $number, int $padLength): string
    {
        return $prefix . str_pad((string) $number, $padLength, '0', STR_PAD_LEFT);
    }
}
