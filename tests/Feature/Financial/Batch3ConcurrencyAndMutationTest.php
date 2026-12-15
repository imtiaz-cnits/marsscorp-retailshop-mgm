<?php

namespace Tests\Feature\Financial;

use App\Livewire\Battery\Invoice\BatteryInvoiceList;
use App\Livewire\Battery\Purchase\BatteryPurchaseList;
use App\Livewire\Retail\Invoice\RetailInvoiceList;
use App\Livewire\Retail\Purchase\RetailPurchaseList;
use App\Models\Battery\BatteryBrand;
use App\Models\Battery\BatteryCategory;
use App\Models\Battery\BatteryCustomer;
use App\Models\Battery\BatteryOrder;
use App\Models\Battery\BatteryOrderDetail;
use App\Models\Battery\BatteryOrderPaymentDetail;
use App\Models\Battery\BatteryProduct;
use App\Models\Battery\BatteryProductReturn;
use App\Models\Battery\BatteryPurchase;
use App\Models\Battery\BatteryPurchaseOrderDetail;
use App\Models\Battery\BatteryPurchasePaymentDetail;
use App\Models\Battery\BatteryPurchaseReturn;
use App\Models\Battery\BatterySupplier;
use App\Models\Battery\BatteryUnit;
use App\Models\Retail\RetailBrand;
use App\Models\Retail\RetailCategory;
use App\Models\Retail\RetailCustomer;
use App\Models\Retail\RetailOrder;
use App\Models\Retail\RetailOrderDetail;
use App\Models\Retail\RetailOrderPaymentDetail;
use App\Models\Retail\RetailProduct;
use App\Models\Retail\RetailProductReturn;
use App\Models\Retail\RetailPurchase;
use App\Models\Retail\RetailPurchaseOrderDetail;
use App\Models\Retail\RetailPurchasePaymentDetail;
use App\Models\Retail\RetailPurchaseReturn;
use App\Models\Retail\RetailSupplier;
use App\Models\Retail\RetailUnit;
use App\Models\Shared\User;
use App\Services\Battery\BatteryDueCollectionService;
use App\Services\Battery\BatteryPurchaseService;
use App\Services\Battery\BatteryReturnService;
use App\Services\Battery\BatterySalesService;
use App\Services\Retail\RetailDueCollectionService;
use App\Services\Retail\RetailPurchaseService;
use App\Services\Retail\RetailReturnService;
use App\Services\Retail\RetailSalesService;
use App\Services\Shared\DocumentSequenceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class Batch3ConcurrencyAndMutationTest extends TestCase
{
    use DatabaseTransactions;

    private function seedRetailFixture(): array
    {
        $brand = RetailBrand::create(['name' => 'B3 Retail Brand', 'status' => 'Active', 'user_id' => 1]);
        $category = RetailCategory::create(['category_name' => 'B3 Retail Cat', 'status' => 'Active', 'user_id' => 1]);
        $unit = RetailUnit::first() ?? RetailUnit::create(['unit_name' => 'Pcs', 'status' => 'active', 'user_id' => 1]);

        $productA = RetailProduct::create([
            'product_name' => 'B3 Retail Pump A',
            'quantity' => '20',
            'cost_price' => '100.00',
            'sell_price' => '150.00',
            'status' => 'Available',
            'product_code' => json_encode(['B3-RA-01']),
            'brand_id' => $brand->id,
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'user_id' => 1,
        ]);

        $productB = RetailProduct::create([
            'product_name' => 'B3 Retail Pipe B',
            'quantity' => '20',
            'cost_price' => '200.00',
            'sell_price' => '300.00',
            'status' => 'Available',
            'product_code' => json_encode(['B3-RB-01']),
            'brand_id' => $brand->id,
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'user_id' => 1,
        ]);

        $supplierA = RetailSupplier::create([
            'supplier_id' => 'SUP-B3-RA',
            'name' => 'B3 Retail Supplier A',
            'company' => 'Alpha Co',
            'mobile' => '01711111111',
            'address' => 'Dhaka',
            'purchase_payable_amount' => '0.00',
            'status' => 'Active',
            'user_id' => 1,
        ]);

        $supplierB = RetailSupplier::create([
            'supplier_id' => 'SUP-B3-RB',
            'name' => 'B3 Retail Supplier B',
            'company' => 'Beta Co',
            'mobile' => '01722222222',
            'address' => 'Pabna',
            'purchase_payable_amount' => '0.00',
            'status' => 'Active',
            'user_id' => 1,
        ]);

        $customerA = RetailCustomer::create([
            'customer_id' => 'CUS-B3-RA',
            'customer_name' => 'B3 Retail Customer A',
            'mobile' => '01733333333',
            'previous_due_amount' => '0.00',
            'user_id' => 1,
        ]);

        $customerB = RetailCustomer::create([
            'customer_id' => 'CUS-B3-RB',
            'customer_name' => 'B3 Retail Customer B',
            'mobile' => '01744444444',
            'previous_due_amount' => '0.00',
            'user_id' => 1,
        ]);

        return compact('productA', 'productB', 'supplierA', 'supplierB', 'customerA', 'customerB');
    }

    private function seedBatteryFixture(): array
    {
        $brand = BatteryBrand::create(['name' => 'B3 Battery Brand', 'user_id' => 1]);
        $category = BatteryCategory::create(['name' => 'B3 Battery Cat', 'user_id' => 1]);
        $unit = BatteryUnit::first() ?? BatteryUnit::create(['unit_name' => 'Pcs', 'user_id' => 1]);

        $productA = BatteryProduct::create([
            'product_name' => 'B3 Battery 12V A',
            'quantity' => '20',
            'cost_price' => '100.00',
            'sell_price' => '150.00',
            'status' => 'Available',
            'product_code' => ['B3-BA-01'],
            'brand_id' => $brand->id,
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'user_id' => 1,
        ]);

        $productB = BatteryProduct::create([
            'product_name' => 'B3 Battery 24V B',
            'quantity' => '20',
            'cost_price' => '200.00',
            'sell_price' => '300.00',
            'status' => 'Available',
            'product_code' => ['B3-BB-01'],
            'brand_id' => $brand->id,
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'user_id' => 1,
        ]);

        $supplierA = BatterySupplier::create([
            'supplier_id' => 'BSUP-B3-A',
            'name' => 'B3 Battery Supplier A',
            'company' => 'Hamko Alpha',
            'mobile' => '01811111111',
            'address' => 'Dhaka',
            'purchase_payable_amount' => '0.00',
            'user_id' => 1,
        ]);

        $supplierB = BatterySupplier::create([
            'supplier_id' => 'BSUP-B3-B',
            'name' => 'B3 Battery Supplier B',
            'company' => 'Hamko Beta',
            'mobile' => '01822222222',
            'address' => 'Pabna',
            'purchase_payable_amount' => '0.00',
            'user_id' => 1,
        ]);

        $customerA = BatteryCustomer::create([
            'customer_id' => 'BCUS-B3-A',
            'customer_name' => 'B3 Battery Customer A',
            'mobile' => '01833333333',
            'previous_due_amount' => '0.00',
            'user_id' => 1,
        ]);

        $customerB = BatteryCustomer::create([
            'customer_id' => 'BCUS-B3-B',
            'customer_name' => 'B3 Battery Customer B',
            'mobile' => '01844444444',
            'previous_due_amount' => '0.00',
            'user_id' => 1,
        ]);

        return compact('productA', 'productB', 'supplierA', 'supplierB', 'customerA', 'customerB');
    }

    private function makeAdminUser(): User
    {
        return User::create([
            'name' => 'Batch3 Admin',
            'email' => 'batch3-admin-' . uniqid() . '@marss.test',
            'password' => Hash::make('Secret#12345'),
            'role' => 'admin',
            'status' => 'Approved',
            'permissions' => ['invoice_list', 'purchase_entry', 'return_list', 'due_payment'],
        ]);
    }

    /**
     * [NEW-02] DocumentSequenceService generates strictly unique, monotonic numbers on empty tables
     * and after deletions, without colliding with existing live max numbers; return vouchers allow shared return_number.
     */
    public function test_new02_document_sequence_service_is_monotonic_post_delete_and_preserves_multi_item_returns(): void
    {
        $seq = app(DocumentSequenceService::class);

        // 1. Verify schema: unique indexes on headers, NO unique index on *_returns.return_number
        foreach (['orders', 'battery_orders', 'purchases', 'battery_purchases'] as $tbl) {
            $uniques = collect(DB::select("SHOW INDEX FROM `{$tbl}`"))
                ->filter(fn ($i) => (int) $i->Non_unique === 0 && $i->Key_name !== 'PRIMARY')
                ->pluck('Column_name')
                ->all();
            $this->assertNotEmpty($uniques, "Expected UNIQUE index on {$tbl}");
        }
        foreach (['product_returns', 'battery_product_returns', 'purchase_returns', 'battery_purchase_returns'] as $tbl) {
            $uniques = collect(DB::select("SHOW INDEX FROM `{$tbl}`"))
                ->filter(fn ($i) => (int) $i->Non_unique === 0 && $i->Key_name !== 'PRIMARY')
                ->pluck('Column_name')
                ->all();
            $this->assertNotContains('return_number', $uniques, "return_number on {$tbl} MUST NOT have a UNIQUE index");
        }

        // 2. Empty table / fresh scope allocation (Battery orders is empty in test DB or monotonic above max)
        $b1 = $seq->nextFormatted('battery_order_test_empty', '#BAT-INV', 5, 'battery_orders', 'order_no');
        $b2 = $seq->nextFormatted('battery_order_test_empty', '#BAT-INV', 5, 'battery_orders', 'order_no');
        $this->assertNotSame($b1, $b2);
        $this->assertGreaterThan((int) substr($b1, 8), (int) substr($b2, 8));

        // 3. Retail & Battery purchase creation + deletion NEVER reuses deleted purchase_id
        $rfx = $this->seedRetailFixture();
        $rPurchases = app(RetailPurchaseService::class);
        $rp1 = $rPurchases->create([
            'supplier_id' => $rfx['supplierA']->id,
            'date' => '2026-12-01',
            'paid_amount' => '0.00',
            'items' => [['product_id' => $rfx['productA']->id, 'quantity' => 2, 'cost_price' => '100.00']],
        ], 1);
        $code1 = $rp1->purchase_id;
        $rPurchases->delete($rp1->id);

        $rp2 = $rPurchases->create([
            'supplier_id' => $rfx['supplierA']->id,
            'date' => '2026-12-01',
            'paid_amount' => '0.00',
            'items' => [['product_id' => $rfx['productA']->id, 'quantity' => 2, 'cost_price' => '100.00']],
        ], 1);
        $this->assertNotSame($code1, $rp2->purchase_id);
        $this->assertGreaterThan((int) substr($code1, 6), (int) substr($rp2->purchase_id, 6));

        $bfx = $this->seedBatteryFixture();
        $bPurchases = app(BatteryPurchaseService::class);
        $bp1 = $bPurchases->create([
            'supplier_id' => $bfx['supplierA']->id,
            'date' => '2026-12-01',
            'paid_amount' => '0.00',
            'items' => [['product_id' => $bfx['productA']->id, 'quantity' => 2, 'cost_price' => '100.00']],
        ], 1);
        $bCode1 = $bp1->purchase_id;
        $bPurchases->delete($bp1->id);

        $bp2 = $bPurchases->create([
            'supplier_id' => $bfx['supplierA']->id,
            'date' => '2026-12-01',
            'paid_amount' => '0.00',
            'items' => [['product_id' => $bfx['productA']->id, 'quantity' => 2, 'cost_price' => '100.00']],
        ], 1);
        $this->assertNotSame($bCode1, $bp2->purchase_id);
        $this->assertGreaterThan((int) substr($bCode1, 6), (int) substr($bp2->purchase_id, 6));

        // 4. Multi-item return voucher legitimately writes 2 rows sharing the same return_number (Retail & Battery)
        $rSales = app(RetailSalesService::class);
        $rReturns = app(RetailReturnService::class);
        $rOrder = $rSales->createOrder([
            'customer_id' => $rfx['customerA']->id,
            'invoice_date' => '2026-12-01',
            'paid_amount' => '0.00',
            'items' => [
                ['product_id' => $rfx['productA']->id, 'quantity' => 2, 'selling_price' => '150.00'],
                ['product_id' => $rfx['productB']->id, 'quantity' => 2, 'selling_price' => '300.00'],
            ],
        ], 1);
        $rRetBatch = $rReturns->createSalesReturn($rOrder->id, [
            ['order_detail_id' => $rOrder->details[0]->id, 'quantity' => 1],
            ['order_detail_id' => $rOrder->details[1]->id, 'quantity' => 1],
        ], '2026-12-02', 1);
        $this->assertCount(2, $rRetBatch);
        $this->assertSame($rRetBatch[0]->return_number, $rRetBatch[1]->return_number);

        $bSales = app(BatterySalesService::class);
        $bReturns = app(BatteryReturnService::class);
        $bOrder = $bSales->createOrder([
            'customer_id' => $bfx['customerA']->id,
            'invoice_date' => '2026-12-01',
            'paid_amount' => '0.00',
            'items' => [
                ['product_id' => $bfx['productA']->id, 'quantity' => 2, 'selling_price' => '150.00'],
                ['product_id' => $bfx['productB']->id, 'quantity' => 2, 'selling_price' => '300.00'],
            ],
        ], 1);
        $bRetBatch = $bReturns->createSalesReturn($bOrder->id, [
            ['order_detail_id' => $bOrder->details[0]->id, 'quantity' => 1],
            ['order_detail_id' => $bOrder->details[1]->id, 'quantity' => 1],
        ], '2026-12-02', 1);
        $this->assertCount(2, $bRetBatch);
        $this->assertSame($bRetBatch[0]->return_number, $bRetBatch[1]->return_number);
    }

    /**
     * [NEW-03] 2-line same-SKU updateFullInvoice() keeps per-line return_quantity (0 and 3, NOT 3 and 3),
     * rejects duplicate/swapped detail_id, blocks deleting returned detail, and preserves Batch 1 NEW-16 COGS.
     */
    public function test_new03_update_full_invoice_per_detail_return_integrity_and_detail_id_guards_for_retail_and_battery(): void
    {
        foreach (['retail', 'battery'] as $mode) {
            $fx = $mode === 'retail' ? $this->seedRetailFixture() : $this->seedBatteryFixture();
            $sales = $mode === 'retail' ? app(RetailSalesService::class) : app(BatterySalesService::class);
            $returns = $mode === 'retail' ? app(RetailReturnService::class) : app(BatteryReturnService::class);

            $order = $sales->createOrder([
                'customer_id' => $fx['customerA']->id,
                'invoice_date' => '2026-12-01',
                'paid_amount' => '0.00',
                'items' => [
                    ['product_id' => $fx['productA']->id, 'quantity' => 5, 'selling_price' => '150.00'],
                    ['product_id' => $fx['productA']->id, 'quantity' => 5, 'selling_price' => '160.00'],
                ],
            ], 1);

            $line1 = $order->details[0];
            $line2 = $order->details[1];

            // Return 3 units on Line 2 ONLY (Line 1 stays ret=0, Line 2 becomes ret=3)
            $returns->createSalesReturn($order->id, [
                ['order_detail_id' => $line2->id, 'quantity' => 3],
            ], '2026-12-02', 1);

            // Re-save untouched (passing tampered 'price' = 1.00 to also prove Batch 1 NEW-16 COGS stays intact)
            $updated = $sales->updateFullInvoice($order->id, [
                'customer_id' => $fx['customerA']->id,
                'invoice_date' => '2026-12-01',
                'items' => [
                    ['id' => $line1->id, 'product_id' => $fx['productA']->id, 'quantity' => 5, 'selling_price' => '150.00', 'price' => '1.00'],
                    ['id' => $line2->id, 'product_id' => $fx['productA']->id, 'quantity' => 5, 'selling_price' => '160.00', 'price' => '1.00'],
                ],
            ], 1);

            $d1 = $updated->details->firstWhere('id', $line1->id);
            $d2 = $updated->details->firstWhere('id', $line2->id);
            $this->assertSame(0, (int) $d1->return_quantity, "{$mode}: Line 1 return_quantity must stay 0");
            $this->assertSame(3, (int) $d2->return_quantity, "{$mode}: Line 2 return_quantity must stay 3");
            $this->assertSame('100.00', (string) $d1->price, "{$mode}: NEW-16 historical COGS preserved");

            // Duplicate detail_id tampering MUST throw
            try {
                $sales->updateFullInvoice($order->id, [
                    'customer_id' => $fx['customerA']->id,
                    'invoice_date' => '2026-12-01',
                    'items' => [
                        ['id' => $line1->id, 'product_id' => $fx['productA']->id, 'quantity' => 5, 'selling_price' => '150.00'],
                        ['id' => $line1->id, 'product_id' => $fx['productA']->id, 'quantity' => 5, 'selling_price' => '160.00'],
                    ],
                ], 1);
                $this->fail("{$mode}: Expected duplicate detail_id to throw InvalidArgumentException");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Duplicate', $e->getMessage());
            }

            // Swapped product_id on existing detail_id MUST throw
            try {
                $sales->updateFullInvoice($order->id, [
                    'customer_id' => $fx['customerA']->id,
                    'invoice_date' => '2026-12-01',
                    'items' => [
                        ['id' => $line1->id, 'product_id' => $fx['productB']->id, 'quantity' => 5, 'selling_price' => '300.00'],
                        ['id' => $line2->id, 'product_id' => $fx['productA']->id, 'quantity' => 5, 'selling_price' => '160.00'],
                    ],
                ], 1);
                $this->fail("{$mode}: Expected swapped product_id on detail_id to throw InvalidArgumentException");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('different product', $e->getMessage());
            }

            // Removing Line 2 (which has returns) while keeping Line 1 with qty=10 MUST throw
            try {
                $sales->updateFullInvoice($order->id, [
                    'customer_id' => $fx['customerA']->id,
                    'invoice_date' => '2026-12-01',
                    'items' => [
                        ['id' => $line1->id, 'product_id' => $fx['productA']->id, 'quantity' => 10, 'selling_price' => '150.00'],
                    ],
                ], 1);
                $this->fail("{$mode}: Expected deleting returned detail to throw InvalidArgumentException");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('existing sales returns', $e->getMessage());
            }
        }
    }

    /**
     * [NEW-04] PurchaseService::update() preserves purchase_order_details PKs linked to purchase_returns,
     * preserves per-line return_quantity, and leaves cost_price unchanged on untouched duplicate-SKU save (5@100 + 5@200).
     */
    public function test_new04_purchase_update_preserves_detail_ids_return_qty_and_duplicate_sku_wac_for_retail_and_battery(): void
    {
        foreach (['retail', 'battery'] as $mode) {
            $fx = $mode === 'retail' ? $this->seedRetailFixture() : $this->seedBatteryFixture();
            $purchases = $mode === 'retail' ? app(RetailPurchaseService::class) : app(BatteryPurchaseService::class);
            $returns = $mode === 'retail' ? app(RetailReturnService::class) : app(BatteryReturnService::class);

            // Start productA from 0 stock so duplicate-SKU purchase sets exact WAC = (5*100 + 5*200)/10 = 150.00
            $fx['productA']->update(['quantity' => '0', 'cost_price' => '0.00']);

            $purchase = $purchases->create([
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-01',
                'paid_amount' => '0.00',
                'items' => [
                    ['product_id' => $fx['productA']->id, 'quantity' => 5, 'cost_price' => '100.00'],
                    ['product_id' => $fx['productA']->id, 'quantity' => 5, 'cost_price' => '200.00'],
                ],
            ], 1);

            $fx['productA']->refresh();
            $this->assertSame('10', (string) $fx['productA']->quantity);
            $this->assertSame('150.00', (string) $fx['productA']->cost_price);

            $d1 = $purchase->orderDetails[0];
            $d2 = $purchase->orderDetails[1];

            // Return 2 units on Line 2 ONLY
            $retRows = $returns->createPurchaseReturn($purchase->id, [
                ['purchase_order_detail_id' => $d2->id, 'quantity' => 2],
            ], '2026-12-02', 1);
            $retId = $retRows->first()->id;

            // Re-save untouched -> PKs preserved, purchase_returns link preserved, return_quantity = 0 & 2, cost_price unchanged (150.00)
            $updated = $purchases->update($purchase->id, [
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-01',
                'items' => [
                    ['id' => $d1->id, 'product_id' => $fx['productA']->id, 'quantity' => 5, 'cost_price' => '100.00'],
                    ['id' => $d2->id, 'product_id' => $fx['productA']->id, 'quantity' => 5, 'cost_price' => '200.00'],
                ],
            ], 1);

            $u1 = $updated->orderDetails->firstWhere('id', $d1->id);
            $u2 = $updated->orderDetails->firstWhere('id', $d2->id);
            $this->assertNotNull($u1, "{$mode}: Detail 1 PK must be preserved in-place");
            $this->assertNotNull($u2, "{$mode}: Detail 2 PK must be preserved in-place");
            $this->assertSame(0, (int) $u1->return_quantity);
            $this->assertSame(2, (int) $u2->return_quantity);

            $retFresh = $mode === 'retail'
                ? RetailPurchaseReturn::findOrFail($retId)
                : BatteryPurchaseReturn::findOrFail($retId);
            $this->assertSame($d2->id, (int) $retFresh->purchase_order_detail_id, "{$mode}: purchase_returns FK must remain intact");

            $fx['productA']->refresh();
            $this->assertSame('150.00', (string) $fx['productA']->cost_price, "{$mode}: untouched duplicate-SKU save must NOT drift WAC");

            // Attempting to remove returned detail d2 MUST throw
            try {
                $purchases->update($purchase->id, [
                    'supplier_id' => $fx['supplierA']->id,
                    'date' => '2026-12-01',
                    'items' => [
                        ['id' => $d1->id, 'product_id' => $fx['productA']->id, 'quantity' => 8, 'cost_price' => '100.00'],
                    ],
                ], 1);
                $this->fail("{$mode}: Expected removing returned purchase detail to throw");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('existing purchase returns', $e->getMessage());
            }
        }
    }

    /**
     * [NEW-05 & NEW-22] splitInvoice() rejects splits where combinedPayable < historicalPaid,
     * checks purchase_returns table directly, preserves original payment dates & transaction_id, and leaves zero 0.00 zombie rows.
     */
    public function test_new05_and_new22_split_invoice_blocks_cash_wipe_preserves_dates_txids_and_no_zombie_rows(): void
    {
        foreach (['retail', 'battery'] as $mode) {
            $fx = $mode === 'retail' ? $this->seedRetailFixture() : $this->seedBatteryFixture();
            $purchases = $mode === 'retail' ? app(RetailPurchaseService::class) : app(BatteryPurchaseService::class);

            $purchase = $purchases->create([
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-11-10',
                'paid_amount' => '600.00',
                'payment_method' => 'Bank',
                'transaction_id' => 'ORIG-TRX-999',
                'items' => [
                    ['product_id' => $fx['productA']->id, 'quantity' => 5, 'cost_price' => '100.00'], // 500
                    ['product_id' => $fx['productB']->id, 'quantity' => 5, 'cost_price' => '200.00'], // 1000
                ],
            ], 1);

            // Add a 2nd installment so we also test multi-payment reconciliation without zombie 0.00 rows
            $purchases->recordPayment($purchase->id, [
                'paid_amount' => '300.00',
                'discount_amount' => '0.00',
                'payment_method' => 'bKash',
                'transaction_id' => 'SECOND-TRX-888',
                'date' => '2026-11-15',
            ], 1);

            $d1 = $purchase->orderDetails[0];
            $d2 = $purchase->orderDetails[1];

            // 1. [NEW-05] 100% discount split makes combinedPayable = 0 < historicalPaid 900 -> MUST throw & preserve cash rows
            try {
                $purchases->splitInvoice($purchase->id, [$d2->id], [
                    'new_discount_type' => 'percent',
                    'new_discount_rate' => '100',
                    'original_discount_type' => 'percent',
                    'original_discount_rate' => '100',
                    'date' => '2026-12-01',
                ], 1);
                $this->fail("{$mode}: Expected splitInvoice with 100% discount below paid amount to throw");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('cannot be less than already paid', $e->getMessage());
            }

            $purchase->refresh();
            $this->assertSame('900.00', (string) $purchase->paid_amount);
            $this->assertCount(2, $purchase->paymentDetails);

            // 2. [NEW-22] Valid split preserves original payment date ('2026-11-10') and transaction_id ('ORIG-TRX-999'),
            //    and removes any 0.00 zombie payment rows (source keeps 300.00 out of first 600.00 row, so 2nd 300.00 row is deleted!)
            $newPurchase = $purchases->splitInvoice($purchase->id, [$d2->id], [
                'date' => '2026-12-05',
            ], 1);

            $purchase->refresh();
            // Source remSubtotal=500, New newSubtotal=1000 -> combined=1500, paid=900 -> newPaid=600, remPaid=300
            $this->assertSame('600.00', (string) $newPurchase->paid_amount);
            $this->assertSame('300.00', (string) $purchase->paid_amount);

            $newPay = $newPurchase->paymentDetails->first();
            $this->assertNotNull($newPay);
            $this->assertSame('2026-11-10', substr((string) $newPay->purchase_due_collection_date, 0, 10));
            $this->assertSame('ORIG-TRX-999', (string) $newPay->transaction_id);

            // Source payment details must have NO 0.00 zombie rows!
            $srcPayments = $purchase->paymentDetails()->get();
            $this->assertCount(1, $srcPayments, "{$mode}: Zero-amount second installment must be deleted, not left as zombie 0.00 row");
            $this->assertSame('300.00', (string) $srcPayments->first()->paid_amount);
            $this->assertSame('2026-11-10', substr((string) $srcPayments->first()->purchase_due_collection_date, 0, 10));
            $this->assertSame('ORIG-TRX-999', (string) $srcPayments->first()->transaction_id);

            // 3. [NEW-22] Direct purchase_returns table check blocks split even if detail.return_quantity is stale 0
            $pWithStaleRet = $purchases->create([
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-01',
                'paid_amount' => '0.00',
                'items' => [
                    ['product_id' => $fx['productA']->id, 'quantity' => 2, 'cost_price' => '100.00'],
                    ['product_id' => $fx['productB']->id, 'quantity' => 2, 'cost_price' => '200.00'],
                ],
            ], 1);
            $targetDet = $pWithStaleRet->orderDetails[1];
            $retClass = $mode === 'retail' ? RetailPurchaseReturn::class : BatteryPurchaseReturn::class;
            $retClass::create([
                'return_number' => '#STALE-RET-1',
                'purchase_id' => $pWithStaleRet->id,
                'purchase_order_detail_id' => $targetDet->id,
                'supplier_id' => $fx['supplierA']->id,
                'product_id' => $targetDet->product_id,
                'quantity' => 1,
                'unit_price' => '200.00',
                'amount' => '200.00',
                'discount_amount' => '0.00',
                'due_amount' => '200.00',
                'date' => '2026-12-02',
                'user_id' => 1,
            ]);

            try {
                $purchases->splitInvoice($pWithStaleRet->id, [$targetDet->id], ['date' => '2026-12-03'], 1);
                $this->fail("{$mode}: Expected splitInvoice to check purchase_returns table directly");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('already been returned', $e->getMessage());
            }
        }
    }

    /**
     * [NEW-06] updateFullInvoice() and PurchaseService::update() reject edits creating paid > netPayable
     * and unconditionally recompute payment_status when total increases or decreases.
     */
    public function test_new06_edits_block_overpayment_and_update_payment_status_for_retail_and_battery(): void
    {
        foreach (['retail', 'battery'] as $mode) {
            $fx = $mode === 'retail' ? $this->seedRetailFixture() : $this->seedBatteryFixture();
            $sales = $mode === 'retail' ? app(RetailSalesService::class) : app(BatterySalesService::class);
            $purchases = $mode === 'retail' ? app(RetailPurchaseService::class) : app(BatteryPurchaseService::class);

            // --- SALES ---
            // Create fully paid invoice: 4 * 150 = 600, paid = 600 -> status 'Paid'
            $order = $sales->createOrder([
                'customer_id' => $fx['customerA']->id,
                'invoice_date' => '2026-12-01',
                'paid_amount' => '600.00',
                'items' => [['product_id' => $fx['productA']->id, 'quantity' => 4, 'selling_price' => '150.00']],
            ], 1);
            $this->assertSame('Paid', $order->payments->first()->payment_status);

            // Lowering total below already paid (3 * 150 = 450 < 600) MUST throw
            try {
                $sales->updateFullInvoice($order->id, [
                    'customer_id' => $fx['customerA']->id,
                    'invoice_date' => '2026-12-01',
                    'paid_amount' => '600.00',
                    'items' => [['id' => $order->details->first()->id, 'product_id' => $fx['productA']->id, 'quantity' => 3, 'selling_price' => '150.00']],
                ], 1);
                $this->fail("{$mode}: Expected sales invoice edit with paid > netPayable to throw");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('cannot exceed', $e->getMessage());
            }

            // Increasing total (5 * 150 = 750) while keeping paid = 600 MUST flip payment_status Paid -> Partial Paid
            $incOrder = $sales->updateFullInvoice($order->id, [
                'customer_id' => $fx['customerA']->id,
                'invoice_date' => '2026-12-01',
                'paid_amount' => '600.00',
                'items' => [['id' => $order->details->first()->id, 'product_id' => $fx['productA']->id, 'quantity' => 5, 'selling_price' => '150.00']],
            ], 1);
            $this->assertSame('150.00', (string) $incOrder->due_amount);
            $this->assertSame('Partial Paid', $incOrder->payments->first()->payment_status);

            // Lowering back to 4 * 150 = 600 (paid stays 600) MUST flip Partial Paid -> Paid
            $decOrder = $sales->updateFullInvoice($order->id, [
                'customer_id' => $fx['customerA']->id,
                'invoice_date' => '2026-12-01',
                'paid_amount' => '600.00',
                'items' => [['id' => $incOrder->details->first()->id, 'product_id' => $fx['productA']->id, 'quantity' => 4, 'selling_price' => '150.00']],
            ], 1);
            $this->assertSame('0.00', (string) $decOrder->due_amount);
            $this->assertSame('Paid', $decOrder->payments->first()->payment_status);

            // --- PURCHASES ---
            // Create fully paid purchase: 4 * 100 = 400, paid = 400 -> status 'Fully Paid'
            $purchase = $purchases->create([
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-01',
                'paid_amount' => '400.00',
                'items' => [['product_id' => $fx['productA']->id, 'quantity' => 4, 'cost_price' => '100.00']],
            ], 1);
            $this->assertSame('Fully Paid', $purchase->paymentDetails->first()->payment_status);

            // Lowering total below paid (3 * 100 = 300 < 400) MUST throw
            try {
                $purchases->update($purchase->id, [
                    'supplier_id' => $fx['supplierA']->id,
                    'date' => '2026-12-01',
                    'paid_amount' => '400.00',
                    'items' => [['id' => $purchase->orderDetails->first()->id, 'product_id' => $fx['productA']->id, 'quantity' => 3, 'cost_price' => '100.00']],
                ], 1);
                $this->fail("{$mode}: Expected purchase edit with paid > netPayable to throw");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('cannot exceed', $e->getMessage());
            }

            // Increasing total (5 * 100 = 500) with paid = 400 MUST flip Fully Paid -> Partial Paid
            $incPur = $purchases->update($purchase->id, [
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-01',
                'paid_amount' => '400.00',
                'items' => [['id' => $purchase->orderDetails->first()->id, 'product_id' => $fx['productA']->id, 'quantity' => 5, 'cost_price' => '100.00']],
            ], 1);
            $this->assertSame('100.00', (string) $incPur->due_amount);
            $this->assertSame('Partial Paid', $incPur->paymentDetails->first()->payment_status);

            // Decreasing back to 4 * 100 = 400 (paid = 400) MUST flip Partial Paid -> Fully Paid
            $decPur = $purchases->update($purchase->id, [
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-01',
                'paid_amount' => '400.00',
                'items' => [['id' => $incPur->orderDetails->first()->id, 'product_id' => $fx['productA']->id, 'quantity' => 4, 'cost_price' => '100.00']],
            ], 1);
            $this->assertSame('0.00', (string) $decPur->due_amount);
            $this->assertSame('Fully Paid', $decPur->paymentDetails->first()->payment_status);
        }
    }

    /**
     * [NEW-18] Settlement discount on a percent-discounted purchase converts discount_type to 'fixed'
     * and clears discount_rate in BOTH recordPayment() and paySupplierDue() so subsequent update/split preserves it.
     */
    public function test_new18_settlement_discount_converts_percent_purchase_to_fixed_for_retail_and_battery(): void
    {
        foreach (['retail', 'battery'] as $mode) {
            $fx = $mode === 'retail' ? $this->seedRetailFixture() : $this->seedBatteryFixture();
            $purchases = $mode === 'retail' ? app(RetailPurchaseService::class) : app(BatteryPurchaseService::class);
            $dueService = $mode === 'retail' ? app(RetailDueCollectionService::class) : app(BatteryDueCollectionService::class);

            // Case A: via recordPayment()
            $p1 = $purchases->create([
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-01',
                'discount_type' => 'percent',
                'discount_rate' => '10', // 10% of 1000 = 100
                'paid_amount' => '400.00',
                'items' => [['product_id' => $fx['productA']->id, 'quantity' => 10, 'cost_price' => '100.00']],
            ], 1);
            $this->assertSame('percent', $p1->discount_type);
            $this->assertSame('500.00', (string) $p1->due_amount);

            $purchases->recordPayment($p1->id, [
                'paid_amount' => '450.00',
                'discount_amount' => '50.00',
                'date' => '2026-12-02',
            ], 1);

            $p1->refresh();
            $this->assertSame('fixed', $p1->discount_type);
            $this->assertNull($p1->discount_rate);
            $this->assertSame('150.00', (string) $p1->discount_amount);
            $this->assertSame('0.00', (string) $p1->due_amount);

            // Subsequent update keeping discount_amount = 150 preserves exact 0.00 due (never resets to 10% = 100!)
            $p1Updated = $purchases->update($p1->id, [
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-01',
                'discount_type' => $p1->discount_type,
                'discount_amount' => $p1->discount_amount,
                'items' => [['id' => $p1->orderDetails->first()->id, 'product_id' => $fx['productA']->id, 'quantity' => 10, 'cost_price' => '100.00']],
            ], 1);
            $this->assertSame('150.00', (string) $p1Updated->discount_amount);
            $this->assertSame('0.00', (string) $p1Updated->due_amount);

            // Case B: via paySupplierDue() FIFO
            $p2 = $purchases->create([
                'supplier_id' => $fx['supplierB']->id,
                'date' => '2026-12-01',
                'discount_type' => 'percent',
                'discount_rate' => '10', // 10% of 1000 = 100, due = 900
                'paid_amount' => '0.00',
                'items' => [['product_id' => $fx['productA']->id, 'quantity' => 10, 'cost_price' => '100.00']],
            ], 1);

            $dueService->paySupplierDue($fx['supplierB']->id, [
                'paid_amount' => '800.00',
                'discount_amount' => '100.00',
                'date' => '2026-12-03',
                'collection_type' => 'purchase',
            ], 1);

            $p2->refresh();
            $this->assertSame('fixed', $p2->discount_type);
            $this->assertNull($p2->discount_rate);
            $this->assertSame('200.00', (string) $p2->discount_amount);
            $this->assertSame('0.00', (string) $p2->due_amount);
        }
    }

    /**
     * [NEW-19] createPurchaseReturn() on a 10%-discounted purchase reverses proportional discount
     * and deducts net return (450.00, NOT 500.00) from supplier payable, plus cross-checks purchase_returns table.
     */
    public function test_new19_purchase_return_reverses_proportional_discount_and_crosschecks_table_for_retail_and_battery(): void
    {
        foreach (['retail', 'battery'] as $mode) {
            $fx = $mode === 'retail' ? $this->seedRetailFixture() : $this->seedBatteryFixture();
            $purchases = $mode === 'retail' ? app(RetailPurchaseService::class) : app(BatteryPurchaseService::class);
            $returns = $mode === 'retail' ? app(RetailReturnService::class) : app(BatteryReturnService::class);

            // 10 units @ 100 = 1000, 10% discount = 100 -> net = 900, unpaid due = 900
            $purchase = $purchases->create([
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-01',
                'discount_type' => 'percent',
                'discount_rate' => '10',
                'paid_amount' => '0.00',
                'items' => [['product_id' => $fx['productA']->id, 'quantity' => 10, 'cost_price' => '100.00']],
            ], 1);
            $this->assertSame('900.00', (string) $purchase->due_amount);

            $detail = $purchase->orderDetails->first();

            // Return 5 units -> gross 500, proportional discount 50, net credit 450 -> due drops 900 -> 450
            $retBatch1 = $returns->createPurchaseReturn($purchase->id, [
                ['purchase_order_detail_id' => $detail->id, 'quantity' => 5],
            ], '2026-12-02', 1);

            $retRow = $retBatch1->first();
            $purchase->refresh();
            $this->assertSame('500.00', (string) $retRow->amount);
            $this->assertSame('50.00', (string) $retRow->discount_amount);
            $this->assertSame('450.00', (string) $retRow->due_amount);
            $this->assertSame('450.00', (string) $purchase->return_adjustment_amount);
            $this->assertSame('450.00', (string) $purchase->due_amount);
            $this->assertSame('450.00', (string) $purchase->purchase_payable_amount);

            // Simulate stale detail.return_quantity = 0: cross-check against purchase_returns table MUST still block returning 6 units!
            $detail->update(['return_quantity' => 0]);
            try {
                $returns->createPurchaseReturn($purchase->id, [
                    ['purchase_order_detail_id' => $detail->id, 'quantity' => 6],
                ], '2026-12-03', 1);
                $this->fail("{$mode}: Expected purchase_returns table cross-check to block over-return");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('only 5 returnable', $e->getMessage());
            }

            // Returning the exact remaining 5 units brings due to 0.00 and discount returned to 100.00
            $retBatch2 = $returns->createPurchaseReturn($purchase->id, [
                ['purchase_order_detail_id' => $detail->id, 'quantity' => 5],
            ], '2026-12-03', 1);
            $purchase->refresh();
            $this->assertSame('50.00', (string) $retBatch2->first()->discount_amount);
            $this->assertSame('450.00', (string) $retBatch2->first()->due_amount);
            $this->assertSame('0.00', (string) $purchase->due_amount);
            $this->assertSame('900.00', (string) $purchase->return_adjustment_amount);
        }
    }

    /**
     * [NEW-20] Editing cost (100 -> 120) on a 10-unit purchase after selling 9 units produces WAC 120.00 (NOT 300.00);
     * removing a line falls back to latest remaining purchase cost; deleting a purchase after partial sales avoids blowup;
     * pre-existing negative stock (-1) does not crash or create negative WAC.
     */
    public function test_new20_wac_partial_sales_removed_line_fallback_and_negative_stock_guard_for_retail_and_battery(): void
    {
        foreach (['retail', 'battery'] as $mode) {
            $fx = $mode === 'retail' ? $this->seedRetailFixture() : $this->seedBatteryFixture();
            $purchases = $mode === 'retail' ? app(RetailPurchaseService::class) : app(BatteryPurchaseService::class);
            $sales = $mode === 'retail' ? app(RetailSalesService::class) : app(BatterySalesService::class);

            // 1. Partial-sales pure cost correction: start at 0 -> buy 10 @ 100 -> sell 9 (stock=1) -> edit cost 100 -> 120
            $fx['productA']->update(['quantity' => '0', 'cost_price' => '0.00']);
            $p1 = $purchases->create([
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-01',
                'paid_amount' => '0.00',
                'items' => [['product_id' => $fx['productA']->id, 'quantity' => 10, 'cost_price' => '100.00']],
            ], 1);

            $sales->createOrder([
                'customer_id' => $fx['customerA']->id,
                'invoice_date' => '2026-12-02',
                'paid_amount' => '0.00',
                'items' => [['product_id' => $fx['productA']->id, 'quantity' => 9, 'selling_price' => '150.00']],
            ], 1);

            $fx['productA']->refresh();
            $this->assertSame('1', (string) $fx['productA']->quantity);

            $purchases->update($p1->id, [
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-01',
                'items' => [['id' => $p1->orderDetails->first()->id, 'product_id' => $fx['productA']->id, 'quantity' => 10, 'cost_price' => '120.00']],
            ], 1);

            $fx['productA']->refresh();
            $this->assertSame('1', (string) $fx['productA']->quantity);
            $this->assertSame('120.00', (string) $fx['productA']->cost_price, "{$mode}: Partial-sale cost edit must yield 120.00, NOT 300.00");

            // 2. Removing a product line during purchase update falls back to latest remaining purchase cost
            $fx['productB']->update(['quantity' => '0', 'cost_price' => '0.00']);
            $pBase = $purchases->create([
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-01',
                'paid_amount' => '0.00',
                'items' => [['product_id' => $fx['productB']->id, 'quantity' => 2, 'cost_price' => '210.00']],
            ], 1);
            // Sell those 2 units so stock returns to 0
            $sales->createOrder([
                'customer_id' => $fx['customerA']->id,
                'invoice_date' => '2026-12-02',
                'paid_amount' => '0.00',
                'items' => [['product_id' => $fx['productB']->id, 'quantity' => 2, 'selling_price' => '300.00']],
            ], 1);

            $pMulti = $purchases->create([
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-03',
                'paid_amount' => '0.00',
                'items' => [
                    ['product_id' => $fx['productA']->id, 'quantity' => 2, 'cost_price' => '120.00'],
                    ['product_id' => $fx['productB']->id, 'quantity' => 3, 'cost_price' => '290.00'],
                ],
            ], 1);
            $this->assertSame('290.00', (string) $fx['productB']->fresh()->cost_price);

            // Remove productB line completely from pMulti -> stock goes 3 -> 0, cost falls back to pBase's 210.00!
            $purchases->update($pMulti->id, [
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-03',
                'items' => [
                    ['id' => $pMulti->orderDetails[0]->id, 'product_id' => $fx['productA']->id, 'quantity' => 2, 'cost_price' => '120.00'],
                ],
            ], 1);
            $fx['productB']->refresh();
            $this->assertSame('0', (string) $fx['productB']->quantity);
            $this->assertSame('210.00', (string) $fx['productB']->cost_price, "{$mode}: Removed line must fall back to latest remaining purchase cost (210.00)");

            // 3. Delete blowup guard: buy 10@100 + 10@200 (20@150), sell 8 (12@150), delete 10@100 -> must NOT blow up to 400.00!
            $fx['productB']->update(['quantity' => '0', 'cost_price' => '0.00']);
            $pDelTarget = $purchases->create([
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-04',
                'paid_amount' => '0.00',
                'items' => [['product_id' => $fx['productB']->id, 'quantity' => 10, 'cost_price' => '100.00']],
            ], 1);
            $purchases->create([
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-05',
                'paid_amount' => '0.00',
                'items' => [['product_id' => $fx['productB']->id, 'quantity' => 10, 'cost_price' => '200.00']],
            ], 1);
            $sales->createOrder([
                'customer_id' => $fx['customerA']->id,
                'invoice_date' => '2026-12-06',
                'paid_amount' => '0.00',
                'items' => [['product_id' => $fx['productB']->id, 'quantity' => 8, 'selling_price' => '300.00']],
            ], 1);
            $purchases->delete($pDelTarget->id);
            $fx['productB']->refresh();
            $this->assertSame('2', (string) $fx['productB']->quantity);
            $this->assertSame('200.00', (string) $fx['productB']->cost_price, "{$mode}: Deleting purchase after partial sales must fall back to 200.00, NOT blow up to 400.00");

            // 4. Negative stock guard (-1 like live products #779/#802)
            $fx['productB']->update(['quantity' => '-1', 'cost_price' => '180.00']);
            $pNeg = $purchases->create([
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-07',
                'paid_amount' => '0.00',
                'items' => [['product_id' => $fx['productB']->id, 'quantity' => 5, 'cost_price' => '220.00']],
            ], 1);
            $fx['productB']->refresh();
            $this->assertSame('4', (string) $fx['productB']->quantity);
            $this->assertSame('220.00', (string) $fx['productB']->cost_price);

            // Force negative again before update to prove applyPurchaseValueDelta never produces negative WAC
            $fx['productB']->update(['quantity' => '-1', 'cost_price' => '220.00']);
            $purchases->update($pNeg->id, [
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-07',
                'items' => [['id' => $pNeg->orderDetails->first()->id, 'product_id' => $fx['productB']->id, 'quantity' => 6, 'cost_price' => '230.00']],
            ], 1);
            $fx['productB']->refresh();
            $this->assertSame('0', (string) $fx['productB']->quantity);
            $this->assertSame('230.00', (string) $fx['productB']->cost_price);
        }
    }

    /**
     * [NEW-21] Livewire openEdit() loads payments->sum('paid_amount') on drifted Order #56-style records
     * without overwriting historical cash receipts, and updateFullInvoice() guards Order #83-style legacy duplicate discount.
     */
    public function test_new21_legacy_drifted_paid_amount_and_duplicate_single_payment_discount_protection(): void
    {
        $admin = $this->makeAdminUser();
        $this->actingAs($admin);

        // 1. Retail Order #56 style: orders.paid_amount = 1480.00, order_payment_details.paid_amount = 1740.00
        $rfx = $this->seedRetailFixture();
        $rSales = app(RetailSalesService::class);
        $rOrder = $rSales->createOrder([
            'customer_id' => $rfx['customerA']->id,
            'invoice_date' => '2026-12-01',
            'paid_amount' => '1740.00',
            'items' => [['product_id' => $rfx['productA']->id, 'quantity' => 10, 'selling_price' => '200.00']], // 2000
        ], $admin->id);
        // Simulate legacy header drift: orders.paid_amount = 1480.00 while payment row still has 1740.00
        DB::table('orders')->where('id', $rOrder->id)->update(['paid_amount' => '1480.00', 'due_amount' => '260.00']);

        Livewire::test(RetailInvoiceList::class)
            ->call('openEdit', $rOrder->id)
            ->assertSet('editPaidAmount', '1740.00')
            ->set('editNote', 'Updated note only')
            ->call('submitFullEdit');

        $rOrder->refresh();
        $this->assertSame('1740.00', (string) $rOrder->paid_amount);
        $this->assertSame('1740.00', (string) $rOrder->payments()->sum('paid_amount'));
        $this->assertSame('260.00', (string) $rOrder->due_amount);

        // 2. Battery Order #56 style
        $bfx = $this->seedBatteryFixture();
        $bSales = app(BatterySalesService::class);
        $bOrder = $bSales->createOrder([
            'customer_id' => $bfx['customerA']->id,
            'invoice_date' => '2026-12-01',
            'paid_amount' => '1740.00',
            'items' => [['product_id' => $bfx['productA']->id, 'quantity' => 10, 'selling_price' => '200.00']],
        ], $admin->id);
        DB::table('battery_orders')->where('id', $bOrder->id)->update(['paid_amount' => '1480.00', 'due_amount' => '260.00']);

        Livewire::test(BatteryInvoiceList::class)
            ->call('openEdit', $bOrder->id)
            ->assertSet('editPaidAmount', '1740.00')
            ->set('editNote', 'Updated battery note')
            ->call('submitFullEdit');

        $bOrder->refresh();
        $this->assertSame('1740.00', (string) $bOrder->paid_amount);
        $this->assertSame('1740.00', (string) $bOrder->payments()->sum('paid_amount'));
        $this->assertSame('260.00', (string) $bOrder->due_amount);

        // 3. Legacy Order #83/#100 style: single payment row duplicates orders.discount_amount = 100.00
        foreach (['retail', 'battery'] as $mode) {
            $fx = $mode === 'retail' ? $rfx : $bfx;
            $salesSvc = $mode === 'retail' ? $rSales : $bSales;

            $dupDiscOrder = $salesSvc->createOrder([
                'customer_id' => $fx['customerA']->id,
                'invoice_date' => '2026-12-01',
                'discount_type' => 'fixed',
                'discount_amount' => '100.00',
                'paid_amount' => '500.00',
                'items' => [['product_id' => $fx['productB']->id, 'quantity' => 4, 'selling_price' => '250.00']], // sub=1000, disc=100, net=900, paid=500, due=400
            ], $admin->id);

            // Duplicate orders.discount_amount onto the single payment row (simulating live Orders #83 & #100)
            $dupDiscOrder->payments->first()->update(['discount_amount' => '100.00']);

            $edited = $salesSvc->updateFullInvoice($dupDiscOrder->id, [
                'customer_id' => $fx['customerA']->id,
                'invoice_date' => '2026-12-01',
                'discount_type' => 'fixed',
                'discount_amount' => '100.00',
                'paid_amount' => '500.00',
                'order_note' => 'Note edit on #83 style',
                'items' => [['id' => $dupDiscOrder->details->first()->id, 'product_id' => $fx['productB']->id, 'quantity' => 4, 'selling_price' => '250.00']],
            ], $admin->id);

            // Due MUST stay 400.00 (NOT double-subtracted to 300.00!)
            $this->assertSame('400.00', (string) $edited->due_amount, "{$mode}: Legacy #83 duplicate payment discount must NOT be double-subtracted");
        }

        // 4. Verify RetailPurchaseList & BatteryPurchaseList openEdit() include detail 'id' and load authoritative paid_amount
        $rPurchases = app(RetailPurchaseService::class);
        $rp = $rPurchases->create([
            'supplier_id' => $rfx['supplierA']->id,
            'date' => '2026-12-01',
            'paid_amount' => '300.00',
            'items' => [['product_id' => $rfx['productA']->id, 'quantity' => 4, 'cost_price' => '100.00']],
        ], $admin->id);
        $rComp = Livewire::test(RetailPurchaseList::class)->call('openEdit', $rp->id);
        $this->assertSame($rp->orderDetails->first()->id, $rComp->get('items')[0]['id']);
        $this->assertSame('300.00', $rComp->get('paid_amount'));

        $bPurchases = app(BatteryPurchaseService::class);
        $bp = $bPurchases->create([
            'supplier_id' => $bfx['supplierA']->id,
            'date' => '2026-12-01',
            'paid_amount' => '300.00',
            'items' => [['product_id' => $bfx['productA']->id, 'quantity' => 4, 'cost_price' => '100.00']],
        ], $admin->id);
        $bComp = Livewire::test(BatteryPurchaseList::class)->call('openEdit', $bp->id);
        $this->assertSame($bp->orderDetails->first()->id, $bComp->get('items')[0]['id']);
        $this->assertSame('300.00', $bComp->get('paid_amount'));
    }

    /**
     * [NEW-22] Purchase::delete() blocks deleting a credit purchase paid later via FIFO (preserving attachment on rollback),
     * and party reassignment on an invoice or purchase with returns is blocked cleanly.
     */
    public function test_new22_purchase_delete_blocks_fifo_settled_purchase_and_party_change_blocked_with_returns(): void
    {
        foreach (['retail', 'battery'] as $mode) {
            $fx = $mode === 'retail' ? $this->seedRetailFixture() : $this->seedBatteryFixture();
            $purchases = $mode === 'retail' ? app(RetailPurchaseService::class) : app(BatteryPurchaseService::class);
            $sales = $mode === 'retail' ? app(RetailSalesService::class) : app(BatterySalesService::class);
            $returns = $mode === 'retail' ? app(RetailReturnService::class) : app(BatteryReturnService::class);
            $dueService = $mode === 'retail' ? app(RetailDueCollectionService::class) : app(BatteryDueCollectionService::class);

            // 1. Credit purchase on 2026-12-01 paid later on 2026-12-05 via FIFO -> delete() MUST throw
            $creditPurchase = $purchases->create([
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-01',
                'paid_amount' => '0.00',
                'items' => [['product_id' => $fx['productA']->id, 'quantity' => 5, 'cost_price' => '100.00']],
            ], 1);

            $dueService->paySupplierDue($fx['supplierA']->id, [
                'paid_amount' => '200.00',
                'date' => '2026-12-05',
                'collection_type' => 'purchase',
            ], 1);

            try {
                $purchases->delete($creditPurchase->id);
                $this->fail("{$mode}: Expected deleting FIFO-settled credit purchase to throw InvalidArgumentException");
            } catch (InvalidArgumentException $e) {
                $this->assertMatchesRegularExpression('/different from purchase date|FIFO/i', $e->getMessage());
            }

            // 2. Party reassignment on sales invoice WITH returns MUST throw
            $order = $sales->createOrder([
                'customer_id' => $fx['customerA']->id,
                'invoice_date' => '2026-12-01',
                'paid_amount' => '0.00',
                'items' => [['product_id' => $fx['productA']->id, 'quantity' => 3, 'selling_price' => '150.00']],
            ], 1);
            $returns->createSalesReturn($order->id, [
                ['order_detail_id' => $order->details->first()->id, 'quantity' => 1],
            ], '2026-12-02', 1);

            try {
                $sales->updateFullInvoice($order->id, [
                    'customer_id' => $fx['customerB']->id,
                    'invoice_date' => '2026-12-01',
                    'items' => [['id' => $order->details->first()->id, 'product_id' => $fx['productA']->id, 'quantity' => 3, 'selling_price' => '150.00']],
                ], 1);
                $this->fail("{$mode}: Expected customer reassignment with sales returns to throw");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('returns exist', $e->getMessage());
            }

            // 3. Party reassignment on purchase WITH returns MUST throw
            $pRet = $purchases->create([
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-01',
                'paid_amount' => '0.00',
                'items' => [['product_id' => $fx['productB']->id, 'quantity' => 4, 'cost_price' => '200.00']],
            ], 1);
            $returns->createPurchaseReturn($pRet->id, [
                ['purchase_order_detail_id' => $pRet->orderDetails->first()->id, 'quantity' => 1],
            ], '2026-12-02', 1);

            try {
                $purchases->update($pRet->id, [
                    'supplier_id' => $fx['supplierB']->id,
                    'date' => '2026-12-01',
                    'items' => [['id' => $pRet->orderDetails->first()->id, 'product_id' => $fx['productB']->id, 'quantity' => 4, 'cost_price' => '200.00']],
                ], 1);
                $this->fail("{$mode}: Expected supplier reassignment with purchase returns to throw");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('returns exist', $e->getMessage());
            }

            // 4. Party reassignment WITHOUT returns succeeds cleanly (locking both parties in id ASC order)
            $pClean = $purchases->create([
                'supplier_id' => $fx['supplierB']->id,
                'date' => '2026-12-01',
                'paid_amount' => '0.00',
                'items' => [['product_id' => $fx['productB']->id, 'quantity' => 2, 'cost_price' => '200.00']],
            ], 1);
            $pMoved = $purchases->update($pClean->id, [
                'supplier_id' => $fx['supplierA']->id,
                'date' => '2026-12-01',
                'items' => [['id' => $pClean->orderDetails->first()->id, 'product_id' => $fx['productB']->id, 'quantity' => 2, 'cost_price' => '200.00']],
            ], 1);
            $this->assertSame($fx['supplierA']->id, (int) $pMoved->supplier_id);
        }
    }
}
