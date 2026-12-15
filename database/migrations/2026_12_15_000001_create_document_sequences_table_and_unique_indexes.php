<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_sequences')) {
            Schema::create('document_sequences', function (Blueprint $table) {
                $table->string('scope', 64)->primary();
                $table->unsignedBigInteger('last_number')->default(0);
                $table->timestamp('updated_at')->nullable();
            });
        }

        // Add UNIQUE constraints ONLY on single-header document tables (NEVER on *_returns.return_number,
        // because multi-item return vouchers intentionally store multiple rows sharing the same return_number).
        $this->addUniqueIndexIfSafe('orders', 'order_no', 'orders_order_no_unique');
        $this->addUniqueIndexIfSafe('battery_orders', 'order_no', 'battery_orders_order_no_unique');
        $this->addUniqueIndexIfSafe('purchases', 'purchase_id', 'purchases_purchase_id_unique');
        $this->addUniqueIndexIfSafe('battery_purchases', 'purchase_id', 'battery_purchases_purchase_id_unique');
    }

    public function down(): void
    {
        $this->dropIndexIfExists('orders', 'orders_order_no_unique');
        $this->dropIndexIfExists('battery_orders', 'battery_orders_order_no_unique');
        $this->dropIndexIfExists('purchases', 'purchases_purchase_id_unique');
        $this->dropIndexIfExists('battery_purchases', 'battery_purchases_purchase_id_unique');

        Schema::dropIfExists('document_sequences');
    }

    private function addUniqueIndexIfSafe(string $table, string $column, string $indexName): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        if ($this->hasUniqueIndexOnColumn($table, $column, $indexName)) {
            return;
        }

        $hasDuplicates = DB::table($table)
            ->select($column)
            ->whereNotNull($column)
            ->groupBy($column)
            ->havingRaw('COUNT(*) > 1')
            ->limit(1)
            ->exists();

        if ($hasDuplicates) {
            Log::warning("Skipped adding UNIQUE index {$indexName} on {$table}.{$column} because duplicate non-null values exist.");

            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column, $indexName) {
            $blueprint->unique($column, $indexName);
        });
    }

    private function hasUniqueIndexOnColumn(string $table, string $column, string $indexName): bool
    {
        $database = DB::getDatabaseName();
        if (! $database) {
            return false;
        }

        $indexes = DB::select(
            'SELECT INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [$database, $table]
        );

        $byIndex = [];
        foreach ($indexes as $row) {
            $name = (string) ($row->INDEX_NAME ?? $row->index_name ?? '');
            if ($name === $indexName) {
                return true;
            }
            $nonUnique = (int) ($row->NON_UNIQUE ?? $row->non_unique ?? 1);
            $colName = (string) ($row->COLUMN_NAME ?? $row->column_name ?? '');
            $byIndex[$name]['non_unique'] = $nonUnique;
            $byIndex[$name]['columns'][] = $colName;
        }

        foreach ($byIndex as $meta) {
            if ($meta['non_unique'] === 0 && $meta['columns'] === [$column]) {
                return true;
            }
        }

        return false;
    }

    private function dropIndexIfExists(string $table, string $indexName): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $database = DB::getDatabaseName();
        if (! $database) {
            return;
        }

        $exists = DB::selectOne(
            'SELECT 1 AS found
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?
             LIMIT 1',
            [$database, $table, $indexName]
        );

        if ($exists) {
            Schema::table($table, function (Blueprint $blueprint) use ($indexName) {
                $blueprint->dropUnique($indexName);
            });
        }
    }
};
