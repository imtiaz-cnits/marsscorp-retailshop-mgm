<?php

namespace Tests\Feature\Financial;

use App\Livewire\Battery\Finance\BatteryOpeningBalanceList;
use App\Livewire\Battery\Report\BatterySalesReport;
use App\Livewire\Battery\Supplier\BatterySupplierDueList;
use App\Livewire\Retail\Finance\RetailOpeningBalanceList;
use App\Livewire\Retail\Report\RetailSalesReport;
use App\Livewire\Retail\Supplier\RetailSupplierDueList;
use App\Models\Battery\BatteryBrand;
use App\Models\Battery\BatteryCategory;
use App\Models\Battery\BatteryCustomer;
use App\Models\Battery\BatteryExpense;
use App\Models\Battery\BatteryExpenseType;
use App\Models\Battery\BatteryOpeningBalance;
use App\Models\Battery\BatteryOrder;
use App\Models\Battery\BatteryOrderDetail;
use App\Models\Battery\BatteryOrderPaymentDetail;
use App\Models\Battery\BatteryProduct;
use App\Models\Battery\BatteryProductReturn;
use App\Models\Battery\BatteryPurchase;
use App\Models\Battery\BatteryPurchasePaymentDetail;
use App\Models\Battery\BatterySupplier;
use App\Models\Battery\BatteryUnit;
use App\Models\Retail\RetailBrand;
use App\Models\Retail\RetailCategory;
use App\Models\Retail\RetailCustomer;
use App\Models\Retail\RetailCustomerPaymentDetail;
use App\Models\Retail\RetailExpense;
use App\Models\Retail\RetailExpenseType;
use App\Models\Retail\RetailOpeningBalance;
use App\Models\Retail\RetailOrder;
use App\Models\Retail\RetailOrderDetail;
use App\Models\Retail\RetailOrderPaymentDetail;
use App\Models\Retail\RetailProduct;
use App\Models\Retail\RetailProductReturn;
use App\Models\Retail\RetailPurchase;
use App\Models\Retail\RetailPurchasePaymentDetail;
use App\Models\Retail\RetailSupplier;
use App\Models\Retail\RetailSupplierDueCollection;
use App\Models\Retail\RetailUnit;
use App\Models\Shared\User;
use App\Services\Battery\BatteryDueCollectionService;
use App\Services\Battery\BatteryPurchaseService;
use App\Services\Battery\BatteryReportService;
use App\Services\Battery\BatteryReturnService;
use App\Services\Battery\BatterySalesService;
use App\Services\Battery\FinancialReconciliationService as BatteryReconciliationService;
use App\Services\Retail\FinancialReconciliationService as RetailReconciliationService;
use App\Services\Retail\RetailDueCollectionService;
use App\Services\Retail\RetailPurchaseService;
use App\Services\Retail\RetailReportService;
use App\Services\Retail\RetailReturnService;
use App\Services\Retail\RetailSalesService;
use App\Support\DateFilter;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class Batch2FinancialAccuracyTest extends TestCase
{
    use DatabaseTransactions;

    private function seedRetailFixture(string $suffix = 'B2R'): array
    {
        $brand = RetailBrand::create(['name' => "Brand {$suffix}", 'status' => 'active', 'user_id' => 1]);
        $category = RetailCategory::create(['category_name' => "Cat {$suffix}", 'status' => 'active', 'user_id' => 1]);
        $unit = RetailUnit::first() ?? RetailUnit::create(['unit_name' => 'Pcs', 'status' => 'active', 'user_id' => 1]);

        $product = RetailProduct::create([
            'product_name' => "Product {$suffix}",
            'quantity' => '20',
            'cost_price' => '300.00',
            'sell_price' => '500.00',
            'status' => 'Available',
            'product_code' => ["CODE-{$suffix}-".uniqid()],
            'brand_id' => $brand->id,
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'user_id' => 1,
        ]);

        $supplier = RetailSupplier::create([
            'supplier_id' => "SUP-{$suffix}-".uniqid(),
            'name' => "Supplier {$suffix}",
            'company' => 'Co',
            'mobile' => '01711111111',
            'address' => 'Dhaka',
            'purchase_payable_amount' => '0.00',
            'status' => 'Active',
            'user_id' => 1,
        ]);

        $customer = RetailCustomer::create([
            'customer_id' => "CUS-{$suffix}-".uniqid(),
            'customer_name' => "Customer {$suffix}",
            'mobile' => '01722222222',
            'previous_due_amount' => '0.00',
            'user_id' => 1,
        ]);

        return compact('product', 'supplier', 'customer');
    }

    private function seedBatteryFixture(string $suffix = 'B2B'): array
    {
        $brand = BatteryBrand::create(['name' => "BatBrand {$suffix}", 'user_id' => 1]);
        $category = BatteryCategory::create(['name' => "BatCat {$suffix}", 'user_id' => 1]);
        $unit = BatteryUnit::first() ?? BatteryUnit::create(['unit_name' => 'Pcs', 'user_id' => 1]);

        $product = BatteryProduct::create([
            'product_name' => "BatProd {$suffix}",
            'quantity' => '20',
            'cost_price' => '300.00',
            'sell_price' => '500.00',
            'status' => 'Available',
            'product_code' => ["BCODE-{$suffix}-".uniqid()],
            'brand_id' => $brand->id,
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'user_id' => 1,
        ]);

        $supplier = BatterySupplier::create([
            'supplier_id' => "BSUP-{$suffix}-".uniqid(),
            'name' => "BatSupplier {$suffix}",
            'company' => 'BatCo',
            'mobile' => '01811111111',
            'address' => 'Dhaka',
            'purchase_payable_amount' => '0.00',
            'user_id' => 1,
        ]);

        $customer = BatteryCustomer::create([
            'customer_id' => "BCUS-{$suffix}-".uniqid(),
            'customer_name' => "BatCustomer {$suffix}",
            'mobile' => '01822222222',
            'previous_due_amount' => '0.00',
            'user_id' => 1,
        ]);

        return compact('product', 'supplier', 'customer');
    }

    /**
     * NEW-07 (a): 100% return of a discounted invoice produces 0.00 gross profit (NOT -200.00)
     * across all 4 report methods in BOTH Retail and Battery.
     */
    public function test_full_return_of_discounted_invoice_yields_zero_profit_across_all_four_reports(): void
    {
        $date = '2028-05-10';

        // --- RETAIL ---
        $rfx = $this->seedRetailFixture('FULLRET-R');
        $rSales = app(RetailSalesService::class);
        $rReturns = app(RetailReturnService::class);
        $rReports = app(RetailReportService::class);

        $rOrder = $rSales->createOrder([
            'customer_id' => $rfx['customer']->id,
            'invoice_date' => $date,
            'discount_type' => 'fixed',
            'discount_amount' => '200.00',
            'paid_amount' => '0.00',
            'items' => [
                ['product_id' => $rfx['product']->id, 'quantity' => 2, 'selling_price' => '500.00'],
            ],
        ], 1);

        $rReturns->createSalesReturn($rOrder->id, [
            ['order_detail_id' => $rOrder->details->first()->id, 'quantity' => 2],
        ], $date, 1);

        $rDash = $rReports->dashboardMetrics('date_wise', $date, $date, true);
        $rSalesRep = $rReports->salesReport($date, $date);
        $rIncExp = $rReports->incomeExpenseSummary($date, $date);

        $this->assertSame('0.00', $rDash['banner']['discount_amount']);
        $this->assertSame('0.00', $rDash['banner']['gross_profit']);
        $this->assertSame('0.00', $rDash['banner']['net_profit']);
        $this->assertSame([0.0], $rDash['trend']['profit']);
        $this->assertSame('0.00', $rSalesRep['totals']['discount_amount']);
        $this->assertSame('0.00', $rSalesRep['totals']['profit']);
        $this->assertSame('0.00', $rIncExp['totals']['discount']);
        $this->assertSame('0.00', $rIncExp['totals']['net_profit']);

        // --- BATTERY ---
        $bfx = $this->seedBatteryFixture('FULLRET-B');
        $bSales = app(BatterySalesService::class);
        $bReturns = app(BatteryReturnService::class);
        $bReports = app(BatteryReportService::class);

        $bOrder = $bSales->createOrder([
            'customer_id' => $bfx['customer']->id,
            'invoice_date' => $date,
            'discount_type' => 'fixed',
            'discount_amount' => '200.00',
            'paid_amount' => '0.00',
            'items' => [
                ['product_id' => $bfx['product']->id, 'quantity' => 2, 'selling_price' => '500.00'],
            ],
        ], 1);

        $bReturns->createSalesReturn($bOrder->id, [
            ['order_detail_id' => $bOrder->details->first()->id, 'quantity' => 2],
        ], $date, 1);

        $bDash = $bReports->dashboardMetrics('date_wise', $date, $date, true);
        $bSalesRep = $bReports->salesReport($date, $date);
        $bIncExp = $bReports->incomeExpenseSummary($date, $date);

        $this->assertSame('0.00', $bDash['banner']['discount_amount']);
        $this->assertSame('0.00', $bDash['banner']['gross_profit']);
        $this->assertSame('0.00', $bDash['banner']['net_profit']);
        $this->assertSame([0.0], $bDash['trend']['profit']);
        $this->assertSame('0.00', $bSalesRep['totals']['discount_amount']);
        $this->assertSame('0.00', $bSalesRep['totals']['profit']);
        $this->assertSame('0.00', $bIncExp['totals']['discount']);
        $this->assertSame('0.00', $bIncExp['totals']['net_profit']);
    }

    /**
     * NEW-07 (b): Partial return proportional discount reversal (matching live Order #160:
     * post-return margin 555.00, invoice discount 20.00, return discount 7.79 => 542.79, NOT 535.00)
     * across all 4 report methods in Retail & Battery.
     */
    public function test_partial_return_proportional_discount_reversal_matches_order_160_across_all_four_reports(): void
    {
        $date = '2028-05-11';

        // --- RETAIL ---
        $rfx = $this->seedRetailFixture('PARTIAL-R');
        $rOrder = RetailOrder::create([
            'order_no' => '#InvTEST160R',
            'customer_id' => $rfx['customer']->id,
            'invoice_date' => $date,
            'sub_total' => '2000.00',
            'discount_amount' => '20.00',
            'discount_type' => 'fixed',
            'delivery_charge' => '0.00',
            'return_adjustment_amount' => '992.21',
            'paid_amount' => '0.00',
            'due_amount' => '987.79',
            'user_id' => 1,
        ]);
        $rDetail = RetailOrderDetail::create([
            'order_id' => $rOrder->id,
            'product_id' => $rfx['product']->id,
            'quantity' => '2',
            'return_quantity' => 1,
            'price' => '445.00',
            'selling_price' => '1000.00',
            'user_id' => 1,
        ]);
        RetailProductReturn::create([
            'return_number' => '#RETTEST160R',
            'order_id' => $rOrder->id,
            'order_detail_id' => $rDetail->id,
            'product_id' => $rfx['product']->id,
            'customer_id' => $rfx['customer']->id,
            'quantity' => 1,
            'unit_price' => '1000.00',
            'amount' => '1000.00',
            'discount_amount' => '7.79',
            'due_amount' => '992.21',
            'date' => $date,
            'user_id' => 1,
        ]);

        $rReports = app(RetailReportService::class);
        $rDash = $rReports->dashboardMetrics('date_wise', $date, $date, true);
        $rSalesRep = $rReports->salesReport($date, $date);
        $rIncExp = $rReports->incomeExpenseSummary($date, $date);

        $this->assertSame('12.21', $rDash['banner']['discount_amount']);
        $this->assertSame('542.79', $rDash['banner']['gross_profit']);
        $this->assertSame('542.79', $rDash['banner']['net_profit']);
        $this->assertSame([542.79], $rDash['trend']['profit']);
        $this->assertSame('12.21', $rSalesRep['totals']['discount_amount']);
        $this->assertSame('542.79', $rSalesRep['totals']['profit']);
        $this->assertSame('12.21', $rIncExp['totals']['discount']);
        $this->assertSame('542.79', $rIncExp['totals']['net_profit']);

        // --- BATTERY ---
        $bfx = $this->seedBatteryFixture('PARTIAL-B');
        $bOrder = BatteryOrder::create([
            'order_no' => '#BATTEST160',
            'customer_id' => $bfx['customer']->id,
            'invoice_date' => $date,
            'sub_total' => '2000.00',
            'discount_amount' => '20.00',
            'discount_type' => 'fixed',
            'delivery_charge' => '0.00',
            'return_adjustment_amount' => '992.21',
            'paid_amount' => '0.00',
            'due_amount' => '987.79',
            'user_id' => 1,
        ]);
        $bDetail = BatteryOrderDetail::create([
            'order_id' => $bOrder->id,
            'product_id' => $bfx['product']->id,
            'quantity' => '2',
            'return_quantity' => 1,
            'price' => '445.00',
            'selling_price' => '1000.00',
            'user_id' => 1,
        ]);
        BatteryProductReturn::create([
            'return_number' => '#BRETTEST160',
            'order_id' => $bOrder->id,
            'order_detail_id' => $bDetail->id,
            'product_id' => $bfx['product']->id,
            'customer_id' => $bfx['customer']->id,
            'quantity' => 1,
            'unit_price' => '1000.00',
            'amount' => '1000.00',
            'discount_amount' => '7.79',
            'due_amount' => '992.21',
            'date' => $date,
            'user_id' => 1,
        ]);

        $bReports = app(BatteryReportService::class);
        $bDash = $bReports->dashboardMetrics('date_wise', $date, $date, true);
        $bSalesRep = $bReports->salesReport($date, $date);
        $bIncExp = $bReports->incomeExpenseSummary($date, $date);

        $this->assertSame('12.21', $bDash['banner']['discount_amount']);
        $this->assertSame('542.79', $bDash['banner']['gross_profit']);
        $this->assertSame('542.79', $bDash['banner']['net_profit']);
        $this->assertSame([542.79], $bDash['trend']['profit']);
        $this->assertSame('12.21', $bSalesRep['totals']['discount_amount']);
        $this->assertSame('542.79', $bSalesRep['totals']['profit']);
        $this->assertSame('12.21', $bIncExp['totals']['discount']);
        $this->assertSame('542.79', $bIncExp['totals']['net_profit']);
    }

    /**
     * NEW-08: Due-collection discounts in order_payment_details.discount_amount are deducted from
     * gross/net profit and included in effective discount across all 4 report methods in Retail & Battery.
     */
    public function test_due_collection_discounts_are_deducted_across_all_four_reports(): void
    {
        $date = '2028-05-12';

        // --- RETAIL ---
        $rfx = $this->seedRetailFixture('COLDSC-R');
        $rSales = app(RetailSalesService::class);
        $rDue = app(RetailDueCollectionService::class);
        $rReports = app(RetailReportService::class);

        // 2 * 500 = 1000, cost 2 * 300 = 600 (margin 400), inv disc 20 -> payable 980, paid 500, due 480
        $rSales->createOrder([
            'customer_id' => $rfx['customer']->id,
            'invoice_date' => $date,
            'discount_type' => 'fixed',
            'discount_amount' => '20.00',
            'paid_amount' => '500.00',
            'items' => [
                ['product_id' => $rfx['product']->id, 'quantity' => 2, 'selling_price' => '500.00'],
            ],
        ], 1);

        // Due collection discount of 50.00 -> total effective discount = 70.00 -> gross profit = 330.00
        $rDue->collectCustomerDue($rfx['customer']->id, [
            'paid_amount' => '430.00',
            'discount_amount' => '50.00',
            'date' => '2028-05-13',
            'collection_type' => 'invoice',
        ], 1);

        $rDash = $rReports->dashboardMetrics('date_wise', $date, $date, true);
        $rSalesRep = $rReports->salesReport($date, $date);
        $rIncExp = $rReports->incomeExpenseSummary($date, $date);

        $this->assertSame('70.00', $rDash['banner']['discount_amount']);
        $this->assertSame('330.00', $rDash['banner']['gross_profit']);
        $this->assertSame('330.00', $rDash['banner']['net_profit']);
        $this->assertSame([330.0], $rDash['trend']['profit']);
        $this->assertSame('70.00', $rSalesRep['totals']['discount_amount']);
        $this->assertSame('330.00', $rSalesRep['totals']['profit']);
        $this->assertSame('70.00', $rIncExp['totals']['discount']);
        $this->assertSame('330.00', $rIncExp['totals']['net_profit']);

        // --- BATTERY ---
        $bfx = $this->seedBatteryFixture('COLDSC-B');
        $bSales = app(BatterySalesService::class);
        $bDue = app(BatteryDueCollectionService::class);
        $bReports = app(BatteryReportService::class);

        $bSales->createOrder([
            'customer_id' => $bfx['customer']->id,
            'invoice_date' => $date,
            'discount_type' => 'fixed',
            'discount_amount' => '20.00',
            'paid_amount' => '500.00',
            'items' => [
                ['product_id' => $bfx['product']->id, 'quantity' => 2, 'selling_price' => '500.00'],
            ],
        ], 1);

        $bDue->collectCustomerDue($bfx['customer']->id, [
            'paid_amount' => '430.00',
            'discount_amount' => '50.00',
            'date' => '2028-05-13',
            'collection_type' => 'invoice',
        ], 1);

        $bDash = $bReports->dashboardMetrics('date_wise', $date, $date, true);
        $bSalesRep = $bReports->salesReport($date, $date);
        $bIncExp = $bReports->incomeExpenseSummary($date, $date);

        $this->assertSame('70.00', $bDash['banner']['discount_amount']);
        $this->assertSame('330.00', $bDash['banner']['gross_profit']);
        $this->assertSame('330.00', $bDash['banner']['net_profit']);
        $this->assertSame([330.0], $bDash['trend']['profit']);
        $this->assertSame('70.00', $bSalesRep['totals']['discount_amount']);
        $this->assertSame('330.00', $bSalesRep['totals']['profit']);
        $this->assertSame('70.00', $bIncExp['totals']['discount']);
        $this->assertSame('330.00', $bIncExp['totals']['net_profit']);
    }

    /**
     * NEW-09: When zero opening_balances anchor rows exist, openingBalanceForDate() rolls forward
     * cumulative prior net cash flow so Day N Closing === Day N+1 Opening.
     * Also verifies saving a duplicate same-date/same-user anchor via Livewire never throws SQL 1062.
     */
    public function test_zero_anchor_opening_balance_rolls_forward_and_duplicate_save_avoids_sql_1062(): void
    {
        // Clear anchors inside transaction so we prove genuine zero-anchor roll-forward
        RetailOpeningBalance::query()->delete();
        BatteryOpeningBalance::query()->delete();

        $day1 = '2028-06-01';
        $day2 = '2028-06-02';
        $day3 = '2028-06-03';

        // --- RETAIL zero-anchor continuity ---
        $rfx = $this->seedRetailFixture('ROLL-R');
        $rSales = app(RetailSalesService::class);
        $rReports = app(RetailReportService::class);
        $rExpType = RetailExpenseType::first() ?? RetailExpenseType::create(['type_name' => 'Ops', 'status' => 'Active', 'user_id' => 1]);

        $priorBaseRetail = $rReports->openingBalanceForDate($day1);

        $rSales->createOrder([
            'customer_id' => $rfx['customer']->id,
            'invoice_date' => $day1,
            'paid_amount' => '1000.00',
            'items' => [['product_id' => $rfx['product']->id, 'quantity' => 2, 'selling_price' => '500.00']],
        ], 1);
        RetailExpense::create(['expense_type_id' => $rExpType->id, 'expense_amount' => '250.00', 'date' => $day1, 'user_id' => 1]);

        $rDay1Ledger = $rReports->dailyLedger($day1, $day1);
        $rDay2Opening = $rReports->openingBalanceForDate($day2);
        $this->assertSame(Money::add($priorBaseRetail, '750.00'), $rDay1Ledger['closing_balance']);
        $this->assertSame($rDay1Ledger['closing_balance'], $rDay2Opening);

        $rSales->createOrder([
            'customer_id' => $rfx['customer']->id,
            'invoice_date' => $day2,
            'paid_amount' => '400.00',
            'items' => [['product_id' => $rfx['product']->id, 'quantity' => 1, 'selling_price' => '500.00']],
        ], 1);
        RetailExpense::create(['expense_type_id' => $rExpType->id, 'expense_amount' => '100.00', 'date' => $day2, 'user_id' => 1]);

        $rDay2Ledger = $rReports->dailyLedger($day2, $day2);
        $rDay3Opening = $rReports->openingBalanceForDate($day3);
        $this->assertSame(Money::add($rDay1Ledger['closing_balance'], '300.00'), $rDay2Ledger['closing_balance']);
        $this->assertSame($rDay2Ledger['closing_balance'], $rDay3Opening);

        // --- BATTERY zero-anchor continuity ---
        $bfx = $this->seedBatteryFixture('ROLL-B');
        $bSales = app(BatterySalesService::class);
        $bReports = app(BatteryReportService::class);
        $bExpType = BatteryExpenseType::first() ?? BatteryExpenseType::create(['type_name' => 'BatOps', 'user_id' => 1]);

        $priorBaseBattery = $bReports->openingBalanceForDate($day1);

        $bSales->createOrder([
            'customer_id' => $bfx['customer']->id,
            'invoice_date' => $day1,
            'paid_amount' => '1000.00',
            'items' => [['product_id' => $bfx['product']->id, 'quantity' => 2, 'selling_price' => '500.00']],
        ], 1);
        BatteryExpense::create(['expense_type_id' => $bExpType->id, 'expense_amount' => '250.00', 'date' => $day1, 'user_id' => 1]);

        $bDay1Ledger = $bReports->dailyLedger($day1, $day1);
        $bDay2Opening = $bReports->openingBalanceForDate($day2);
        $this->assertSame(Money::add($priorBaseBattery, '750.00'), $bDay1Ledger['closing_balance']);
        $this->assertSame($bDay1Ledger['closing_balance'], $bDay2Opening);

        // --- Duplicate same-date/same-user anchor save must NOT throw SQL 1062 ---
        $admin = User::where('email', 'admin@gmail.com')->firstOrFail();
        $anchorDate = '2028-06-05';

        Livewire::actingAs($admin)
            ->test(RetailOpeningBalanceList::class)
            ->set('date', $anchorDate)
            ->set('amount', '1500.00')
            ->set('note', 'First anchor')
            ->call('save')
            ->assertHasNoErrors();

        Livewire::actingAs($admin)
            ->test(RetailOpeningBalanceList::class)
            ->set('date', $anchorDate)
            ->set('amount', '2200.00')
            ->set('note', 'Updated same-day anchor')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(1, RetailOpeningBalance::where('date', $anchorDate)->where('user_id', $admin->id)->count());
        $this->assertSame('2200.00', Money::round(RetailOpeningBalance::where('date', $anchorDate)->where('user_id', $admin->id)->value('amount')));

        Livewire::actingAs($admin)
            ->test(BatteryOpeningBalanceList::class)
            ->set('date', $anchorDate)
            ->set('amount', '3100.00')
            ->call('save')
            ->assertHasNoErrors();

        Livewire::actingAs($admin)
            ->test(BatteryOpeningBalanceList::class)
            ->set('date', $anchorDate)
            ->set('amount', '3500.00')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(1, BatteryOpeningBalance::where('date', $anchorDate)->where('user_id', $admin->id)->count());
        $this->assertSame('3500.00', Money::round(BatteryOpeningBalance::where('date', $anchorDate)->where('user_id', $admin->id)->value('amount')));
    }

    /**
     * NEW-10: dailyReceiptPayment() matches dailyLedger() even when:
     * (1) two distinct suppliers share the exact same name,
     * (2) a supplier or expense_type parent is missing (LEFT JOIN fallback),
     * (3) an orphan purchase_payment_details row exists (excluded consistently everywhere).
     */
    public function test_daily_receipt_payment_matches_daily_ledger_with_missing_parents_duplicate_suppliers_and_orphans(): void
    {
        $date = '2028-06-10';
        RetailOpeningBalance::create(['date' => $date, 'amount' => '5000.00', 'note' => 'RP Parity', 'user_id' => 1]);
        BatteryOpeningBalance::create(['date' => $date, 'amount' => '5000.00', 'note' => 'BRP Parity', 'user_id' => 1]);

        $rfx = $this->seedRetailFixture('RP-R');
        $rPurchases = app(RetailPurchaseService::class);
        $rReports = app(RetailReportService::class);

        $dupSuppA = RetailSupplier::create([
            'supplier_id' => 'DUP-R-A-'.uniqid(),
            'name' => 'Duplicate Traders',
            'company' => 'A',
            'mobile' => '01733330001',
            'address' => 'Dhaka',
            'purchase_payable_amount' => '0.00',
            'status' => 'Active',
            'user_id' => 1,
        ]);
        $dupSuppB = RetailSupplier::create([
            'supplier_id' => 'DUP-R-B-'.uniqid(),
            'name' => 'Duplicate Traders',
            'company' => 'B',
            'mobile' => '01733330002',
            'address' => 'Dhaka',
            'purchase_payable_amount' => '0.00',
            'status' => 'Active',
            'user_id' => 1,
        ]);

        $rPurchases->create([
            'supplier_id' => $dupSuppA->id,
            'date' => $date,
            'paid_amount' => '300.00',
            'items' => [['product_id' => $rfx['product']->id, 'quantity' => 2, 'cost_price' => '200.00']],
        ], 1);
        $rPurchases->create([
            'supplier_id' => $dupSuppB->id,
            'date' => $date,
            'paid_amount' => '450.00',
            'items' => [['product_id' => $rfx['product']->id, 'quantity' => 3, 'cost_price' => '200.00']],
        ], 1);

        // Insert missing expense_type expense (120.00) + missing supplier previous payment (80.00) + orphan purchase payment (999.00)
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            DB::table('expenses')->insert([
                'expense_type_id' => 999999,
                'expense_amount' => '120.00',
                'expense_details' => 'Orphan type expense',
                'date' => $date,
                'user_id' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('supplier_due_collections')->insert([
                'supplier_id' => 999999,
                'paid_amount' => '80.00',
                'discount_amount' => '0.00',
                'purchase_payable_amount' => '80.00',
                'due_amount' => '0.00',
                'due_collection_date' => $date,
                'payment_method' => 'Cash',
                'payment_status' => 'Paid',
                'user_id' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('purchase_payment_details')->insert([
                'purchases_id' => 99999999,
                'paid_amount' => '999.00',
                'discount_amount' => '0.00',
                'payment_method' => 'Cash',
                'payment_status' => 'Paid',
                'purchase_due_collection_date' => $date,
                'user_id' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $rLedger = $rReports->dailyLedger($date, $date);
        $rRp = $rReports->dailyReceiptPayment($date, $date);

        // Expected outflows: 300 + 450 + 80 (missing supplier) + 120 (missing expense_type) = 950.00 (999.00 orphan EXCLUDED!)
        $this->assertSame('950.00', $rLedger['total_outflow']);
        $this->assertSame('950.00', $rRp['total_payments']);
        $this->assertSame('4050.00', $rLedger['closing_balance']);
        $this->assertSame('4050.00', $rRp['closing_balance']);
        // Both same-named suppliers MUST stay separate (disambiguated by ID, NOT merged!)
        $this->assertArrayHasKey("Duplicate Traders (#{$dupSuppA->id})", $rRp['supplier_payments']);
        $this->assertArrayHasKey("Duplicate Traders (#{$dupSuppB->id})", $rRp['supplier_payments']);
        $this->assertSame('300.00', $rRp['supplier_payments']["Duplicate Traders (#{$dupSuppA->id})"]);
        $this->assertSame('450.00', $rRp['supplier_payments']["Duplicate Traders (#{$dupSuppB->id})"]);
        $this->assertSame('80.00', $rRp['supplier_payments']['Unknown Supplier']);
        $this->assertSame('120.00', $rRp['expenses']['Uncategorized']);
        // Verify Day N Closing === Day N+1 Opening matches netCashFlowBetween parity
        $this->assertSame($rLedger['closing_balance'], $rReports->openingBalanceForDate('2028-06-11'));

        // --- BATTERY parity check ---
        $bfx = $this->seedBatteryFixture('RP-B');
        $bPurchases = app(BatteryPurchaseService::class);
        $bReports = app(BatteryReportService::class);

        $bDupA = BatterySupplier::create([
            'supplier_id' => 'BDUP-A-'.uniqid(),
            'name' => 'Battery Twin Supplier',
            'company' => 'A',
            'mobile' => '01833330001',
            'address' => 'Dhaka',
            'purchase_payable_amount' => '0.00',
            'user_id' => 1,
        ]);
        $bDupB = BatterySupplier::create([
            'supplier_id' => 'BDUP-B-'.uniqid(),
            'name' => 'Battery Twin Supplier',
            'company' => 'B',
            'mobile' => '01833330002',
            'address' => 'Dhaka',
            'purchase_payable_amount' => '0.00',
            'user_id' => 1,
        ]);

        $bPurchases->create([
            'supplier_id' => $bDupA->id,
            'date' => $date,
            'paid_amount' => '200.00',
            'items' => [['product_id' => $bfx['product']->id, 'quantity' => 1, 'cost_price' => '300.00']],
        ], 1);
        $bPurchases->create([
            'supplier_id' => $bDupB->id,
            'date' => $date,
            'paid_amount' => '350.00',
            'items' => [['product_id' => $bfx['product']->id, 'quantity' => 2, 'cost_price' => '300.00']],
        ], 1);

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            DB::table('battery_expenses')->insert([
                'expense_type_id' => 999999,
                'expense_amount' => '50.00',
                'expense_details' => 'Bat orphan type',
                'date' => $date,
                'user_id' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('battery_purchase_payment_details')->insert([
                'purchases_id' => 99999999,
                'paid_amount' => '777.00',
                'discount_amount' => '0.00',
                'payment_method' => 'Cash',
                'payment_status' => 'Paid',
                'purchase_due_collection_date' => $date,
                'user_id' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $bLedger = $bReports->dailyLedger($date, $date);
        $bRp = $bReports->dailyReceiptPayment($date, $date);

        $this->assertSame('600.00', $bLedger['total_outflow']);
        $this->assertSame('600.00', $bRp['total_payments']);
        $this->assertSame('4400.00', $bLedger['closing_balance']);
        $this->assertSame('4400.00', $bRp['closing_balance']);
        $this->assertArrayHasKey("Battery Twin Supplier (#{$bDupA->id})", $bRp['supplier_payments']);
        $this->assertArrayHasKey("Battery Twin Supplier (#{$bDupB->id})", $bRp['supplier_payments']);
        $this->assertSame('50.00', $bRp['expenses']['Uncategorized']);
        $this->assertSame($bLedger['closing_balance'], $bReports->openingBalanceForDate('2028-06-11'));
    }

    /**
     * NEW-11: Overpayments (paid + discount > targetDue) and zero-target due collections
     * throw InvalidArgumentException atomically and write 0 rows in Retail & Battery.
     */
    public function test_overpayments_and_zero_target_due_collections_throw_and_write_zero_rows(): void
    {
        $date = '2028-06-15';

        // --- RETAIL ---
        $rfx = $this->seedRetailFixture('OVP-R');
        $rSales = app(RetailSalesService::class);
        $rPurchases = app(RetailPurchaseService::class);
        $rDue = app(RetailDueCollectionService::class);

        // Customer has previous_due = 0.00, invoice due = 500.00
        $rOrder = $rSales->createOrder([
            'customer_id' => $rfx['customer']->id,
            'invoice_date' => $date,
            'paid_amount' => '0.00',
            'items' => [['product_id' => $rfx['product']->id, 'quantity' => 1, 'selling_price' => '500.00']],
        ], 1);

        $rCustPayCountBefore = RetailCustomerPaymentDetail::where('customer_id', $rfx['customer']->id)->count();
        $rOrdPayCountBefore = RetailOrderPaymentDetail::where('order_id', $rOrder->id)->count();

        // 1. Zero-target 'previous' collection throws & writes 0 rows
        try {
            $rDue->collectCustomerDue($rfx['customer']->id, [
                'paid_amount' => '100.00',
                'collection_type' => 'previous',
                'date' => $date,
            ], 1);
            $this->fail('Expected InvalidArgumentException on zero previous due.');
        } catch (InvalidArgumentException) {
            $this->assertSame($rCustPayCountBefore, RetailCustomerPaymentDetail::where('customer_id', $rfx['customer']->id)->count());
            $this->assertSame($rOrdPayCountBefore, RetailOrderPaymentDetail::where('order_id', $rOrder->id)->count());
        }

        // 2. Overpayment (paid 400 + discount 150 = 550 > 500) throws & writes 0 rows
        try {
            $rDue->collectCustomerDue($rfx['customer']->id, [
                'paid_amount' => '400.00',
                'discount_amount' => '150.00',
                'collection_type' => 'all',
                'date' => $date,
            ], 1);
            $this->fail('Expected InvalidArgumentException on customer overpayment.');
        } catch (InvalidArgumentException) {
            $this->assertSame('500.00', (string) $rOrder->fresh()->due_amount);
            $this->assertSame($rCustPayCountBefore, RetailCustomerPaymentDetail::where('customer_id', $rfx['customer']->id)->count());
            $this->assertSame($rOrdPayCountBefore, RetailOrderPaymentDetail::where('order_id', $rOrder->id)->count());
        }

        // Retail Supplier: previous_payable = 0.00, purchase due = 600.00
        $rPurchase = $rPurchases->create([
            'supplier_id' => $rfx['supplier']->id,
            'date' => $date,
            'paid_amount' => '0.00',
            'items' => [['product_id' => $rfx['product']->id, 'quantity' => 2, 'cost_price' => '300.00']],
        ], 1);
        $rSuppColBefore = RetailSupplierDueCollection::where('supplier_id', $rfx['supplier']->id)->count();
        $rPurPayBefore = RetailPurchasePaymentDetail::where('purchases_id', $rPurchase->id)->count();

        try {
            $rDue->paySupplierDue($rfx['supplier']->id, [
                'paid_amount' => '50.00',
                'collection_type' => 'previous',
                'date' => $date,
            ], 1);
            $this->fail('Expected InvalidArgumentException on zero supplier previous payable.');
        } catch (InvalidArgumentException) {
            $this->assertSame($rSuppColBefore, RetailSupplierDueCollection::where('supplier_id', $rfx['supplier']->id)->count());
        }

        try {
            $rDue->paySupplierDue($rfx['supplier']->id, [
                'paid_amount' => '500.00',
                'discount_amount' => '100.01',
                'collection_type' => 'purchase',
                'date' => $date,
            ], 1);
            $this->fail('Expected InvalidArgumentException on supplier overpayment.');
        } catch (InvalidArgumentException) {
            $this->assertSame('600.00', Money::round($rPurchase->fresh()->due_amount));
            $this->assertSame($rPurPayBefore, RetailPurchasePaymentDetail::where('purchases_id', $rPurchase->id)->count());
        }

        // Livewire SupplierDueList rejects zero-target previous payment with error toast & keeps modal open
        $admin = User::where('email', 'admin@gmail.com')->firstOrFail();
        Livewire::actingAs($admin)
            ->test(RetailSupplierDueList::class)
            ->call('openPay', $rfx['supplier']->id)
            ->set('collection_type', 'previous')
            ->set('paid_amount', '100.00')
            ->call('submitPay')
            ->assertSet('showPayModal', true)
            ->assertDispatched('toast', type: 'error');

        // --- BATTERY ---
        $bfx = $this->seedBatteryFixture('OVP-B');
        $bSales = app(BatterySalesService::class);
        $bPurchases = app(BatteryPurchaseService::class);
        $bDue = app(BatteryDueCollectionService::class);

        $bOrder = $bSales->createOrder([
            'customer_id' => $bfx['customer']->id,
            'invoice_date' => $date,
            'paid_amount' => '0.00',
            'items' => [['product_id' => $bfx['product']->id, 'quantity' => 1, 'selling_price' => '500.00']],
        ], 1);
        $bOrdPayBefore = BatteryOrderPaymentDetail::where('order_id', $bOrder->id)->count();

        try {
            $bDue->collectCustomerDue($bfx['customer']->id, [
                'paid_amount' => '100.00',
                'collection_type' => 'previous',
                'date' => $date,
            ], 1);
            $this->fail('Expected InvalidArgumentException on Battery zero previous due.');
        } catch (InvalidArgumentException) {
            $this->assertSame($bOrdPayBefore, BatteryOrderPaymentDetail::where('order_id', $bOrder->id)->count());
        }

        try {
            $bDue->collectCustomerDue($bfx['customer']->id, [
                'paid_amount' => '500.01',
                'collection_type' => 'all',
                'date' => $date,
            ], 1);
            $this->fail('Expected InvalidArgumentException on Battery customer overpayment.');
        } catch (InvalidArgumentException) {
            $this->assertSame('500.00', (string) $bOrder->fresh()->due_amount);
            $this->assertSame($bOrdPayBefore, BatteryOrderPaymentDetail::where('order_id', $bOrder->id)->count());
        }

        $bPurchase = $bPurchases->create([
            'supplier_id' => $bfx['supplier']->id,
            'date' => $date,
            'paid_amount' => '0.00',
            'items' => [['product_id' => $bfx['product']->id, 'quantity' => 2, 'cost_price' => '300.00']],
        ], 1);
        $bPurPayBefore = BatteryPurchasePaymentDetail::where('purchases_id', $bPurchase->id)->count();

        try {
            $bDue->paySupplierDue($bfx['supplier']->id, [
                'paid_amount' => '500.00',
                'discount_amount' => '100.01',
                'collection_type' => 'purchase',
                'date' => $date,
            ], 1);
            $this->fail('Expected InvalidArgumentException on Battery supplier overpayment.');
        } catch (InvalidArgumentException) {
            $this->assertSame('600.00', Money::round($bPurchase->fresh()->due_amount));
            $this->assertSame($bPurPayBefore, BatteryPurchasePaymentDetail::where('purchases_id', $bPurchase->id)->count());
        }

        Livewire::actingAs($admin)
            ->test(BatterySupplierDueList::class)
            ->call('openPay', $bfx['supplier']->id)
            ->set('collection_type', 'previous')
            ->set('paid_amount', '100.00')
            ->call('submitPay')
            ->assertSet('showPayModal', true)
            ->assertDispatched('toast', type: 'error');
    }

    /**
     * NEW-26: Asia/Dhaka timezone, strict DateFilter::parseDateString(), and Day-31 subMonthNoOverflow().
     */
    public function test_timezone_asia_dhaka_and_date_filter_strict_parsing_and_day_31_overflow_guard(): void
    {
        $this->assertSame('Asia/Dhaka', config('app.timezone'));

        // Impossible dates MUST return null (never silently roll into future months/years)
        $this->assertNull(DateFilter::parseDateString('10/25/2026'));
        $this->assertNull(DateFilter::parseDateString('2026-02-30'));
        $this->assertNull(DateFilter::parseDateString('31-02-2026'));
        $this->assertNull(DateFilter::parseDateString(''));
        $this->assertNull(DateFilter::parseDateString(null));

        // Valid DMY & YMD forms (including single-digit & slash forms) parse strictly
        $this->assertSame('2026-10-06', DateFilter::parseDateString('06-10-2026'));
        $this->assertSame('2026-10-06', DateFilter::parseDateString('6-10-2026'));
        $this->assertSame('2026-10-06', DateFilter::parseDateString('6/10/2026'));
        $this->assertSame('2026-09-15', DateFilter::parseDateString('2026/09/15'));
        $this->assertSame('2026-11-19', DateFilter::parseDateString('2026-11-19 23:45:00'));

        // Day-31 overflow test: on 2026-03-31, 'last_month' MUST resolve to 2026-02-01..2026-02-28
        Carbon::setTestNow(Carbon::create(2026, 3, 31, 12, 0, 0, 'Asia/Dhaka'));
        try {
            $range = DateFilter::resolveRange('last_month');
            $this->assertSame('2026-02-01', $range['start']);
            $this->assertSame('2026-02-28', $range['end']);

            $rolling = DateFilter::resolveRange('last_30_days');
            $this->assertSame('2026-03-02', $rolling['start']);
            $this->assertSame('2026-03-31', $rolling['end']);

            $admin = User::where('email', 'admin@gmail.com')->firstOrFail();
            Livewire::actingAs($admin)
                ->test(RetailSalesReport::class)
                ->set('quickFilter', 'last_month')
                ->assertSet('startDate', '2026-02-01')
                ->assertSet('endDate', '2026-02-28');

            Livewire::actingAs($admin)
                ->test(BatterySalesReport::class)
                ->set('quickFilter', 'last_month')
                ->assertSet('startDate', '2026-02-01')
                ->assertSet('endDate', '2026-02-28');
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * NEW-27: Fractional quantities in salesReport(), Money::abs() 0.01 tolerance, and hardened
     * FinancialReconciliationService checks (return_adjustment_amount, return_quantity,
     * purchase_payable_amount mismatch, orphans, and dynamic roll-forward).
     */
    public function test_reconciliation_detects_return_drift_payable_mismatch_orphans_and_two_poisha_drift(): void
    {
        $this->assertSame('0.02', Money::abs('-0.02'));
        $this->assertSame('0.02', Money::abs('0.02'));

        $date = '2028-07-01';

        // --- RETAIL ---
        $rfx = $this->seedRetailFixture('RECON-R');
        $rReports = app(RetailReportService::class);
        $rRecon = app(RetailReconciliationService::class);

        // 1. Fractional quantity (2.5 units @ 100 sell / 60 cost) MUST NOT truncate to 3
        $fracOrder = RetailOrder::create([
            'order_no' => '#InvFRAC-R',
            'customer_id' => $rfx['customer']->id,
            'invoice_date' => $date,
            'sub_total' => '250.00',
            'discount_amount' => '0.00',
            'delivery_charge' => '0.00',
            'return_adjustment_amount' => '0.00',
            'paid_amount' => '250.00',
            'due_amount' => '0.00',
            'user_id' => 1,
        ]);
        RetailOrderDetail::create([
            'order_id' => $fracOrder->id,
            'product_id' => $rfx['product']->id,
            'quantity' => '2.5',
            'return_quantity' => 0,
            'price' => '60.00',
            'selling_price' => '100.00',
            'user_id' => 1,
        ]);
        $rSalesRep = $rReports->salesReport($date, $date);
        $this->assertSame('250.00', $rSalesRep['totals']['selling_price']);
        $this->assertSame('150.00', $rSalesRep['totals']['total_cost']);
        $this->assertSame('100.00', $rSalesRep['totals']['profit']);

        // 2. Drifted Retail order: 0.02 due drift + drifted return_adjustment_amount + drifted return_quantity
        $driftOrder = RetailOrder::create([
            'order_no' => '#InvDRIFT-R',
            'customer_id' => $rfx['customer']->id,
            'invoice_date' => $date,
            'sub_total' => '100.00',
            'discount_amount' => '0.00',
            'delivery_charge' => '0.00',
            'return_adjustment_amount' => '25.00', // Drift: 0.00 in product_returns
            'paid_amount' => '0.00',
            'due_amount' => '75.02', // 0.02 drift from expected 75.00 (previously missed by 0.05 tolerance!)
            'user_id' => 1,
        ]);
        RetailOrderDetail::create([
            'order_id' => $driftOrder->id,
            'product_id' => $rfx['product']->id,
            'quantity' => '1',
            'return_quantity' => 1, // Drift: 0 in product_returns
            'price' => '60.00',
            'selling_price' => '100.00',
            'user_id' => 1,
        ]);

        // 3. Drifted Retail purchase: purchase_payable_amount != due_amount
        $driftPurchase = RetailPurchase::create([
            'purchase_id' => '#PurDRIFT-R',
            'supplier_id' => $rfx['supplier']->id,
            'date' => $date,
            'grand_subtotal' => '500.00',
            'discount_amount' => '0.00',
            'delivery_charge' => '0.00',
            'paid_amount' => '0.00',
            'due_amount' => '500.00',
            'purchase_payable_amount' => '350.00', // Drift!
            'user_id' => 1,
        ]);

        // 4. Orphan purchase_payment_details row
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $orphanPayId = DB::table('purchase_payment_details')->insertGetId([
                'purchases_id' => 88888888,
                'paid_amount' => '123.00',
                'discount_amount' => '0.00',
                'payment_method' => 'Cash',
                'payment_status' => 'Paid',
                'purchase_due_collection_date' => $date,
                'user_id' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $rResult = $rRecon->reconcile();

        $orderDisc = collect($rResult['orders']['discrepancies'])->firstWhere('id', $driftOrder->id);
        $this->assertNotNull($orderDisc, 'Expected RetailReconciliationService to flag drifted order.');
        $orderIssuesStr = implode(' | ', $orderDisc['issues']);
        $this->assertStringContainsString('due(75.02) != expected_due(75.00)', $orderIssuesStr);
        $this->assertStringContainsString('return_adjustment_amount(25.00) != product_returns_due_sum(0.00)', $orderIssuesStr);
        $this->assertStringContainsString('details_return_qty(1) != product_returns_qty(0)', $orderIssuesStr);

        $purDisc = collect($rResult['purchases']['discrepancies'])->firstWhere('id', $driftPurchase->id);
        $this->assertNotNull($purDisc, 'Expected RetailReconciliationService to flag drifted purchase.');
        $this->assertStringContainsString('purchase_payable_amount(350.00) != due_amount(500.00)', implode(' | ', $purDisc['issues']));

        $this->assertFalse($rResult['orphans']['clean']);
        $this->assertContains($orphanPayId, $rResult['orphans']['orphan_purchase_payment_ids']);
        $this->assertTrue($rResult['ledger_check']['balanced']);
        $this->assertTrue($rResult['ledger_check']['roll_forward_continuous']);

        // --- BATTERY ---
        $bfx = $this->seedBatteryFixture('RECON-B');
        $bRecon = app(BatteryReconciliationService::class);

        $bDriftOrder = BatteryOrder::create([
            'order_no' => '#BATDRIFT-1',
            'customer_id' => $bfx['customer']->id,
            'invoice_date' => $date,
            'sub_total' => '100.00',
            'discount_amount' => '0.00',
            'delivery_charge' => '0.00',
            'return_adjustment_amount' => '10.00',
            'paid_amount' => '0.00',
            'due_amount' => '90.02', // 0.02 drift!
            'user_id' => 1,
        ]);
        BatteryOrderDetail::create([
            'order_id' => $bDriftOrder->id,
            'product_id' => $bfx['product']->id,
            'quantity' => '1',
            'return_quantity' => 1,
            'price' => '60.00',
            'selling_price' => '100.00',
            'user_id' => 1,
        ]);

        $bDriftPurchase = BatteryPurchase::create([
            'purchase_id' => '#BPurDRIFT-1',
            'supplier_id' => $bfx['supplier']->id,
            'date' => $date,
            'grand_subtotal' => '400.00',
            'discount_amount' => '0.00',
            'delivery_charge' => '0.00',
            'paid_amount' => '0.00',
            'due_amount' => '400.00',
            'purchase_payable_amount' => '250.00',
            'user_id' => 1,
        ]);

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $bOrphanPayId = DB::table('battery_purchase_payment_details')->insertGetId([
                'purchases_id' => 88888888,
                'paid_amount' => '55.00',
                'discount_amount' => '0.00',
                'payment_method' => 'Cash',
                'payment_status' => 'Paid',
                'purchase_due_collection_date' => $date,
                'user_id' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $bResult = $bRecon->reconcile();

        $bOrdDisc = collect($bResult['orders']['discrepancies'])->firstWhere('id', $bDriftOrder->id);
        $this->assertNotNull($bOrdDisc, 'Expected BatteryReconciliationService to flag drifted order.');
        $bOrdIssuesStr = implode(' | ', $bOrdDisc['issues']);
        $this->assertStringContainsString('due(90.02) != expected_due(90.00)', $bOrdIssuesStr);
        $this->assertStringContainsString('return_adjustment_amount(10.00) != product_returns_due_sum(0.00)', $bOrdIssuesStr);
        $this->assertStringContainsString('details_return_qty(1) != product_returns_qty(0)', $bOrdIssuesStr);

        $bPurDisc = collect($bResult['purchases']['discrepancies'])->firstWhere('id', $bDriftPurchase->id);
        $this->assertNotNull($bPurDisc, 'Expected BatteryReconciliationService to flag drifted purchase.');
        $this->assertStringContainsString('purchase_payable_amount(250.00) != due_amount(400.00)', implode(' | ', $bPurDisc['issues']));

        $this->assertFalse($bResult['orphans']['clean']);
        $this->assertContains($bOrphanPayId, $bResult['orphans']['orphan_purchase_payment_ids']);
        $this->assertTrue($bResult['ledger_check']['balanced']);
        $this->assertTrue($bResult['ledger_check']['roll_forward_continuous']);
    }
}
