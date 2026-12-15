<?php

namespace Tests\Feature\Console;

use App\Livewire\Battery\Invoice\BatteryInvoiceList;
use App\Livewire\Retail\Invoice\RetailInvoiceList;
use App\Models\Battery\BatteryBrand;
use App\Models\Battery\BatteryCategory;
use App\Models\Battery\BatteryCustomer;
use App\Models\Battery\BatteryExpenseType;
use App\Models\Battery\BatteryOrder;
use App\Models\Battery\BatteryOrderDetail;
use App\Models\Battery\BatteryProduct;
use App\Models\Retail\RetailBrand;
use App\Models\Retail\RetailCategory;
use App\Models\Retail\RetailCustomer;
use App\Models\Retail\RetailExpenseType;
use App\Models\Retail\RetailOrder;
use App\Models\Retail\RetailOrderDetail;
use App\Models\Retail\RetailOrderPaymentDetail;
use App\Models\Retail\RetailProduct;
use App\Models\Retail\RetailProductReturn;
use App\Models\Retail\RetailPurchase;
use App\Models\Retail\RetailPurchaseOrderDetail;
use App\Models\Retail\RetailPurchasePaymentDetail;
use App\Models\Retail\RetailSupplier;
use App\Models\Shared\User;
use App\Models\Shared\UserActivityLog;
use App\Services\Retail\RetailReturnService;
use App\Services\Retail\RetailSalesService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class HealLegacyLiveDataCommandTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private RetailCustomer $customer;

    private RetailSupplier $supplier;

    private RetailProduct $product;

    private BatteryCustomer $batteryCustomer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Batch5 Admin',
            'email' => 'batch5-admin-'.uniqid().'@marss.test',
            'mobile' => '01799000501',
            'password' => Hash::make('Secret@12345'),
            'otp' => '0',
            'status' => 'approved',
            'role' => 'admin',
            'permissions' => null,
        ]);

        $brand = RetailBrand::create([
            'name' => 'B5 Brand '.uniqid(),
            'status' => 'active',
            'user_id' => $this->admin->id,
        ]);
        $cat = RetailCategory::create([
            'category_name' => 'B5 Cat '.uniqid(),
            'status' => 'active',
            'user_id' => $this->admin->id,
        ]);
        $this->product = RetailProduct::create([
            'product_name' => 'B5 Product '.uniqid(),
            'quantity' => '20',
            'cost_price' => '100.00',
            'sell_price' => '150.00',
            'status' => 'active',
            'product_code' => ['B5-'.uniqid()],
            'brand_id' => $brand->id,
            'category_id' => $cat->id,
            'user_id' => $this->admin->id,
        ]);
        $this->customer = RetailCustomer::create([
            'customer_id' => 'CUST-B5-'.uniqid(),
            'customer_name' => 'B5 Customer',
            'mobile' => '01799000502',
            'previous_due_amount' => '0.00',
            'user_id' => $this->admin->id,
        ]);
        $this->supplier = RetailSupplier::create([
            'supplier_id' => 'SUP-B5-'.uniqid(),
            'name' => 'B5 Supplier',
            'company' => 'B5 Co',
            'mobile' => '01799000503',
            'address' => 'Pabna',
            'purchase_payable_amount' => '0.00',
            'status' => 'active',
            'user_id' => $this->admin->id,
        ]);
        $this->batteryCustomer = BatteryCustomer::create([
            'customer_id' => 'BCUST-B5-'.uniqid(),
            'customer_name' => 'B5 Battery Customer',
            'mobile' => '01799000504',
            'previous_due_amount' => '0.00',
            'user_id' => $this->admin->id,
        ]);
    }

    /**
     * Seed a controlled fixture set containing both Bucket A (safe deterministic) and Bucket B (report-only) anomalies.
     *
     * @return array<string, int>
     */
    private function seedTwoBucketFixtures(): array
    {
        $ids = [];

        // A1 (zero-value orphan) & B4 (non-zero orphan) in battery_purchase_payment_details
        try {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            $ids['zero_orphan_pay_id'] = (int) DB::table('battery_purchase_payment_details')->insertGetId([
                'purchases_id' => 987654,
                'paid_amount' => '0.00',
                'discount_amount' => '0.00',
                'payment_method' => 'Cash',
                'payment_status' => 'Due',
                'purchase_due_collection_date' => '2026-10-06',
                'user_id' => $this->admin->id,
            ]);
            $ids['nonzero_orphan_pay_id'] = (int) DB::table('battery_purchase_payment_details')->insertGetId([
                'purchases_id' => 987655,
                'paid_amount' => '500.00',
                'discount_amount' => '0.00',
                'payment_method' => 'Cash',
                'payment_status' => 'Partial Paid',
                'purchase_due_collection_date' => '2026-10-07',
                'user_id' => $this->admin->id,
            ]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        // A2 (parseable non-ISO dates) & B4 (unparseable date)
        $orderForReturn = RetailOrder::create([
            'order_no' => '#B5-RET-'.uniqid(),
            'sub_total' => '150.00',
            'delivery_charge' => '0.00',
            'discount_amount' => '0.00',
            'discount_type' => 'fixed',
            'return_adjustment_amount' => '150.00',
            'paid_amount' => '0.00',
            'due_amount' => '0.00',
            'customer_id' => $this->customer->id,
            'invoice_date' => '2026-10-01',
            'user_id' => $this->admin->id,
        ]);
        $retDetail = RetailOrderDetail::create([
            'order_id' => $orderForReturn->id,
            'product_id' => $this->product->id,
            'quantity' => '1',
            'return_quantity' => 1,
            'price' => '100.00',
            'selling_price' => '150.00',
            'user_id' => $this->admin->id,
        ]);
        $ids['dmy_return_id'] = (int) RetailProductReturn::create([
            'return_number' => '#B5RET-'.uniqid(),
            'order_id' => $orderForReturn->id,
            'order_detail_id' => $retDetail->id,
            'product_id' => $this->product->id,
            'customer_id' => $this->customer->id,
            'quantity' => 1,
            'unit_price' => '150.00',
            'amount' => '150.00',
            'discount_amount' => '0.00',
            'due_amount' => '150.00',
            'date' => '06-10-2026',
            'user_id' => $this->admin->id,
        ])->id;

        $expType = RetailExpenseType::create([
            'type_name' => 'B5 Exp '.uniqid(),
            'status' => 'active',
            'user_id' => $this->admin->id,
        ]);
        $ids['dmy_expense_id'] = (int) DB::table('expenses')->insertGetId([
            'expense_type_id' => $expType->id,
            'expense_amount' => '250.00',
            'expense_details' => 'DMY slash test',
            'date' => '18/11/2026',
            'user_id' => $this->admin->id,
        ]);
        $ids['bad_expense_id'] = (int) DB::table('expenses')->insertGetId([
            'expense_type_id' => $expType->id,
            'expense_amount' => '100.00',
            'expense_details' => 'Unparseable date test',
            'date' => 'not-a-valid-date',
            'user_id' => $this->admin->id,
        ]);

        $batExpType = BatteryExpenseType::create([
            'type_name' => 'B5 Bat Exp '.uniqid(),
            'user_id' => $this->admin->id,
        ]);
        $ids['dmy_bat_expense_id'] = (int) DB::table('battery_expenses')->insertGetId([
            'expense_type_id' => $batExpType->id,
            'expense_amount' => '300.00',
            'expense_details' => 'Single-digit DMY test',
            'date' => '5-9-2026',
            'user_id' => $this->admin->id,
        ]);

        // A3 (duplicate single-payment discount like #83/#100) vs legitimate settlement discount
        $dupDiscOrder = RetailOrder::create([
            'order_no' => '#B5-DUPDISC-'.uniqid(),
            'sub_total' => '1000.00',
            'delivery_charge' => '0.00',
            'discount_amount' => '100.00',
            'discount_type' => 'fixed',
            'return_adjustment_amount' => '0.00',
            'paid_amount' => '900.00',
            'due_amount' => '0.00',
            'customer_id' => $this->customer->id,
            'invoice_date' => '2026-10-10',
            'user_id' => $this->admin->id,
        ]);
        RetailOrderDetail::create([
            'order_id' => $dupDiscOrder->id,
            'product_id' => $this->product->id,
            'quantity' => '10',
            'return_quantity' => 0,
            'price' => '80.00',
            'selling_price' => '100.00',
            'user_id' => $this->admin->id,
        ]);
        $ids['dup_disc_payment_id'] = (int) RetailOrderPaymentDetail::create([
            'order_id' => $dupDiscOrder->id,
            'paid_amount' => '900.00',
            'discount_amount' => '100.00',
            'payment_method' => 'Cash',
            'payment_status' => 'Paid',
            'due_collection_date' => '2026-10-10',
            'user_id' => $this->admin->id,
        ])->id;
        $ids['dup_disc_order_id'] = (int) $dupDiscOrder->id;

        // Legitimate settlement discount (1000 - 100 inv disc - 100 settle disc = 800 paid, 0 due) — MUST NOT be cleared!
        $legitOrder = RetailOrder::create([
            'order_no' => '#B5-LEGITDISC-'.uniqid(),
            'sub_total' => '1000.00',
            'delivery_charge' => '0.00',
            'discount_amount' => '100.00',
            'discount_type' => 'fixed',
            'return_adjustment_amount' => '0.00',
            'paid_amount' => '800.00',
            'due_amount' => '0.00',
            'customer_id' => $this->customer->id,
            'invoice_date' => '2026-10-11',
            'user_id' => $this->admin->id,
        ]);
        RetailOrderDetail::create([
            'order_id' => $legitOrder->id,
            'product_id' => $this->product->id,
            'quantity' => '10',
            'return_quantity' => 0,
            'price' => '80.00',
            'selling_price' => '100.00',
            'user_id' => $this->admin->id,
        ]);
        $ids['legit_disc_payment_id'] = (int) RetailOrderPaymentDetail::create([
            'order_id' => $legitOrder->id,
            'paid_amount' => '800.00',
            'discount_amount' => '100.00',
            'payment_method' => 'Cash',
            'payment_status' => 'Paid',
            'due_collection_date' => '2026-10-11',
            'user_id' => $this->admin->id,
        ])->id;

        // A4 (reconciled purchase payable mismatch) vs B4 (non-reconciling purchase payable mismatch)
        $safePurchase = RetailPurchase::create([
            'purchase_id' => '#B5-PUR-OK-'.uniqid(),
            'grand_subtotal' => '5000.00',
            'discount_amount' => '0.00',
            'delivery_charge' => '0.00',
            'return_adjustment_amount' => '0.00',
            'paid_amount' => '1000.00',
            'due_amount' => '4000.00',
            'purchase_payable_amount' => '999.00',
            'date' => '2026-10-05',
            'supplier_id' => $this->supplier->id,
            'user_id' => $this->admin->id,
        ]);
        RetailPurchaseOrderDetail::create([
            'purchase_id' => $safePurchase->id,
            'product_id' => $this->product->id,
            'quantity' => '50',
            'return_quantity' => 0,
            'cost_price' => '100.00',
            'subtotal' => '5000.00',
            'user_id' => $this->admin->id,
        ]);
        RetailPurchasePaymentDetail::create([
            'purchases_id' => $safePurchase->id,
            'paid_amount' => '1000.00',
            'discount_amount' => '0.00',
            'payment_method' => 'Cash',
            'payment_status' => 'Partial Paid',
            'purchase_due_collection_date' => '2026-10-05',
            'user_id' => $this->admin->id,
        ]);
        $ids['safe_purchase_id'] = (int) $safePurchase->id;

        $unsafePurchase = RetailPurchase::create([
            'purchase_id' => '#B5-PUR-BAD-'.uniqid(),
            'grand_subtotal' => '5000.00',
            'discount_amount' => '0.00',
            'delivery_charge' => '0.00',
            'return_adjustment_amount' => '0.00',
            'paid_amount' => '1000.00',
            'due_amount' => '3500.00', // Does NOT reconcile (5000 - 1000 = 4000 != 3500)
            'purchase_payable_amount' => '777.00',
            'date' => '2026-10-06',
            'supplier_id' => $this->supplier->id,
            'user_id' => $this->admin->id,
        ]);
        RetailPurchaseOrderDetail::create([
            'purchase_id' => $unsafePurchase->id,
            'product_id' => $this->product->id,
            'quantity' => '50',
            'return_quantity' => 0,
            'cost_price' => '100.00',
            'subtotal' => '5000.00',
            'user_id' => $this->admin->id,
        ]);
        RetailPurchasePaymentDetail::create([
            'purchases_id' => $unsafePurchase->id,
            'paid_amount' => '1000.00',
            'discount_amount' => '0.00',
            'payment_method' => 'Cash',
            'payment_status' => 'Partial Paid',
            'purchase_due_collection_date' => '2026-10-06',
            'user_id' => $this->admin->id,
        ]);
        $ids['unsafe_purchase_id'] = (int) $unsafePurchase->id;

        // B1: Orphan order_detail (missing product_id = 999888)
        $orphanOrder = RetailOrder::create([
            'order_no' => '#B5-ORPHAN-'.uniqid(),
            'sub_total' => '500.00',
            'delivery_charge' => '0.00',
            'discount_amount' => '0.00',
            'discount_type' => 'fixed',
            'return_adjustment_amount' => '0.00',
            'paid_amount' => '500.00',
            'due_amount' => '0.00',
            'customer_id' => $this->customer->id,
            'invoice_date' => '2026-09-15',
            'user_id' => $this->admin->id,
        ]);
        try {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            $ids['orphan_detail_id'] = (int) DB::table('order_details')->insertGetId([
                'order_id' => $orphanOrder->id,
                'product_id' => 999888,
                'quantity' => '2',
                'return_quantity' => 0,
                'price' => '200.00',
                'selling_price' => '250.00',
                'user_id' => $this->admin->id,
            ]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
        RetailOrderPaymentDetail::create([
            'order_id' => $orphanOrder->id,
            'paid_amount' => '500.00',
            'discount_amount' => '0.00',
            'payment_method' => 'Cash',
            'payment_status' => 'Paid',
            'due_collection_date' => '2026-09-15',
            'user_id' => $this->admin->id,
        ]);

        // B2: Drifted order header (#56 pattern: header paid=1480 vs payment row paid=1740)
        $driftedOrder = RetailOrder::create([
            'order_no' => '#B5-DRIFT-'.uniqid(),
            'sub_total' => '1480.00',
            'delivery_charge' => '0.00',
            'discount_amount' => '0.00',
            'discount_type' => 'fixed',
            'return_adjustment_amount' => '0.00',
            'paid_amount' => '1480.00',
            'due_amount' => '0.00',
            'customer_id' => $this->customer->id,
            'invoice_date' => '2026-10-01',
            'user_id' => $this->admin->id,
        ]);
        RetailOrderDetail::create([
            'order_id' => $driftedOrder->id,
            'product_id' => $this->product->id,
            'quantity' => '1',
            'return_quantity' => 0,
            'price' => '1000.00',
            'selling_price' => '1480.00',
            'user_id' => $this->admin->id,
        ]);
        $ids['drifted_payment_id'] = (int) RetailOrderPaymentDetail::create([
            'order_id' => $driftedOrder->id,
            'paid_amount' => '1740.00',
            'discount_amount' => '0.00',
            'payment_method' => 'Cash',
            'payment_status' => 'Paid',
            'due_collection_date' => '2026-10-01',
            'user_id' => $this->admin->id,
        ])->id;
        $ids['drifted_order_id'] = (int) $driftedOrder->id;

        // B3: Negative-stock product
        $ids['neg_stock_product_id'] = (int) RetailProduct::create([
            'product_name' => 'B5 Neg Stock '.uniqid(),
            'quantity' => '-1',
            'cost_price' => '500.00',
            'sell_price' => '600.00',
            'status' => 'active',
            'product_code' => ['NEG-'.uniqid()],
            'brand_id' => $this->product->brand_id,
            'category_id' => $this->product->category_id,
            'user_id' => $this->admin->id,
        ])->id;

        return $ids;
    }

    public function test_dry_run_detects_all_bucket_a_and_bucket_b_anomalies_without_mutating_database(): void
    {
        $ids = $this->seedTwoBucketFixtures();
        $jsonPath = storage_path('framework/testing/b5_dry_run_'.uniqid().'.json');

        try {
            $this->artisan('marss:heal-legacy-data', ['--json' => $jsonPath])
                ->assertExitCode(0);

            $this->assertFileExists($jsonPath);
            $report = json_decode((string) file_get_contents($jsonPath), true);

            $this->assertSame('dry-run', $report['mode']);
            $this->assertFalse($report['applied_summary']['applied']);

            // Bucket A detections present
            $this->assertContains($ids['zero_orphan_pay_id'], array_column($report['bucket_a']['orphan_purchase_payments_zero'], 'id'));
            $this->assertContains($ids['dmy_return_id'], array_column(
                array_filter($report['bucket_a']['non_iso_dates'], fn ($r) => $r['table'] === 'product_returns'),
                'id',
            ));
            $this->assertContains($ids['dmy_expense_id'], array_column(
                array_filter($report['bucket_a']['non_iso_dates'], fn ($r) => $r['table'] === 'expenses'),
                'id',
            ));
            $this->assertContains($ids['dmy_bat_expense_id'], array_column(
                array_filter($report['bucket_a']['non_iso_dates'], fn ($r) => $r['table'] === 'battery_expenses'),
                'id',
            ));
            $this->assertContains($ids['dup_disc_payment_id'], array_column($report['bucket_a']['duplicate_invoice_discounts'], 'payment_id'));
            $this->assertNotContains($ids['legit_disc_payment_id'], array_column($report['bucket_a']['duplicate_invoice_discounts'], 'payment_id'));
            $this->assertContains($ids['safe_purchase_id'], array_column($report['bucket_a']['purchase_payable_sync'], 'id'));
            $this->assertNotContains($ids['unsafe_purchase_id'], array_column($report['bucket_a']['purchase_payable_sync'], 'id'));

            // Bucket B detections present
            $this->assertContains($ids['nonzero_orphan_pay_id'], array_column($report['bucket_b']['orphan_purchase_payments_nonzero'], 'id'));
            $this->assertContains($ids['bad_expense_id'], array_column($report['bucket_b']['unparseable_dates'], 'id'));
            $this->assertContains($ids['unsafe_purchase_id'], array_column($report['bucket_b']['purchase_discrepancies_manual'], 'id'));
            $this->assertContains($ids['orphan_detail_id'], array_column($report['bucket_b']['orphan_order_details'], 'detail_id'));
            $this->assertContains($ids['drifted_order_id'], array_column($report['bucket_b']['drifted_orders'], 'order_id'));
            $this->assertContains($ids['neg_stock_product_id'], array_column($report['bucket_b']['negative_stock_products'], 'id'));

            // ZERO mutations in dry-run
            $this->assertDatabaseHas('battery_purchase_payment_details', ['id' => $ids['zero_orphan_pay_id']]);
            $this->assertSame('06-10-2026', DB::table('product_returns')->where('id', $ids['dmy_return_id'])->value('date'));
            $this->assertSame('18/11/2026', DB::table('expenses')->where('id', $ids['dmy_expense_id'])->value('date'));
            $this->assertSame('100.00', DB::table('order_payment_details')->where('id', $ids['dup_disc_payment_id'])->value('discount_amount'));
            $this->assertSame('999.00', DB::table('purchases')->where('id', $ids['safe_purchase_id'])->value('purchase_payable_amount'));
        } finally {
            @unlink($jsonPath);
        }
    }

    public function test_apply_heals_bucket_a_atomically_preserves_bucket_b_and_is_idempotent(): void
    {
        $ids = $this->seedTwoBucketFixtures();
        $jsonRun1 = storage_path('framework/testing/b5_apply_1_'.uniqid().'.json');
        $jsonRun2 = storage_path('framework/testing/b5_apply_2_'.uniqid().'.json');

        $logCountBefore = UserActivityLog::where('action', 'Data Heal')->count();

        try {
            // Run #1: Apply deterministic Bucket A repairs
            $this->artisan('marss:heal-legacy-data', ['--apply' => true, '--json' => $jsonRun1])
                ->assertExitCode(0);

            $report1 = json_decode((string) file_get_contents($jsonRun1), true);
            $this->assertSame('apply', $report1['mode']);
            $this->assertTrue($report1['applied_summary']['applied']);
            $this->assertGreaterThanOrEqual(6, $report1['applied_summary']['total_mutated']);

            // Bucket A healed
            $this->assertDatabaseMissing('battery_purchase_payment_details', ['id' => $ids['zero_orphan_pay_id']]);
            $this->assertSame('2026-10-06', DB::table('product_returns')->where('id', $ids['dmy_return_id'])->value('date'));
            $this->assertSame('2026-11-18', DB::table('expenses')->where('id', $ids['dmy_expense_id'])->value('date'));
            $this->assertSame('2026-09-05', DB::table('battery_expenses')->where('id', $ids['dmy_bat_expense_id'])->value('date'));
            $this->assertSame('0.00', DB::table('order_payment_details')->where('id', $ids['dup_disc_payment_id'])->value('discount_amount'));
            $this->assertSame('100.00', DB::table('orders')->where('id', $ids['dup_disc_order_id'])->value('discount_amount'));
            $this->assertSame('4000.00', DB::table('purchases')->where('id', $ids['safe_purchase_id'])->value('purchase_payable_amount'));

            // Legitimate settlement discount NOT touched
            $this->assertSame('100.00', DB::table('order_payment_details')->where('id', $ids['legit_disc_payment_id'])->value('discount_amount'));

            // ALL Bucket B items 100% UNTOUCHED
            $this->assertDatabaseHas('battery_purchase_payment_details', ['id' => $ids['nonzero_orphan_pay_id'], 'paid_amount' => '500.00']);
            $this->assertSame('not-a-valid-date', DB::table('expenses')->where('id', $ids['bad_expense_id'])->value('date'));
            $this->assertSame('777.00', DB::table('purchases')->where('id', $ids['unsafe_purchase_id'])->value('purchase_payable_amount'));
            $this->assertDatabaseHas('order_details', ['id' => $ids['orphan_detail_id'], 'product_id' => 999888]);
            $this->assertSame('1480.00', DB::table('orders')->where('id', $ids['drifted_order_id'])->value('paid_amount'));
            $this->assertSame('1740.00', DB::table('order_payment_details')->where('id', $ids['drifted_payment_id'])->value('paid_amount'));
            $this->assertSame('-1', DB::table('products')->where('id', $ids['neg_stock_product_id'])->value('quantity'));

            // Audit row written to user_activity_logs
            $this->assertSame($logCountBefore + 1, UserActivityLog::where('action', 'Data Heal')->count());

            // Run #2: Strictly idempotent — 0 mutations on second --apply
            $this->artisan('marss:heal-legacy-data', ['--apply' => true, '--json' => $jsonRun2])
                ->assertExitCode(0);

            $report2 = json_decode((string) file_get_contents($jsonRun2), true);
            $this->assertSame(0, $report2['bucket_a_planned_count']);
            $this->assertSame(0, $report2['applied_summary']['total_mutated']);
        } finally {
            @unlink($jsonRun1);
            @unlink($jsonRun2);
        }
    }

    public function test_orphan_order_details_render_and_print_safely_and_block_stock_mutation_on_edit_or_return(): void
    {
        $this->actingAs($this->admin);

        // Retail order with orphan product #999777 + valid product
        $retailOrder = RetailOrder::create([
            'order_no' => '#B5-ORPH-UI-'.uniqid(),
            'sub_total' => '650.00',
            'delivery_charge' => '0.00',
            'discount_amount' => '0.00',
            'discount_type' => 'fixed',
            'return_adjustment_amount' => '0.00',
            'paid_amount' => '650.00',
            'due_amount' => '0.00',
            'customer_id' => $this->customer->id,
            'invoice_date' => '2026-09-20',
            'user_id' => $this->admin->id,
        ]);

        $validDetail = RetailOrderDetail::create([
            'order_id' => $retailOrder->id,
            'product_id' => $this->product->id,
            'quantity' => '1',
            'return_quantity' => 0,
            'price' => '100.00',
            'selling_price' => '150.00',
            'user_id' => $this->admin->id,
        ]);

        try {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            $orphanDetailId = (int) DB::table('order_details')->insertGetId([
                'order_id' => $retailOrder->id,
                'product_id' => 999777,
                'quantity' => '2',
                'return_quantity' => 0,
                'price' => '200.00',
                'selling_price' => '250.00',
                'user_id' => $this->admin->id,
            ]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        RetailOrderPaymentDetail::create([
            'order_id' => $retailOrder->id,
            'paid_amount' => '650.00',
            'discount_amount' => '0.00',
            'payment_method' => 'Cash',
            'payment_status' => 'Paid',
            'due_collection_date' => '2026-09-20',
            'user_id' => $this->admin->id,
        ]);

        // 1. Retail Print Controller renders HTTP 200 with safe fallback label
        $this->get(route('retail.invoice.show', $retailOrder->id))
            ->assertOk()
            ->assertSee('Deleted Product (#999777)');

        // 2. RetailInvoiceList view / return / edit modals open without null dereference
        Livewire::test(RetailInvoiceList::class)
            ->call('openView', $retailOrder->id)
            ->assertSee('Deleted Product (#999777)')
            ->call('openReturn', $retailOrder->id)
            ->assertSee('Deleted Product (#999777)')
            ->call('openEdit', $retailOrder->id)
            ->assertSee('Deleted Product (#999777)');

        // 3. RetailSalesService::updateFullInvoice() blocks modifying or removing deleted product with InvalidArgumentException (no TypeError)
        $salesService = app(RetailSalesService::class);

        $threwRemove = false;
        try {
            $salesService->updateFullInvoice($retailOrder->id, [
                'customer_id' => $this->customer->id,
                'invoice_date' => '2026-09-20',
                'paid_amount' => '150.00',
                'items' => [
                    ['id' => $validDetail->id, 'product_id' => $this->product->id, 'quantity' => 1, 'selling_price' => '150.00'],
                ],
            ], $this->admin->id);
        } catch (InvalidArgumentException $e) {
            $threwRemove = str_contains($e->getMessage(), '999777');
        }
        $this->assertTrue($threwRemove, 'Removing a deleted-product line must throw InvalidArgumentException, not TypeError.');

        $threwResize = false;
        try {
            $salesService->updateFullInvoice($retailOrder->id, [
                'customer_id' => $this->customer->id,
                'invoice_date' => '2026-09-20',
                'paid_amount' => '650.00',
                'items' => [
                    ['id' => $validDetail->id, 'product_id' => $this->product->id, 'quantity' => 1, 'selling_price' => '150.00'],
                    ['id' => $orphanDetailId, 'product_id' => 999777, 'quantity' => 3, 'selling_price' => '250.00'],
                ],
            ], $this->admin->id);
        } catch (InvalidArgumentException $e) {
            $threwResize = str_contains($e->getMessage(), '999777');
        }
        $this->assertTrue($threwResize, 'Resizing a deleted-product line must throw InvalidArgumentException.');

        // Keeping the orphan line unchanged allows updating header note safely without touching stock
        $updated = $salesService->updateFullInvoice($retailOrder->id, [
            'customer_id' => $this->customer->id,
            'invoice_date' => '2026-09-20',
            'order_note' => 'Verified historical note',
            'paid_amount' => '650.00',
            'items' => [
                ['id' => $validDetail->id, 'product_id' => $this->product->id, 'quantity' => 1, 'selling_price' => '150.00'],
                ['id' => $orphanDetailId, 'product_id' => 999777, 'quantity' => 2, 'selling_price' => '250.00'],
            ],
        ], $this->admin->id);
        $this->assertSame('Verified historical note', $updated->order_note);

        // 4. RetailReturnService::createSalesReturn() blocks returning deleted product with InvalidArgumentException (no TypeError)
        $threwReturn = false;
        try {
            app(RetailReturnService::class)->createSalesReturn(
                $retailOrder->id,
                [['order_detail_id' => $orphanDetailId, 'quantity' => 1]],
                '2026-10-01',
                $this->admin->id,
            );
        } catch (InvalidArgumentException $e) {
            $threwReturn = str_contains($e->getMessage(), '999777');
        }
        $this->assertTrue($threwReturn, 'Returning a deleted-product line must throw InvalidArgumentException, not TypeError.');

        // 5. Battery parity: Battery invoice with orphan product #888777 renders & prints HTTP 200 safely
        $batOrder = BatteryOrder::create([
            'order_no' => '#BAT-B5-ORPH-'.uniqid(),
            'sub_total' => '1000.00',
            'delivery_charge' => '0.00',
            'discount_amount' => '0.00',
            'discount_type' => 'fixed',
            'return_adjustment_amount' => '0.00',
            'paid_amount' => '1000.00',
            'due_amount' => '0.00',
            'customer_id' => $this->batteryCustomer->id,
            'invoice_date' => '2026-09-20',
            'user_id' => $this->admin->id,
        ]);
        try {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            DB::table('battery_order_details')->insert([
                'order_id' => $batOrder->id,
                'product_id' => 888777,
                'quantity' => '1',
                'return_quantity' => 0,
                'price' => '800.00',
                'selling_price' => '1000.00',
                'user_id' => $this->admin->id,
            ]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $this->get(route('battery.invoice.show', $batOrder->id))
            ->assertOk()
            ->assertSee('Deleted Battery Product (#888777)');

        Livewire::test(BatteryInvoiceList::class)
            ->call('openView', $batOrder->id)
            ->assertSee('Deleted Battery Product (#888777)');
    }
}
