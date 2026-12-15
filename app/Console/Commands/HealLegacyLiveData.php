<?php

namespace App\Console\Commands;

use App\Models\Battery\BatteryOrder;
use App\Models\Battery\BatteryPurchase;
use App\Models\Retail\RetailOrder;
use App\Models\Retail\RetailPurchase;
use App\Models\Shared\UserActivityLog;
use App\Services\Battery\BatteryReportService;
use App\Services\Battery\FinancialReconciliationService as BatteryReconciliationService;
use App\Services\Retail\FinancialReconciliationService as RetailReconciliationService;
use App\Services\Retail\RetailReportService;
use App\Support\DateFilter;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class HealLegacyLiveData extends Command
{
    protected $signature = 'marss:heal-legacy-data
        {--apply : Persist deterministic Bucket A repairs inside a DB transaction (default is read-only dry-run)}
        {--json= : Optional file path to export the full forensic JSON report}';

    protected $description = 'Inspect and deterministically heal legacy V1 financial anomalies under the Two-Bucket rule (defaults strictly to read-only dry-run).';

    /** @var list<array{module: string, table: string, column: string}> */
    private const DATE_NORMALIZATION_TARGETS = [
        ['module' => 'retail', 'table' => 'product_returns', 'column' => 'date'],
        ['module' => 'battery', 'table' => 'battery_product_returns', 'column' => 'date'],
        ['module' => 'retail', 'table' => 'purchase_returns', 'column' => 'date'],
        ['module' => 'battery', 'table' => 'battery_purchase_returns', 'column' => 'date'],
        ['module' => 'retail', 'table' => 'expenses', 'column' => 'date'],
        ['module' => 'battery', 'table' => 'battery_expenses', 'column' => 'date'],
    ];

    public function handle(
        RetailReconciliationService $retailReconciler,
        BatteryReconciliationService $batteryReconciler,
        RetailReportService $retailReport,
        BatteryReportService $batteryReport,
    ): int {
        $apply = (bool) $this->option('apply');
        $jsonPath = $this->option('json');
        $today = Carbon::today()->toDateString();
        $dbName = (string) DB::connection()->getDatabaseName();

        $modeLabel = $apply ? 'APPLY (TRANSACTIONAL WRITE)' : 'DRY-RUN (READ-ONLY)';
        $this->newLine();
        $this->components->info("MARSS Corp Legacy Data Healing & Forensic Reconciliation [{$modeLabel}]");
        $this->line("Database : <comment>{$dbName}</comment> | Business Date : <comment>{$today}</comment> | Timezone : <comment>".config('app.timezone').'</comment>');
        $this->newLine();

        // 1. Pre-flight Reconciliation Snapshot (Read-Only)
        $reconcileBefore = [
            'retail' => $retailReconciler->reconcile(),
            'battery' => $batteryReconciler->reconcile(),
        ];

        // 2. Scan Bucket A (Deterministic Safe Auto-Heal) & Bucket B (Report-Only Manual Review)
        $bucketA = [
            'orphan_purchase_payments_zero' => [],
            'non_iso_dates' => [],
            'duplicate_invoice_discounts' => [],
            'purchase_payable_sync' => [],
        ];

        $bucketB = [
            'orphan_purchase_payments_nonzero' => [],
            'unparseable_dates' => [],
            'purchase_discrepancies_manual' => [],
            'orphan_order_details' => [],
            'drifted_orders' => [],
            'negative_stock_products' => [],
        ];

        $this->scanOrphanPurchasePayments($bucketA, $bucketB);
        $this->scanNonIsoDates($bucketA, $bucketB);
        $this->scanOrdersForDiscountsAndDrift($bucketA, $bucketB);
        $this->scanPurchasesForPayableSync($bucketA, $bucketB);
        $this->scanOrphanOrderDetails($bucketB);
        $this->scanNegativeStockProducts($bucketB);

        $plannedCount = count($bucketA['orphan_purchase_payments_zero'])
            + count($bucketA['non_iso_dates'])
            + count($bucketA['duplicate_invoice_discounts'])
            + count($bucketA['purchase_payable_sync']);

        // 3. Apply Bucket A Repairs Atomically (ONLY when --apply is explicitly passed)
        $appliedSummary = [
            'applied' => false,
            'total_mutated' => 0,
            'deleted_orphan_purchase_payments' => [],
            'normalized_dates' => [],
            'cleared_duplicate_discounts' => [],
            'synced_purchase_payables' => [],
        ];

        if ($apply) {
            $appliedSummary = $this->applyBucketARepairs($bucketA, $dbName);
        }

        // 4. Post-flight Reconciliation & Roll-Forward Cash Balance as of Today
        $reconcileAfter = $apply
            ? [
                'retail' => $retailReconciler->reconcile(),
                'battery' => $batteryReconciler->reconcile(),
            ]
            : $reconcileBefore;

        $cashBalanceToday = [
            'date' => $today,
            'retail' => [
                'opening_balance' => $retailReport->openingBalanceForDate($today),
                'closing_balance' => $retailReport->dailyLedger($today, $today)['closing_balance'],
            ],
            'battery' => [
                'opening_balance' => $batteryReport->openingBalanceForDate($today),
                'closing_balance' => $batteryReport->dailyLedger($today, $today)['closing_balance'],
            ],
        ];

        // 5. Render Structured CLI Report
        $this->renderBucketAOutput($bucketA, $apply, $appliedSummary);
        $this->renderBucketBOutput($bucketB);
        $this->renderReconciliationOutput($reconcileBefore, $reconcileAfter, $cashBalanceToday, $apply);

        // 6. Optional JSON Forensic Export
        $fullReport = [
            'generated_at' => Carbon::now()->toIso8601String(),
            'mode' => $apply ? 'apply' : 'dry-run',
            'database' => $dbName,
            'timezone' => config('app.timezone'),
            'bucket_a_planned_count' => $plannedCount,
            'bucket_a' => $bucketA,
            'applied_summary' => $appliedSummary,
            'bucket_b' => $bucketB,
            'reconciliation_before' => $reconcileBefore,
            'reconciliation_after' => $reconcileAfter,
            'cash_balance_today' => $cashBalanceToday,
        ];

        if (is_string($jsonPath) && trim($jsonPath) !== '') {
            $dir = dirname($jsonPath);
            if ($dir !== '' && $dir !== '.' && ! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            file_put_contents($jsonPath, json_encode($fullReport, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $this->components->info("Forensic JSON report exported to: {$jsonPath}");
        }

        if (! $apply) {
            $this->components->warn("DRY-RUN COMPLETE: {$plannedCount} deterministic Bucket A repair(s) identified; ZERO database rows were modified. Re-run with --apply when authorized.");
        } else {
            $this->components->info("APPLY COMPLETE: {$appliedSummary['total_mutated']} Bucket A repair(s) committed inside a single transaction. Bucket B items were NOT modified.");
        }

        return self::SUCCESS;
    }

    /**
     * Bucket A1 / B4: Orphan purchase_payment_details & battery_purchase_payment_details rows.
     */
    private function scanOrphanPurchasePayments(array &$bucketA, array &$bucketB): void
    {
        $targets = [
            ['module' => 'retail', 'payment_table' => 'purchase_payment_details', 'parent_table' => 'purchases'],
            ['module' => 'battery', 'payment_table' => 'battery_purchase_payment_details', 'parent_table' => 'battery_purchases'],
        ];

        foreach ($targets as $t) {
            if (! Schema::hasTable($t['payment_table']) || ! Schema::hasTable($t['parent_table'])) {
                continue;
            }

            $rows = DB::table($t['payment_table'].' as ppd')
                ->leftJoin($t['parent_table'].' as p', 'p.id', '=', 'ppd.purchases_id')
                ->whereNull('p.id')
                ->orderBy('ppd.id')
                ->select('ppd.*')
                ->get();

            foreach ($rows as $row) {
                $paid = Money::round($row->paid_amount ?? 0);
                $disc = Money::round($row->discount_amount ?? 0);
                $entry = [
                    'module' => $t['module'],
                    'table' => $t['payment_table'],
                    'id' => (int) $row->id,
                    'purchases_id' => (int) ($row->purchases_id ?? 0),
                    'paid_amount' => $paid,
                    'discount_amount' => $disc,
                    'payment_method' => (string) ($row->payment_method ?? ''),
                    'payment_status' => (string) ($row->payment_status ?? ''),
                    'date' => (string) ($row->purchase_due_collection_date ?? ''),
                    'snapshot' => (array) $row,
                ];

                if (Money::cmp($paid, '0.00') === 0 && Money::cmp($disc, '0.00') === 0) {
                    $bucketA['orphan_purchase_payments_zero'][] = $entry;
                } else {
                    $bucketB['orphan_purchase_payments_nonzero'][] = $entry;
                }
            }
        }
    }

    /**
     * Bucket A2 / B4: Non-ISO date strings across returns and expenses tables.
     */
    private function scanNonIsoDates(array &$bucketA, array &$bucketB): void
    {
        foreach (self::DATE_NORMALIZATION_TARGETS as $target) {
            if (! Schema::hasTable($target['table'])) {
                continue;
            }

            $rows = DB::table($target['table'])
                ->orderBy('id')
                ->get(['id', $target['column']]);

            foreach ($rows as $row) {
                $raw = (string) ($row->{$target['column']} ?? '');
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1 && DateFilter::parseDateString($raw) === $raw) {
                    continue;
                }

                $parsed = DateFilter::parseDateString($raw);
                if ($parsed !== null) {
                    $bucketA['non_iso_dates'][] = [
                        'module' => $target['module'],
                        'table' => $target['table'],
                        'column' => $target['column'],
                        'id' => (int) $row->id,
                        'old_value' => $raw,
                        'new_value' => $parsed,
                    ];
                } else {
                    $bucketB['unparseable_dates'][] = [
                        'module' => $target['module'],
                        'table' => $target['table'],
                        'column' => $target['column'],
                        'id' => (int) $row->id,
                        'raw_value' => $raw,
                    ];
                }
            }
        }
    }

    /**
     * Bucket A3 (Duplicate single-payment invoice discounts) & Bucket B2 (Drifted order headers).
     */
    private function scanOrdersForDiscountsAndDrift(array &$bucketA, array &$bucketB): void
    {
        $modules = [
            [
                'module' => 'retail',
                'orders' => fn () => RetailOrder::with(['customer', 'details', 'payments', 'productReturns'])->orderBy('id')->get(),
                'payment_table' => 'order_payment_details',
            ],
            [
                'module' => 'battery',
                'orders' => fn () => BatteryOrder::with(['customer', 'details', 'payments', 'productReturns'])->orderBy('id')->get(),
                'payment_table' => 'battery_order_payment_details',
            ],
        ];

        foreach ($modules as $cfg) {
            foreach (($cfg['orders'])() as $o) {
                $sub = Money::round($o->sub_total ?? 0);
                $orderDisc = Money::maxZero($o->discount_amount ?? 0);
                $delivery = Money::maxZero($o->delivery_charge ?? 0);
                $retAdj = Money::maxZero($o->return_adjustment_amount ?? 0);
                $paidHeader = Money::round($o->paid_amount ?? 0);
                $dueHeader = Money::round($o->due_amount ?? 0);

                $linesSum = Money::sum($o->details->map(fn ($d) => Money::mul($d->selling_price ?? 0, $d->quantity ?? 0)));
                $paySum = Money::sum($o->payments->pluck('paid_amount'));
                $payDiscSum = Money::sum($o->payments->pluck('discount_amount'));
                $retDueSum = Money::sum($o->productReturns->pluck('due_amount'));
                $retAmtSum = Money::sum($o->productReturns->pluck('amount'));
                $retDiscSum = Money::sum($o->productReturns->pluck('discount_amount'));

                // Bucket A3: Legacy duplicate single-payment invoice discount check
                $isDuplicateSinglePaymentDiscount = false;
                if ($o->payments->count() === 1) {
                    $onlyPay = $o->payments->first();
                    $onlyPayDisc = Money::maxZero($onlyPay->discount_amount ?? 0);
                    if (Money::cmp($onlyPayDisc, '0.00') > 0 && Money::cmp($orderDisc, '0.00') > 0 && Money::cmp($onlyPayDisc, $orderDisc) === 0) {
                        $singleDiscNet = Money::maxZero(Money::sub(
                            Money::add(Money::sub($sub, $orderDisc), $delivery),
                            $retAdj,
                        ));
                        $singleDiscExpectedDue = Money::maxZero(Money::sub($singleDiscNet, $paidHeader));
                        $dueMatchesSingle = Money::cmp(Money::abs(Money::sub($dueHeader, $singleDiscExpectedDue)), '0.01') <= 0;
                        $paidPlusDueMatchesSingle = Money::cmp(Money::abs(Money::sub(Money::add($paidHeader, $dueHeader), $singleDiscNet)), '0.01') <= 0;

                        if ($dueMatchesSingle && $paidPlusDueMatchesSingle) {
                            $isDuplicateSinglePaymentDiscount = true;
                            $bucketA['duplicate_invoice_discounts'][] = [
                                'module' => $cfg['module'],
                                'payment_table' => $cfg['payment_table'],
                                'order_id' => (int) $o->id,
                                'order_no' => (string) ($o->order_no ?? "#{$o->id}"),
                                'payment_id' => (int) $onlyPay->id,
                                'order_discount' => $orderDisc,
                                'old_payment_discount' => $onlyPayDisc,
                                'new_payment_discount' => '0.00',
                                'sub_total' => $sub,
                                'delivery_charge' => $delivery,
                                'return_adjustment' => $retAdj,
                                'paid_amount' => $paidHeader,
                                'due_amount' => $dueHeader,
                                'single_discount_expected_due' => $singleDiscExpectedDue,
                            ];
                        }
                    }
                }

                // Bucket B2: Forensic drift inspection (using effective post-A3 payment discounts so A3-only orders aren't double-flagged)
                $effectivePayDiscSum = $isDuplicateSinglePaymentDiscount ? '0.00' : $payDiscSum;
                $expectedNetHeader = Money::maxZero(Money::sub(
                    Money::add(Money::sub($sub, $orderDisc), $delivery),
                    Money::add($retAdj, $effectivePayDiscSum),
                ));
                $expectedDueHeaderPaid = Money::maxZero(Money::sub($expectedNetHeader, $paidHeader));
                $expectedDueLedgerPaid = Money::maxZero(Money::sub($expectedNetHeader, $paySum));

                $reasons = [];
                if (Money::cmp(Money::abs(Money::sub($sub, $linesSum)), '0.01') > 0) {
                    $reasons[] = "sub_total({$sub}) != lines_sum({$linesSum})";
                }
                if (Money::cmp(Money::abs(Money::sub($paidHeader, $paySum)), '0.01') > 0) {
                    $reasons[] = "orders.paid_amount({$paidHeader}) != SUM(payments.paid_amount)({$paySum})";
                }
                if (Money::cmp(Money::abs(Money::sub($retAdj, $retDueSum)), '0.01') > 0) {
                    $reasons[] = "orders.return_adjustment_amount({$retAdj}) != SUM(product_returns.due_amount)({$retDueSum})";
                }
                if (Money::cmp(Money::abs(Money::sub($dueHeader, $expectedDueHeaderPaid)), '0.01') > 0) {
                    $reasons[] = "orders.due_amount({$dueHeader}) != expected_due_from_header_paid({$expectedDueHeaderPaid})";
                }

                $detailsReturnQty = (int) $o->details->sum(fn ($d) => (int) ($d->return_quantity ?? 0));
                $tableReturnQty = (int) $o->productReturns->sum(fn ($r) => (int) ($r->quantity ?? 0));
                if ($detailsReturnQty !== $tableReturnQty) {
                    $reasons[] = "details.return_quantity_sum({$detailsReturnQty}) != product_returns.quantity_sum({$tableReturnQty})";
                }

                if ($reasons !== []) {
                    $bucketB['drifted_orders'][] = [
                        'module' => $cfg['module'],
                        'order_id' => (int) $o->id,
                        'order_no' => (string) ($o->order_no ?? "#{$o->id}"),
                        'invoice_date' => (string) ($o->invoice_date ?? $o->created_at?->toDateString() ?? ''),
                        'customer_id' => $o->customer_id !== null ? (int) $o->customer_id : null,
                        'customer_name' => (string) ($o->customer?->customer_name ?? 'N/A'),
                        'header' => [
                            'sub_total' => $sub,
                            'lines_sum' => $linesSum,
                            'discount_amount' => $orderDisc,
                            'delivery_charge' => $delivery,
                            'return_adjustment_amount' => $retAdj,
                            'paid_amount' => $paidHeader,
                            'due_amount' => $dueHeader,
                        ],
                        'computed' => [
                            'payments_sum' => $paySum,
                            'payments_discount_sum' => $payDiscSum,
                            'returns_amount_sum' => $retAmtSum,
                            'returns_discount_sum' => $retDiscSum,
                            'returns_due_sum' => $retDueSum,
                            'expected_due_using_header_paid' => $expectedDueHeaderPaid,
                            'expected_due_using_payments_sum' => $expectedDueLedgerPaid,
                        ],
                        'payments' => $o->payments->map(fn ($p) => [
                            'id' => (int) $p->id,
                            'paid_amount' => Money::round($p->paid_amount ?? 0),
                            'discount_amount' => Money::round($p->discount_amount ?? 0),
                            'payment_method' => (string) ($p->payment_method ?? ''),
                            'payment_status' => (string) ($p->payment_status ?? ''),
                            'due_collection_date' => (string) ($p->due_collection_date ?? ''),
                            'transaction_id' => (string) ($p->transaction_id ?? ''),
                            'created_at' => (string) ($p->created_at ?? ''),
                        ])->values()->all(),
                        'returns' => $o->productReturns->map(fn ($r) => [
                            'id' => (int) $r->id,
                            'return_number' => (string) ($r->return_number ?? ''),
                            'order_detail_id' => $r->order_detail_id !== null ? (int) $r->order_detail_id : null,
                            'product_id' => $r->product_id !== null ? (int) $r->product_id : null,
                            'quantity' => (int) ($r->quantity ?? 0),
                            'unit_price' => Money::round($r->unit_price ?? 0),
                            'amount' => Money::round($r->amount ?? 0),
                            'discount_amount' => Money::round($r->discount_amount ?? 0),
                            'due_amount' => Money::round($r->due_amount ?? 0),
                            'date' => (string) ($r->date ?? ''),
                        ])->values()->all(),
                        'reasons' => $reasons,
                    ];
                }
            }
        }
    }

    /**
     * Bucket A4 / B4: purchases.purchase_payable_amount & battery_purchases.purchase_payable_amount sync.
     */
    private function scanPurchasesForPayableSync(array &$bucketA, array &$bucketB): void
    {
        $modules = [
            [
                'module' => 'retail',
                'table' => 'purchases',
                'purchases' => fn () => RetailPurchase::with(['supplier', 'orderDetails', 'paymentDetails', 'purchaseReturns'])->orderBy('id')->get(),
            ],
            [
                'module' => 'battery',
                'table' => 'battery_purchases',
                'purchases' => fn () => BatteryPurchase::with(['supplier', 'orderDetails', 'paymentDetails', 'purchaseReturns'])->orderBy('id')->get(),
            ],
        ];

        foreach ($modules as $cfg) {
            foreach (($cfg['purchases'])() as $p) {
                $grand = Money::round($p->grand_subtotal ?? 0);
                $linesSum = Money::sum($p->orderDetails->map(fn ($d) => Money::mul($d->cost_price ?? 0, $d->quantity ?? 0)));
                $discount = Money::maxZero($p->discount_amount ?? 0);
                $delivery = Money::maxZero($p->delivery_charge ?? 0);
                $paidHeader = Money::round($p->paid_amount ?? 0);
                $paySum = Money::sum($p->paymentDetails->pluck('paid_amount'));
                $retAdjHeader = Money::maxZero($p->return_adjustment_amount ?? 0);
                $returnsDueSum = Money::sum($p->purchaseReturns->pluck('due_amount'));
                $returnsNetSum = Money::sum($p->purchaseReturns->map(fn ($r) => Money::maxZero(Money::sub($r->amount ?? 0, $r->discount_amount ?? 0))));
                $due = Money::round($p->due_amount ?? 0);
                $payable = Money::round($p->purchase_payable_amount ?? 0);

                $expectedDueLedger = Money::maxZero(Money::sub(
                    Money::sub(Money::add(Money::sub($grand, $discount), $delivery), $paySum),
                    $returnsDueSum,
                ));
                $expectedDueHeaderRet = Money::maxZero(Money::sub(
                    Money::sub(Money::add(Money::sub($grand, $discount), $delivery), $paySum),
                    $retAdjHeader,
                ));

                $payableMismatch = Money::cmp(Money::abs(Money::sub($payable, $due)), '0.01') > 0;
                $linesMatch = Money::cmp(Money::abs(Money::sub($grand, $linesSum)), '0.01') <= 0;
                $paidMatches = Money::cmp(Money::abs(Money::sub($paidHeader, $paySum)), '0.01') <= 0;
                $dueMatchesLedger = Money::cmp(Money::abs(Money::sub($due, $expectedDueLedger)), '0.01') <= 0;
                $dueMatchesHeaderRet = Money::cmp(Money::abs(Money::sub($due, $expectedDueHeaderRet)), '0.01') <= 0;

                if ($payableMismatch && $linesMatch && $paidMatches && $dueMatchesLedger && $dueMatchesHeaderRet) {
                    $bucketA['purchase_payable_sync'][] = [
                        'module' => $cfg['module'],
                        'table' => $cfg['table'],
                        'id' => (int) $p->id,
                        'purchase_id' => (string) ($p->purchase_id ?? "#{$p->id}"),
                        'supplier_name' => (string) ($p->supplier?->name ?? 'N/A'),
                        'grand_subtotal' => $grand,
                        'lines_sum' => $linesSum,
                        'discount_amount' => $discount,
                        'delivery_charge' => $delivery,
                        'payments_sum' => $paySum,
                        'returns_due_sum' => $returnsDueSum,
                        'old_purchase_payable_amount' => $payable,
                        'due_amount' => $due,
                        'expected_due' => $expectedDueLedger,
                    ];

                    continue;
                }

                // Any non-reconciling purchase (whether payable mismatches or due/paid/lines drift) goes to Bucket B
                $reasons = [];
                if (! $linesMatch) {
                    $reasons[] = "grand_subtotal({$grand}) != lines_sum({$linesSum})";
                }
                if (! $paidMatches) {
                    $reasons[] = "paid_amount({$paidHeader}) != payments_sum({$paySum})";
                }
                if (! $dueMatchesLedger) {
                    $reasons[] = "due_amount({$due}) != expected_due_ledger({$expectedDueLedger})";
                }
                if (! $dueMatchesHeaderRet) {
                    $reasons[] = "due_amount({$due}) != expected_due_header_ret({$expectedDueHeaderRet})";
                }
                if ($payableMismatch) {
                    $reasons[] = "purchase_payable_amount({$payable}) != due_amount({$due})";
                }

                if ($reasons !== []) {
                    $bucketB['purchase_discrepancies_manual'][] = [
                        'module' => $cfg['module'],
                        'table' => $cfg['table'],
                        'id' => (int) $p->id,
                        'purchase_id' => (string) ($p->purchase_id ?? "#{$p->id}"),
                        'date' => (string) ($p->date ?? ''),
                        'supplier_name' => (string) ($p->supplier?->name ?? 'N/A'),
                        'grand_subtotal' => $grand,
                        'lines_sum' => $linesSum,
                        'discount_amount' => $discount,
                        'delivery_charge' => $delivery,
                        'paid_amount_header' => $paidHeader,
                        'payments_sum' => $paySum,
                        'return_adjustment_header' => $retAdjHeader,
                        'returns_due_sum' => $returnsDueSum,
                        'returns_net_sum' => $returnsNetSum,
                        'due_amount' => $due,
                        'purchase_payable_amount' => $payable,
                        'expected_due_ledger' => $expectedDueLedger,
                        'payments' => $p->paymentDetails->map(fn ($pd) => [
                            'id' => (int) $pd->id,
                            'paid_amount' => Money::round($pd->paid_amount ?? 0),
                            'discount_amount' => Money::round($pd->discount_amount ?? 0),
                            'payment_method' => (string) ($pd->payment_method ?? ''),
                            'payment_status' => (string) ($pd->payment_status ?? ''),
                            'date' => (string) ($pd->purchase_due_collection_date ?? ''),
                        ])->values()->all(),
                        'returns' => $p->purchaseReturns->map(fn ($pr) => [
                            'id' => (int) $pr->id,
                            'return_number' => (string) ($pr->return_number ?? ''),
                            'quantity' => (int) ($pr->quantity ?? 0),
                            'amount' => Money::round($pr->amount ?? 0),
                            'discount_amount' => Money::round($pr->discount_amount ?? 0),
                            'due_amount' => Money::round($pr->due_amount ?? 0),
                            'date' => (string) ($pr->date ?? ''),
                        ])->values()->all(),
                        'reasons' => $reasons,
                    ];
                }
            }
        }
    }

    /**
     * Bucket B1: Orphan order_details & battery_order_details (NEVER auto-deleted).
     */
    private function scanOrphanOrderDetails(array &$bucketB): void
    {
        $targets = [
            ['module' => 'retail', 'details' => 'order_details', 'orders' => 'orders', 'products' => 'products'],
            ['module' => 'battery', 'details' => 'battery_order_details', 'orders' => 'battery_orders', 'products' => 'battery_products'],
        ];

        foreach ($targets as $t) {
            if (! Schema::hasTable($t['details'])) {
                continue;
            }

            $rows = DB::table($t['details'].' as od')
                ->leftJoin($t['products'].' as p', 'p.id', '=', 'od.product_id')
                ->leftJoin($t['orders'].' as o', 'o.id', '=', 'od.order_id')
                ->where(fn ($q) => $q->whereNull('p.id')->orWhereNull('o.id'))
                ->orderBy('od.order_id')
                ->orderBy('od.id')
                ->get([
                    'od.id as detail_id',
                    'od.order_id',
                    'o.order_no',
                    'o.invoice_date',
                    'od.product_id',
                    'od.quantity',
                    'od.return_quantity',
                    'od.price',
                    'od.selling_price',
                    DB::raw('CASE WHEN o.id IS NULL THEN 1 ELSE 0 END as missing_order'),
                    DB::raw('CASE WHEN p.id IS NULL THEN 1 ELSE 0 END as missing_product'),
                ]);

            foreach ($rows as $row) {
                $bucketB['orphan_order_details'][] = [
                    'module' => $t['module'],
                    'order_id' => (int) $row->order_id,
                    'order_no' => (string) ($row->order_no ?? "MISSING_ORDER(#{$row->order_id})"),
                    'invoice_date' => (string) ($row->invoice_date ?? ''),
                    'detail_id' => (int) $row->detail_id,
                    'missing_product_id' => (int) $row->product_id,
                    'missing_order' => (bool) $row->missing_order,
                    'missing_product' => (bool) $row->missing_product,
                    'quantity' => (string) $row->quantity,
                    'return_quantity' => (int) ($row->return_quantity ?? 0),
                    'cost_price' => Money::round($row->price ?? 0),
                    'selling_price' => Money::round($row->selling_price ?? 0),
                    'line_total' => Money::mul($row->selling_price ?? 0, $row->quantity ?? 0),
                ];
            }
        }
    }

    /**
     * Bucket B3: Negative-stock products (NEVER auto-zeroed without physical count).
     */
    private function scanNegativeStockProducts(array &$bucketB): void
    {
        $targets = [
            ['module' => 'retail', 'table' => 'products'],
            ['module' => 'battery', 'table' => 'battery_products'],
        ];

        foreach ($targets as $t) {
            if (! Schema::hasTable($t['table'])) {
                continue;
            }

            $rows = DB::table($t['table'])
                ->whereRaw("CAST(COALESCE(NULLIF(TRIM(quantity), ''), '0') AS SIGNED) < 0")
                ->orderBy('id')
                ->get(['id', 'product_name', 'quantity', 'cost_price', 'sell_price']);

            foreach ($rows as $row) {
                $bucketB['negative_stock_products'][] = [
                    'module' => $t['module'],
                    'table' => $t['table'],
                    'id' => (int) $row->id,
                    'product_name' => (string) $row->product_name,
                    'quantity' => (int) round((float) $row->quantity),
                    'cost_price' => Money::round($row->cost_price ?? 0),
                    'sell_price' => Money::round($row->sell_price ?? 0),
                ];
            }
        }
    }

    /**
     * Execute Bucket A deterministic repairs inside ONE atomic DB transaction.
     *
     * @return array<string, mixed>
     */
    private function applyBucketARepairs(array $bucketA, string $dbName): array
    {
        $deletedOrphans = [];
        $normalizedDates = [];
        $clearedDiscounts = [];
        $syncedPayables = [];

        DB::transaction(function () use ($bucketA, $dbName, &$deletedOrphans, &$normalizedDates, &$clearedDiscounts, &$syncedPayables): void {
            // A1: Delete strictly zero-value orphan purchase payment rows (re-verified under lock)
            foreach ($bucketA['orphan_purchase_payments_zero'] as $item) {
                $parentTable = $item['module'] === 'battery' ? 'battery_purchases' : 'purchases';
                $row = DB::table($item['table'])->where('id', $item['id'])->lockForUpdate()->first();
                if (! $row) {
                    continue;
                }
                $parentExists = DB::table($parentTable)->where('id', $row->purchases_id)->exists();
                $paid = Money::round($row->paid_amount ?? 0);
                $disc = Money::round($row->discount_amount ?? 0);
                if (! $parentExists && Money::cmp($paid, '0.00') === 0 && Money::cmp($disc, '0.00') === 0) {
                    DB::table($item['table'])->where('id', $item['id'])->delete();
                    $deletedOrphans[] = $item;
                }
            }

            // A2: Normalize parseable non-ISO dates to YYYY-MM-DD (re-verified under lock)
            foreach ($bucketA['non_iso_dates'] as $item) {
                $row = DB::table($item['table'])->where('id', $item['id'])->lockForUpdate()->first(['id', $item['column']]);
                if (! $row) {
                    continue;
                }
                $current = (string) ($row->{$item['column']} ?? '');
                if ($current !== $item['new_value']) {
                    $reParsed = DateFilter::parseDateString($current);
                    if ($reParsed !== null && $reParsed !== $current) {
                        DB::table($item['table'])->where('id', $item['id'])->update([
                            $item['column'] => $reParsed,
                        ]);
                        $normalizedDates[] = array_merge($item, ['old_value' => $current, 'new_value' => $reParsed]);
                    }
                }
            }

            // A3: Clear duplicate single-payment invoice discounts (re-verified under lock)
            foreach ($bucketA['duplicate_invoice_discounts'] as $item) {
                $orderTable = $item['module'] === 'battery' ? 'battery_orders' : 'orders';
                $orderRow = DB::table($orderTable)->where('id', $item['order_id'])->lockForUpdate()->first();
                $payRows = DB::table($item['payment_table'])->where('order_id', $item['order_id'])->orderBy('id')->lockForUpdate()->get();
                if (! $orderRow || $payRows->count() !== 1) {
                    continue;
                }
                $onlyPay = $payRows->first();
                if ((int) $onlyPay->id !== $item['payment_id']) {
                    continue;
                }
                $payDisc = Money::maxZero($onlyPay->discount_amount ?? 0);
                $orderDisc = Money::maxZero($orderRow->discount_amount ?? 0);
                if (Money::cmp($payDisc, '0.00') > 0 && Money::cmp($payDisc, $orderDisc) === 0) {
                    DB::table($item['payment_table'])->where('id', $item['payment_id'])->update([
                        'discount_amount' => '0.00',
                    ]);
                    $clearedDiscounts[] = $item;
                }
            }

            // A4: Sync verified purchase_payable_amount = due_amount (re-verified under lock)
            foreach ($bucketA['purchase_payable_sync'] as $item) {
                $pRow = DB::table($item['table'])->where('id', $item['id'])->lockForUpdate()->first();
                if (! $pRow) {
                    continue;
                }
                $currentPayable = Money::round($pRow->purchase_payable_amount ?? 0);
                $currentDue = Money::round($pRow->due_amount ?? 0);
                if (Money::cmp(Money::abs(Money::sub($currentPayable, $currentDue)), '0.01') > 0) {
                    DB::table($item['table'])->where('id', $item['id'])->update([
                        'purchase_payable_amount' => $currentDue,
                    ]);
                    $syncedPayables[] = array_merge($item, [
                        'old_purchase_payable_amount' => $currentPayable,
                        'new_purchase_payable_amount' => $currentDue,
                    ]);
                }
            }

            $totalMutated = count($deletedOrphans) + count($normalizedDates) + count($clearedDiscounts) + count($syncedPayables);

            $auditPayload = [
                'database' => $dbName,
                'total_mutated' => $totalMutated,
                'deleted_orphan_purchase_payments' => $deletedOrphans,
                'normalized_dates' => $normalizedDates,
                'cleared_duplicate_discounts' => $clearedDiscounts,
                'synced_purchase_payables' => $syncedPayables,
            ];

            Log::info('marss:heal-legacy-data', $auditPayload);

            if ($totalMutated > 0 && Schema::hasTable('user_activity_logs')) {
                UserActivityLog::create([
                    'user_id' => null,
                    'user_name' => 'Artisan CLI',
                    'user_role' => 'system',
                    'user_email' => null,
                    'action' => 'Data Heal',
                    'module' => 'System / Legacy Migration',
                    'description' => "marss:heal-legacy-data --apply committed {$totalMutated} Bucket A repair(s) on {$dbName}",
                    'details' => $auditPayload,
                    'ip_address' => null,
                    'user_agent' => 'php-cli',
                ]);
            }
        });

        $totalMutated = count($deletedOrphans) + count($normalizedDates) + count($clearedDiscounts) + count($syncedPayables);

        return [
            'applied' => true,
            'total_mutated' => $totalMutated,
            'deleted_orphan_purchase_payments' => $deletedOrphans,
            'normalized_dates' => $normalizedDates,
            'cleared_duplicate_discounts' => $clearedDiscounts,
            'synced_purchase_payables' => $syncedPayables,
        ];
    }

    private function renderBucketAOutput(array $bucketA, bool $apply, array $appliedSummary): void
    {
        $statusWord = $apply ? 'APPLIED' : 'PLANNED (DRY-RUN)';
        $this->line('<fg=green;options=bold>=== BUCKET A — DETERMINISTIC SAFE AUTO-HEAL ('.$statusWord.') ===</>');

        // A1
        $this->line('<comment>A1. Zero-Value Orphan Purchase Payment Rows:</comment>');
        if ($bucketA['orphan_purchase_payments_zero'] === []) {
            $this->line('  (none)');
        } else {
            $this->table(
                ['Module', 'Table', 'ID', 'Missing Purchase ID', 'Paid', 'Discount', 'Method', 'Date'],
                array_map(fn ($r) => [
                    $r['module'], $r['table'], $r['id'], $r['purchases_id'],
                    $r['paid_amount'], $r['discount_amount'], $r['payment_method'], $r['date'],
                ], $bucketA['orphan_purchase_payments_zero']),
            );
        }

        // A2
        $this->line('<comment>A2. Non-ISO Date Normalization (YYYY-MM-DD):</comment>');
        if ($bucketA['non_iso_dates'] === []) {
            $this->line('  (none)');
        } else {
            $this->table(
                ['Module', 'Table', 'Row ID', 'Old Date', 'Normalized Date'],
                array_map(fn ($r) => [
                    $r['module'], $r['table'], $r['id'], $r['old_value'], $r['new_value'],
                ], $bucketA['non_iso_dates']),
            );
        }

        // A3
        $this->line('<comment>A3. Duplicate Single-Payment Invoice Discounts (set payment.discount_amount = 0.00):</comment>');
        if ($bucketA['duplicate_invoice_discounts'] === []) {
            $this->line('  (none)');
        } else {
            $this->table(
                ['Module', 'Order ID', 'Order No', 'Payment ID', 'Order Disc', 'Pay Disc (Old -> New)', 'Paid', 'Due (Verified)'],
                array_map(fn ($r) => [
                    $r['module'], $r['order_id'], $r['order_no'], $r['payment_id'],
                    $r['order_discount'], "{$r['old_payment_discount']} -> {$r['new_payment_discount']}",
                    $r['paid_amount'], $r['due_amount'],
                ], $bucketA['duplicate_invoice_discounts']),
            );
        }

        // A4
        $this->line('<comment>A4. Verified Purchase purchase_payable_amount Sync (= due_amount):</comment>');
        if ($bucketA['purchase_payable_sync'] === []) {
            $this->line('  (none)');
        } else {
            $this->table(
                ['Module', 'ID', 'Purchase No', 'Supplier', 'Grand', 'Disc', 'Paid', 'Returns', 'Payable (Old -> New)'],
                array_map(fn ($r) => [
                    $r['module'], $r['id'], $r['purchase_id'], $r['supplier_name'],
                    $r['grand_subtotal'], $r['discount_amount'], $r['payments_sum'], $r['returns_due_sum'],
                    "{$r['old_purchase_payable_amount']} -> {$r['due_amount']}",
                ], $bucketA['purchase_payable_sync']),
            );
        }

        if ($apply) {
            $this->line("  -> Committed Bucket A mutations: <info>{$appliedSummary['total_mutated']}</info>");
        }
        $this->newLine();
    }

    private function renderBucketBOutput(array $bucketB): void
    {
        $this->line('<fg=yellow;options=bold>=== BUCKET B — REPORT-ONLY MANUAL REVIEW (NEVER AUTO-MUTATED) ===</>');

        // B1: Orphan order details
        $this->line('<comment>B1. Orphan Order Details (missing product or order — preserved for historical sales integrity):</comment>');
        if ($bucketB['orphan_order_details'] === []) {
            $this->line('  (none)');
        } else {
            $this->table(
                ['Module', 'Order ID', 'Order No', 'Date', 'Detail ID', 'Missing Prod ID', 'Qty', 'Sell Price', 'Line Total'],
                array_map(fn ($r) => [
                    $r['module'], $r['order_id'], $r['order_no'], $r['invoice_date'],
                    $r['detail_id'], $r['missing_product_id'], $r['quantity'], $r['selling_price'], $r['line_total'],
                ], $bucketB['orphan_order_details']),
            );
        }

        // B2: Drifted orders with full forensic breakdown
        $this->line('<comment>B2. Drifted Order Headers (Forensic Payment & Return Breakdown):</comment>');
        if ($bucketB['drifted_orders'] === []) {
            $this->line('  (none)');
        } else {
            foreach ($bucketB['drifted_orders'] as $ord) {
                $h = $ord['header'];
                $c = $ord['computed'];
                $this->line("  <fg=cyan;options=bold>[{$ord['module']}] Order #{$ord['order_id']} ({$ord['order_no']}) — {$ord['customer_name']} — Date: {$ord['invoice_date']}</>");
                $this->line("    Reasons  : ".implode(' | ', $ord['reasons']));
                $this->line("    Header   : sub_total={$h['sub_total']} (lines={$h['lines_sum']}), disc={$h['discount_amount']}, deliv={$h['delivery_charge']}, ret_adj={$h['return_adjustment_amount']}, paid={$h['paid_amount']}, due={$h['due_amount']}");
                $this->line("    Computed : payments_sum={$c['payments_sum']}, pay_disc_sum={$c['payments_discount_sum']}, returns_amt={$c['returns_amount_sum']}, returns_due={$c['returns_due_sum']}, exp_due(hdr_paid)={$c['expected_due_using_header_paid']}, exp_due(pay_sum)={$c['expected_due_using_payments_sum']}");

                if ($ord['payments'] !== []) {
                    $this->table(
                        ['Pay ID', 'Paid', 'Discount', 'Method', 'Status', 'Date', 'Trx ID'],
                        array_map(fn ($p) => [
                            $p['id'], $p['paid_amount'], $p['discount_amount'],
                            $p['payment_method'], $p['payment_status'], $p['due_collection_date'], $p['transaction_id'],
                        ], $ord['payments']),
                    );
                }
                if ($ord['returns'] !== []) {
                    $this->table(
                        ['Ret ID', 'Ret No', 'Detail ID', 'Prod ID', 'Qty', 'Unit Price', 'Amount', 'Discount', 'Due Adj', 'Date'],
                        array_map(fn ($r) => [
                            $r['id'], $r['return_number'], $r['order_detail_id'] ?? 'NULL', $r['product_id'] ?? 'NULL',
                            $r['quantity'], $r['unit_price'], $r['amount'], $r['discount_amount'], $r['due_amount'], $r['date'],
                        ], $ord['returns']),
                    );
                }
            }
        }

        // B3: Negative stock
        $this->line('<comment>B3. Negative-Stock Products (requires physical inventory recount):</comment>');
        if ($bucketB['negative_stock_products'] === []) {
            $this->line('  (none)');
        } else {
            $this->table(
                ['Module', 'Product ID', 'Product Name', 'Current Qty', 'Cost Price', 'Sell Price'],
                array_map(fn ($r) => [
                    $r['module'], $r['id'], $r['product_name'], $r['quantity'], $r['cost_price'], $r['sell_price'],
                ], $bucketB['negative_stock_products']),
            );
        }

        // B4: Non-reconciling purchases, non-zero orphans, unparseable dates
        if ($bucketB['purchase_discrepancies_manual'] !== []) {
            $this->line('<comment>B4a. Non-Reconciling Purchases (Manual Review — NOT auto-synced):</comment>');
            foreach ($bucketB['purchase_discrepancies_manual'] as $p) {
                $this->line("  <fg=cyan;options=bold>[{$p['module']}] Purchase #{$p['id']} ({$p['purchase_id']}) — {$p['supplier_name']} — Date: {$p['date']}</>");
                $this->line("    Reasons  : ".implode(' | ', $p['reasons']));
                $this->line("    Math     : grand={$p['grand_subtotal']} (lines={$p['lines_sum']}), disc={$p['discount_amount']}, deliv={$p['delivery_charge']}, paid_hdr={$p['paid_amount_header']}, pay_sum={$p['payments_sum']}, ret_hdr={$p['return_adjustment_header']}, ret_due={$p['returns_due_sum']}, due={$p['due_amount']}, payable={$p['purchase_payable_amount']}, exp_due={$p['expected_due_ledger']}");
            }
        }

        if ($bucketB['orphan_purchase_payments_nonzero'] !== []) {
            $this->line('<comment>B4b. Non-Zero Orphan Purchase Payments (Manual Review — NOT auto-deleted):</comment>');
            $this->table(
                ['Module', 'Table', 'ID', 'Missing Purchase ID', 'Paid', 'Discount', 'Method', 'Date'],
                array_map(fn ($r) => [
                    $r['module'], $r['table'], $r['id'], $r['purchases_id'],
                    $r['paid_amount'], $r['discount_amount'], $r['payment_method'], $r['date'],
                ], $bucketB['orphan_purchase_payments_nonzero']),
            );
        }

        if ($bucketB['unparseable_dates'] !== []) {
            $this->line('<comment>B4c. Unparseable Date Strings (Manual Review — skipped):</comment>');
            $this->table(
                ['Module', 'Table', 'Column', 'Row ID', 'Raw Value'],
                array_map(fn ($r) => [
                    $r['module'], $r['table'], $r['column'], $r['id'], $r['raw_value'],
                ], $bucketB['unparseable_dates']),
            );
        }

        $this->newLine();
    }

    private function renderReconciliationOutput(array $before, array $after, array $cashToday, bool $apply): void
    {
        $this->line('<fg=cyan;options=bold>=== RECONCILIATION SUMMARY & TODAY ROLL-FORWARD CASH BALANCE ===</>');
        $rows = [];
        foreach (['retail', 'battery'] as $mod) {
            $b = $before[$mod];
            $a = $after[$mod];
            $rows[] = [
                strtoupper($mod),
                "{$b['purchases']['reconciled']}/{$b['purchases']['total']}" . ($apply ? " -> {$a['purchases']['reconciled']}/{$a['purchases']['total']}" : ''),
                "{$b['orders']['reconciled']}/{$b['orders']['total']}" . ($apply ? " -> {$a['orders']['reconciled']}/{$a['orders']['total']}" : ''),
                "OD:{$b['orphans']['orphan_order_details_count']} PP:{$b['orphans']['orphan_purchase_payments_count']}"
                    . ($apply ? " -> OD:{$a['orphans']['orphan_order_details_count']} PP:{$a['orphans']['orphan_purchase_payments_count']}" : ''),
                "Neg:{$a['stock']['negative_stock_count']} Units:{$a['stock']['total_units']}",
                ($a['ledger_check']['balanced'] ? 'BALANCED' : 'DRIFT') . ' / ' . ($a['ledger_check']['roll_forward_continuous'] ? 'CONT' : 'BREAK'),
                $cashToday[$mod]['opening_balance'],
                $cashToday[$mod]['closing_balance'],
            ];
        }

        $this->table(
            ['Module', 'Purchases OK', 'Orders OK', 'Orphans', 'Stock', 'Ledger Check', "Opening ({$cashToday['date']})", "Closing ({$cashToday['date']})"],
            $rows,
        );
        $this->newLine();
    }
}
