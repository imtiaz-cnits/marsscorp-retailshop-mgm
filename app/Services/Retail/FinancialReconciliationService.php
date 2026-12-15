<?php

namespace App\Services\Retail;

use App\Models\Retail\RetailCustomer;
use App\Models\Retail\RetailOpeningBalance;
use App\Models\Retail\RetailOrder;
use App\Models\Retail\RetailProduct;
use App\Models\Retail\RetailPurchase;
use App\Models\Retail\RetailSupplier;
use App\Support\DateFilter;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Independent Retail Financial Reconciliation Service (Section 8.6).
 * Performs read-only database-level verification of Retail accounting invariants.
 */
class FinancialReconciliationService
{
    public function __construct(
        private readonly RetailReportService $reportService,
    ) {}

    /**
     * Execute full Retail reconciliation audit.
     *
     * @return array<string, mixed>
     */
    public function reconcile(): array
    {
        return [
            'module' => 'retail',
            'purchases' => $this->reconcilePurchases(),
            'orders' => $this->reconcileOrders(),
            'orphans' => $this->reconcileOrphans(),
            'stock' => $this->reconcileStock(),
            'customers' => $this->reconcileCustomers(),
            'suppliers' => $this->reconcileSuppliers(),
            'ledger_check' => $this->reconcileDailyLedgerBalance(),
        ];
    }

    /**
     * @return array{total: int, reconciled: int, discrepancies: list<array<string, mixed>>}
     */
    public function reconcilePurchases(): array
    {
        $purchases = RetailPurchase::with(['orderDetails', 'paymentDetails'])->get();
        $discrepancies = [];

        foreach ($purchases as $p) {
            $linesSum = Money::sum($p->orderDetails->map(fn ($d) => Money::mul($d->cost_price, $d->quantity)));
            $paySum = Money::sum($p->paymentDetails->pluck('paid_amount'));
            $grand = Money::round($p->grand_subtotal ?? 0);
            $net = Money::maxZero(Money::sub(
                Money::add(Money::sub($grand, $p->discount_amount ?? 0), $p->delivery_charge ?? 0),
                $p->return_adjustment_amount ?? 0,
            ));
            $expectedDue = Money::maxZero(Money::sub($net, $p->paid_amount ?? 0));

            $issues = [];
            if (Money::cmp(Money::abs(Money::sub($grand, $linesSum)), '0.01') > 0) {
                $issues[] = "grand_subtotal({$grand}) != lines({$linesSum})";
            }
            if (Money::cmp(Money::abs(Money::sub($p->paid_amount ?? 0, $paySum)), '0.01') > 0) {
                $issues[] = "paid({$p->paid_amount}) != payments_sum({$paySum})";
            }
            if (Money::cmp(Money::abs(Money::sub($p->due_amount ?? 0, $expectedDue)), '0.01') > 0) {
                $issues[] = "due({$p->due_amount}) != expected_due({$expectedDue})";
            }
            $payableAmt = Money::round($p->purchase_payable_amount ?? 0);
            $dueAmt = Money::round($p->due_amount ?? 0);
            if (Money::cmp(Money::abs(Money::sub($payableAmt, $dueAmt)), '0.01') > 0) {
                $issues[] = "purchase_payable_amount({$payableAmt}) != due_amount({$dueAmt})";
            }

            if ($issues) {
                $discrepancies[] = ['id' => $p->id, 'purchase_id' => $p->purchase_id, 'issues' => $issues];
            }
        }

        return [
            'total' => $purchases->count(),
            'reconciled' => $purchases->count() - count($discrepancies),
            'discrepancies' => $discrepancies,
        ];
    }

    /**
     * @return array{total: int, reconciled: int, discrepancies: list<array<string, mixed>>}
     */
    public function reconcileOrders(): array
    {
        $orders = RetailOrder::with(['details', 'payments', 'productReturns'])->get();
        $discrepancies = [];

        foreach ($orders as $o) {
            $linesSum = Money::sum($o->details->map(fn ($d) => Money::mul($d->selling_price, $d->quantity)));
            $paySum = Money::sum($o->payments->pluck('paid_amount'));
            $payDiscSum = Money::sum($o->payments->pluck('discount_amount'));
            $sub = Money::round($o->sub_total ?? 0);
            $net = Money::maxZero(Money::sub(
                Money::add(Money::sub($sub, $o->discount_amount ?? 0), $o->delivery_charge ?? 0),
                Money::add($o->return_adjustment_amount ?? 0, $payDiscSum),
            ));
            $expectedDue = Money::maxZero(Money::sub($net, $o->paid_amount ?? 0));

            $issues = [];
            if (Money::cmp(Money::abs(Money::sub($sub, $linesSum)), '0.01') > 0) {
                $issues[] = "sub_total({$sub}) != lines({$linesSum})";
            }
            if (Money::cmp(Money::abs(Money::sub($o->paid_amount ?? 0, $paySum)), '0.01') > 0) {
                $issues[] = "paid({$o->paid_amount}) != payments_sum({$paySum})";
            }
            if (Money::cmp(Money::abs(Money::sub($o->due_amount ?? 0, $expectedDue)), '0.01') > 0) {
                $issues[] = "due({$o->due_amount}) != expected_due({$expectedDue})";
            }

            $retAdj = Money::round($o->return_adjustment_amount ?? 0);
            $retDueSum = Money::sum($o->productReturns->pluck('due_amount'));
            if (Money::cmp(Money::abs(Money::sub($retAdj, $retDueSum)), '0.01') > 0) {
                $issues[] = "return_adjustment_amount({$retAdj}) != product_returns_due_sum({$retDueSum})";
            }

            $detailsReturnQty = (int) $o->details->sum(fn ($d) => (int) ($d->return_quantity ?? 0));
            $tableReturnQty = (int) $o->productReturns->sum(fn ($r) => (int) ($r->quantity ?? 0));
            if ($detailsReturnQty !== $tableReturnQty) {
                $issues[] = "details_return_qty({$detailsReturnQty}) != product_returns_qty({$tableReturnQty})";
            }

            $returnsByDetail = $o->productReturns->whereNotNull('order_detail_id')->groupBy('order_detail_id');
            foreach ($returnsByDetail as $detailId => $group) {
                $detail = $o->details->firstWhere('id', (int) $detailId);
                $dRetQty = (int) ($detail?->return_quantity ?? 0);
                $rQty = (int) $group->sum(fn ($r) => (int) ($r->quantity ?? 0));
                if ($detail && $dRetQty !== $rQty) {
                    $issues[] = "order_detail#{$detailId}.return_quantity({$dRetQty}) != product_returns_qty({$rQty})";
                }
            }

            if ($issues) {
                $discrepancies[] = ['id' => $o->id, 'order_no' => $o->order_no, 'issues' => $issues];
            }
        }

        return [
            'total' => $orders->count(),
            'reconciled' => $orders->count() - count($discrepancies),
            'discrepancies' => $discrepancies,
        ];
    }

    /**
     * @return array{total_products: int, negative_stock_count: int, total_units: int, cost_valuation: string}
     */
    public function reconcileStock(): array
    {
        $negCount = RetailProduct::whereRaw('CAST(COALESCE(quantity,0) AS SIGNED) < 0')->count();
        $totalUnits = (int) DB::table('products')->selectRaw('COALESCE(SUM(CAST(COALESCE(quantity,0) AS SIGNED)), 0) as s')->value('s');
        $costVal = Money::round(
            DB::table('products')
                ->whereRaw('CAST(COALESCE(quantity,0) AS SIGNED) > 0')
                ->selectRaw('COALESCE(SUM(CAST(COALESCE(quantity,0) AS DECIMAL(15,2)) * CAST(COALESCE(cost_price,0) AS DECIMAL(15,2))), 0) as v')
                ->value('v')
        );

        return [
            'total_products' => RetailProduct::count(),
            'negative_stock_count' => $negCount,
            'total_units' => $totalUnits,
            'cost_valuation' => $costVal,
        ];
    }

    /**
     * @return array{total_customers: int, total_receivable: string}
     */
    public function reconcileCustomers(): array
    {
        $prev = DB::table('customers')->selectRaw('COALESCE(SUM(CAST(COALESCE(previous_due_amount,0) AS DECIMAL(15,2))),0) as s')->value('s');
        $orders = DB::table('orders')->selectRaw('COALESCE(SUM(CAST(COALESCE(due_amount,0) AS DECIMAL(15,2))),0) as s')->value('s');

        return [
            'total_customers' => RetailCustomer::count(),
            'total_receivable' => Money::add($prev, $orders),
        ];
    }

    /**
     * @return array{total_suppliers: int, total_payable: string}
     */
    public function reconcileSuppliers(): array
    {
        $prev = DB::table('suppliers')->selectRaw('COALESCE(SUM(CAST(COALESCE(purchase_payable_amount,0) AS DECIMAL(15,2))),0) as s')->value('s');
        $purchases = DB::table('purchases')->selectRaw('COALESCE(SUM(CAST(COALESCE(due_amount,0) AS DECIMAL(15,2))),0) as s')->value('s');

        return [
            'total_suppliers' => RetailSupplier::count(),
            'total_payable' => Money::add($prev, $purchases),
        ];
    }

    /**
     * Detect orphan order_details (missing product or order) and orphan purchase_payment_details (missing purchase).
     *
     * @return array{clean: bool, orphan_order_details_count: int, orphan_order_detail_ids: list<int>, orphan_purchase_payments_count: int, orphan_purchase_payment_ids: list<int>}
     */
    public function reconcileOrphans(): array
    {
        $orphanOrderDetailIds = DB::table('order_details')
            ->leftJoin('products', 'products.id', '=', 'order_details.product_id')
            ->leftJoin('orders', 'orders.id', '=', 'order_details.order_id')
            ->where(fn ($q) => $q->whereNull('products.id')->orWhereNull('orders.id'))
            ->pluck('order_details.id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $orphanPurchasePaymentIds = DB::table('purchase_payment_details')
            ->leftJoin('purchases', 'purchases.id', '=', 'purchase_payment_details.purchases_id')
            ->whereNull('purchases.id')
            ->pluck('purchase_payment_details.id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return [
            'clean' => count($orphanOrderDetailIds) === 0 && count($orphanPurchasePaymentIds) === 0,
            'orphan_order_details_count' => count($orphanOrderDetailIds),
            'orphan_order_detail_ids' => $orphanOrderDetailIds,
            'orphan_purchase_payments_count' => count($orphanPurchasePaymentIds),
            'orphan_purchase_payment_ids' => $orphanPurchasePaymentIds,
        ];
    }

    /**
     * Verifies Daily Ledger and Daily Receipt & Payment produce identical Opening + Inflow - Outflow = Closing,
     * and checks continuous roll-forward (Day N Closing === Day N+1 Opening) from the earliest dynamic transaction date.
     *
     * @return array{balanced: bool, roll_forward_continuous: bool, start_date: string, end_date: string, ledger_closing: string, receipt_payment_closing: string}
     */
    public function reconcileDailyLedgerBalance(): array
    {
        $today = Carbon::today()->toDateString();
        [$earliest, $latest] = $this->transactionDateBounds();
        $start = $earliest ?? $today;
        $end = $latest && $latest > $today ? $latest : $today;
        if ($start > $end) {
            $end = $start;
        }

        $ledger = $this->reportService->dailyLedger($start, $end);
        $rp = $this->reportService->dailyReceiptPayment($start, $end);

        // Check Day N Closing === Day N+1 Opening at dynamic boundary dates where Day N+1 has no manual anchor override
        $rollForwardContinuous = true;
        $probeDates = array_values(array_unique(array_filter([$start, $end])));
        foreach ($probeDates as $probe) {
            $nextDay = Carbon::parse($probe)->addDay()->toDateString();
            if (RetailOpeningBalance::where('date', $nextDay)->exists()) {
                continue;
            }
            $dayClosing = $this->reportService->dailyLedger($probe, $probe)['closing_balance'];
            $nextDayOpening = $this->reportService->openingBalanceForDate($nextDay);
            if (Money::cmp($dayClosing, $nextDayOpening) !== 0) {
                $rollForwardContinuous = false;
                break;
            }
        }

        return [
            'balanced' => Money::cmp($ledger['closing_balance'], $rp['closing_balance']) === 0,
            'roll_forward_continuous' => $rollForwardContinuous,
            'start_date' => $start,
            'end_date' => $end,
            'ledger_closing' => $ledger['closing_balance'],
            'receipt_payment_closing' => $rp['closing_balance'],
        ];
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function transactionDateBounds(): array
    {
        $sources = [
            ['order_payment_details', 'due_collection_date'],
            ['customer_payment_details', 'due_collection_date'],
            ['purchase_payment_details', 'purchase_due_collection_date'],
            ['supplier_due_collections', 'due_collection_date'],
            ['expenses', 'date'],
            ['opening_balances', 'date'],
        ];

        $minDate = null;
        $maxDate = null;
        foreach ($sources as [$table, $col]) {
            $sql = DateFilter::dateSql($col);
            $row = DB::table($table)
                ->selectRaw("MIN({$sql}) as min_d, MAX({$sql}) as max_d")
                ->first();
            $dMin = DateFilter::parseDateString($row?->min_d);
            $dMax = DateFilter::parseDateString($row?->max_d);
            if ($dMin !== null && ($minDate === null || $dMin < $minDate)) {
                $minDate = $dMin;
            }
            if ($dMax !== null && ($maxDate === null || $dMax > $maxDate)) {
                $maxDate = $dMax;
            }
        }

        return [$minDate, $maxDate];
    }
}
