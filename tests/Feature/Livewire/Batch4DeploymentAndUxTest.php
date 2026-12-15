<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Battery\Catalog\BatteryBarcodePrint;
use App\Livewire\Battery\Customer\BatteryCustomerProfile;
use App\Livewire\Battery\Invoice\BatteryInvoiceList;
use App\Livewire\Battery\Pos\BatteryPosTerminal;
use App\Livewire\Battery\Purchase\BatteryPurchaseList;
use App\Livewire\Battery\Returns\BatteryReturnManagement;
use App\Livewire\Retail\Catalog\RetailBarcodePrint;
use App\Livewire\Retail\Customer\RetailCustomerProfile;
use App\Livewire\Retail\Invoice\RetailInvoiceList;
use App\Livewire\Retail\Pos\RetailPosTerminal;
use App\Livewire\Retail\Purchase\RetailPurchaseList;
use App\Livewire\Retail\Report\RetailSalesReport;
use App\Livewire\Retail\Returns\RetailReturnManagement;
use App\Livewire\Shared\Layout\NotificationBell;
use App\Models\Battery\BatteryBrand;
use App\Models\Battery\BatteryCategory;
use App\Models\Battery\BatteryCustomer;
use App\Models\Battery\BatteryOrder;
use App\Models\Battery\BatteryProduct;
use App\Models\Battery\BatteryProductReturn;
use App\Models\Battery\BatteryPurchaseReturn;
use App\Models\Battery\BatterySupplier;
use App\Models\Battery\BatteryUnit;
use App\Models\Retail\RetailBrand;
use App\Models\Retail\RetailCategory;
use App\Models\Retail\RetailCustomer;
use App\Models\Retail\RetailOrder;
use App\Models\Retail\RetailProduct;
use App\Models\Retail\RetailProductReturn;
use App\Models\Retail\RetailPurchaseReturn;
use App\Models\Retail\RetailSupplier;
use App\Models\Retail\RetailUnit;
use App\Models\Shared\User;
use App\Services\Battery\BatteryPurchaseService;
use App\Services\Battery\BatterySalesService;
use App\Services\Battery\BatteryStockService;
use App\Services\Retail\RetailPurchaseService;
use App\Services\Retail\RetailSalesService;
use App\Services\Retail\RetailStockService;
use App\Services\Shared\SafeImageUploadService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class Batch4DeploymentAndUxTest extends TestCase
{
    use DatabaseTransactions;

    private function makeUser(string $role, array $permissions = []): User
    {
        return User::create([
            'name' => 'B4 ' . ucfirst($role),
            'email' => 'b4-' . $role . '-' . uniqid() . '@marss.test',
            'password' => Hash::make('Secret#12345'),
            'role' => $role,
            'status' => 'approved',
            'permissions' => $permissions,
        ]);
    }

    private function seedRetailFixture(): array
    {
        $brand = RetailBrand::create(['name' => 'B4 Retail Brand', 'status' => 'Active', 'user_id' => 1]);
        $category = RetailCategory::create(['category_name' => 'B4 Retail Cat', 'status' => 'Active', 'user_id' => 1]);
        $unit = RetailUnit::first() ?? RetailUnit::create(['unit_name' => 'Pcs', 'status' => 'active', 'user_id' => 1]);

        $product = RetailProduct::create([
            'product_name' => 'B4 Retail Item',
            'quantity' => '20',
            'cost_price' => '80.00',
            'sell_price' => '100.00',
            'status' => 'Available',
            'product_code' => json_encode(['B4-R-01']),
            'brand_id' => $brand->id,
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'user_id' => 1,
        ]);

        $customerA = RetailCustomer::create([
            'customer_id' => 'CUS-B4-A',
            'customer_name' => 'B4 Retail Customer Alpha',
            'mobile' => '01750000001',
            'previous_due_amount' => '0.00',
            'user_id' => 1,
        ]);

        $customerB = RetailCustomer::create([
            'customer_id' => 'CUS-B4-B',
            'customer_name' => 'B4 Retail Customer Beta',
            'mobile' => '01750000002',
            'previous_due_amount' => '0.00',
            'user_id' => 1,
        ]);

        $supplierA = RetailSupplier::create([
            'supplier_id' => 'SUP-B4-A',
            'name' => 'B4 Retail Supplier Alpha',
            'company' => 'Alpha Ltd',
            'mobile' => '01750000003',
            'address' => 'Dhaka',
            'purchase_payable_amount' => '0.00',
            'status' => 'Active',
            'user_id' => 1,
        ]);

        $supplierB = RetailSupplier::create([
            'supplier_id' => 'SUP-B4-B',
            'name' => 'B4 Retail Supplier Beta',
            'company' => 'Beta Ltd',
            'mobile' => '01750000004',
            'address' => 'Pabna',
            'purchase_payable_amount' => '0.00',
            'status' => 'Active',
            'user_id' => 1,
        ]);

        return compact('brand', 'category', 'unit', 'product', 'customerA', 'customerB', 'supplierA', 'supplierB');
    }

    private function seedBatteryFixture(): array
    {
        $brand = BatteryBrand::create(['name' => 'B4 Battery Brand', 'user_id' => 1]);
        $category = BatteryCategory::create(['name' => 'B4 Battery Cat', 'user_id' => 1]);
        $unit = BatteryUnit::create(['unit_name' => 'BatUniqueUnit', 'user_id' => 1]);

        $product = BatteryProduct::create([
            'product_name' => 'B4 Battery 12V',
            'quantity' => '20',
            'cost_price' => '80.00',
            'sell_price' => '100.00',
            'status' => 'Available',
            'product_code' => ['B4-B-01'],
            'brand_id' => $brand->id,
            'category_id' => $category->id,
            'unit_id' => $unit->id,
            'user_id' => 1,
        ]);

        $customerA = BatteryCustomer::create([
            'customer_id' => 'BCUS-B4-A',
            'customer_name' => 'B4 Battery Customer Alpha',
            'mobile' => '01850000001',
            'previous_due_amount' => '0.00',
            'user_id' => 1,
        ]);

        $customerB = BatteryCustomer::create([
            'customer_id' => 'BCUS-B4-B',
            'customer_name' => 'B4 Battery Customer Beta',
            'mobile' => '01850000002',
            'previous_due_amount' => '0.00',
            'user_id' => 1,
        ]);

        $supplierA = BatterySupplier::create([
            'supplier_id' => 'BSUP-B4-A',
            'name' => 'B4 Battery Supplier Alpha',
            'company' => 'Hamko Alpha',
            'mobile' => '01850000003',
            'address' => 'Dhaka',
            'purchase_payable_amount' => '0.00',
            'user_id' => 1,
        ]);

        $supplierB = BatterySupplier::create([
            'supplier_id' => 'BSUP-B4-B',
            'name' => 'B4 Battery Supplier Beta',
            'company' => 'Hamko Beta',
            'mobile' => '01850000004',
            'address' => 'Pabna',
            'purchase_payable_amount' => '0.00',
            'user_id' => 1,
        ]);

        return compact('brand', 'category', 'unit', 'product', 'customerA', 'customerB', 'supplierA', 'supplierB');
    }

    /**
     * [NEW-28] POS percentage discount + delivery_charge + exchange_amount matches 1:1 between preview & createOrder()
     * with zero phantom due, and POS-only cashier can print invoice without 403.
     */
    public function test_new28_pos_percent_discount_delivery_and_exchange_match_and_pos_cashier_can_print(): void
    {
        $cashier = $this->makeUser('cashier', [
            'pos_terminal' => true,
            'invoice_list' => false,
        ]);
        $this->actingAs($cashier);

        // --- RETAIL POS ---
        $rfx = $this->seedRetailFixture();
        $rComp = Livewire::test(RetailPosTerminal::class)
            ->call('selectCustomer', $rfx['customerA']->id)
            ->call('addToCart', $rfx['product']->id)
            ->set('cart.0.quantity', 10) // 10 * 100 = 1000.00
            ->set('discount_type', 'percent')
            ->set('discount_value', '10') // 10% strictly on itemsTotal (1000) = 100.00 (NOT on 1050!)
            ->set('delivery_charge', '50')
            ->set('exchange_amount', '200') // Net = 1000 - 100 + 50 - 200 = 750.00
            ->call('payExact');

        $this->assertSame('1000.00', $rComp->instance()->itemsTotal());
        $this->assertSame('100.00', $rComp->instance()->discountAmount());
        $this->assertSame('750.00', $rComp->instance()->netPayable());
        $this->assertSame('750.00', $rComp->get('paid_amount'));
        $this->assertSame('0.00', $rComp->instance()->dueAmount());

        $rComp->call('completeSale');
        $rOrder = RetailOrder::where('customer_id', $rfx['customerA']->id)->latest('id')->firstOrFail();

        $this->assertSame('1000.00', (string) $rOrder->sub_total);
        $this->assertSame('300.00', (string) $rOrder->discount_amount); // 100 base + 200 exchange
        $this->assertSame('fixed', (string) $rOrder->discount_type);
        $this->assertSame('50.00', (string) $rOrder->delivery_charge);
        $this->assertSame('750.00', (string) $rOrder->paid_amount);
        $this->assertSame('0.00', (string) $rOrder->due_amount);

        // Cashier with pos_terminal=true, invoice_list=false MUST NOT get 403 on invoice print or latest receipt
        $this->get(route('retail.invoice.show', $rOrder->id))->assertOk();
        $this->get(route('retail.invoice.receipt'))->assertOk();
        $this->get(route('retail.invoices'))->assertForbidden();

        // --- BATTERY POS ---
        $bfx = $this->seedBatteryFixture();
        $bComp = Livewire::test(BatteryPosTerminal::class)
            ->call('selectCustomer', $bfx['customerA']->id)
            ->call('addToCart', $bfx['product']->id)
            ->set('cart.0.quantity', 10)
            ->set('discount_type', 'percent')
            ->set('discount_value', '10')
            ->set('delivery_charge', '50')
            ->set('exchange_amount', '200')
            ->call('payExact');

        $this->assertSame('1000.00', $bComp->instance()->itemsTotal());
        $this->assertSame('100.00', $bComp->instance()->discountAmount());
        $this->assertSame('750.00', $bComp->instance()->netPayable());
        $this->assertSame('750.00', $bComp->get('paid_amount'));

        $bComp->call('completeSale');
        $bOrder = BatteryOrder::where('customer_id', $bfx['customerA']->id)->latest('id')->firstOrFail();

        $this->assertSame('1000.00', (string) $bOrder->sub_total);
        $this->assertSame('300.00', (string) $bOrder->discount_amount);
        $this->assertSame('50.00', (string) $bOrder->delivery_charge);
        $this->assertSame('750.00', (string) $bOrder->paid_amount);
        $this->assertSame('0.00', (string) $bOrder->due_amount);

        $this->get(route('battery.invoice.show', $bOrder->id))->assertOk();
        $this->get(route('battery.invoice.receipt'))->assertOk();
        $this->get(route('battery.invoices'))->assertForbidden();
    }

    /**
     * [NEW-29] Null/empty return_number does not leak other customers' returns; printed invoice includes delivery_charge;
     * Retail purchase/return prints use Retail tagline; latestReceipt() scopes to current cashier;
     * Customer profile renders img_url; Battery POS unit dropdown renders unit_name.
     */
    public function test_new29_print_controllers_return_isolation_delivery_tagline_receipt_scope_and_views(): void
    {
        $admin = $this->makeUser('admin');
        $this->actingAs($admin);

        $rfx = $this->seedRetailFixture();
        $bfx = $this->seedBatteryFixture();
        $rSales = app(RetailSalesService::class);
        $bSales = app(BatterySalesService::class);
        $rPurchases = app(RetailPurchaseService::class);
        $bPurchases = app(BatteryPurchaseService::class);

        // 1. Null/empty return_number isolation in PrintController & openSummary() (Retail & Battery)
        $rOrderA = $rSales->createOrder([
            'customer_id' => $rfx['customerA']->id,
            'invoice_date' => '2026-12-01',
            'delivery_charge' => '80.00',
            'discount_type' => 'fixed',
            'discount_amount' => '20.00',
            'paid_amount' => '300.00', // sub=500, disc=20, del=80 -> net=560, paid=300, due=260
            'items' => [['product_id' => $rfx['product']->id, 'quantity' => 5, 'selling_price' => '100.00']],
        ], $admin->id);
        $rOrderB = $rSales->createOrder([
            'customer_id' => $rfx['customerB']->id,
            'invoice_date' => '2026-12-01',
            'paid_amount' => '0.00',
            'items' => [['product_id' => $rfx['product']->id, 'quantity' => 2, 'selling_price' => '100.00']],
        ], $admin->id);

        $rRetA = RetailProductReturn::create([
            'return_number' => null,
            'order_id' => $rOrderA->id,
            'order_detail_id' => $rOrderA->details->first()->id,
            'product_id' => $rfx['product']->id,
            'customer_id' => $rfx['customerA']->id,
            'quantity' => 1,
            'unit_price' => '100.00',
            'amount' => '100.00',
            'discount_amount' => '0.00',
            'due_amount' => '100.00',
            'date' => '2026-12-02',
            'user_id' => $admin->id,
        ]);
        RetailProductReturn::create([
            'return_number' => null,
            'order_id' => $rOrderB->id,
            'order_detail_id' => $rOrderB->details->first()->id,
            'product_id' => $rfx['product']->id,
            'customer_id' => $rfx['customerB']->id,
            'quantity' => 2,
            'unit_price' => '100.00',
            'amount' => '200.00',
            'discount_amount' => '0.00',
            'due_amount' => '200.00',
            'date' => '2026-12-02',
            'user_id' => $admin->id,
        ]);

        // PrintController must ONLY include $rRetA (100.00, NOT 300.00!) and MUST NOT render Battery tagline!
        $rRetHtml = $this->get(route('retail.return.show', $rRetA->id))
            ->assertOk()
            ->assertSee('100.00')
            ->assertDontSee('300.00')
            ->assertDontSee('Dry &amp; Gel Battery')
            ->assertDontSee('Dry & Gel Battery')
            ->getContent();
        $this->assertStringContainsString('Hardware, Doors', $rRetHtml);

        $rRetMgr = Livewire::test(RetailReturnManagement::class)
            ->set('tab', 'sales')
            ->call('openSummary', $rRetA->id);
        $this->assertCount(1, $rRetMgr->get('summaryItems'));

        // Same null/empty return_number test on Battery
        $bOrderA = $bSales->createOrder([
            'customer_id' => $bfx['customerA']->id,
            'invoice_date' => '2026-12-01',
            'delivery_charge' => '80.00',
            'discount_type' => 'fixed',
            'discount_amount' => '20.00',
            'paid_amount' => '300.00', // sub=500, disc=20, del=80 -> net=560, paid=300, due=260
            'items' => [['product_id' => $bfx['product']->id, 'quantity' => 5, 'selling_price' => '100.00']],
        ], $admin->id);
        $bOrderB = $bSales->createOrder([
            'customer_id' => $bfx['customerB']->id,
            'invoice_date' => '2026-12-01',
            'paid_amount' => '0.00',
            'items' => [['product_id' => $bfx['product']->id, 'quantity' => 2, 'selling_price' => '100.00']],
        ], $admin->id);

        $bRetA = BatteryProductReturn::create([
            'return_number' => '',
            'order_id' => $bOrderA->id,
            'order_detail_id' => $bOrderA->details->first()->id,
            'product_id' => $bfx['product']->id,
            'customer_id' => $bfx['customerA']->id,
            'quantity' => 1,
            'unit_price' => '100.00',
            'amount' => '100.00',
            'discount_amount' => '0.00',
            'due_amount' => '100.00',
            'date' => '2026-12-02',
            'user_id' => $admin->id,
        ]);
        BatteryProductReturn::create([
            'return_number' => '',
            'order_id' => $bOrderB->id,
            'order_detail_id' => $bOrderB->details->first()->id,
            'product_id' => $bfx['product']->id,
            'customer_id' => $bfx['customerB']->id,
            'quantity' => 2,
            'unit_price' => '100.00',
            'amount' => '200.00',
            'discount_amount' => '0.00',
            'due_amount' => '200.00',
            'date' => '2026-12-02',
            'user_id' => $admin->id,
        ]);

        $this->get(route('battery.return.show', $bRetA->id))
            ->assertOk()
            ->assertSee('100.00')
            ->assertDontSee('300.00');

        $bRetMgr = Livewire::test(BatteryReturnManagement::class)
            ->set('tab', 'sales')
            ->call('openSummary', $bRetA->id);
        $this->assertCount(1, $bRetMgr->get('summaryItems'));

        // 2. Printed invoice Net Amount & In Words include delivery_charge (500 - 20 + 80 = 560 == Paid 300 + Due 260)
        $this->get(route('retail.invoice.show', $rOrderA->id))
            ->assertOk()
            ->assertSee('560.00')
            ->assertSee('Five Hundred Sixty Taka Only');

        $this->get(route('battery.invoice.show', $bOrderA->id))
            ->assertOk()
            ->assertSee('560.00')
            ->assertSee('Five Hundred Sixty Taka Only');

        // 3. Retail purchase print uses Retail tagline (NOT Battery tagline)
        $rPur = $rPurchases->create([
            'supplier_id' => $rfx['supplierA']->id,
            'date' => '2026-12-01',
            'paid_amount' => '100.00',
            'items' => [['product_id' => $rfx['product']->id, 'quantity' => 2, 'cost_price' => '80.00']],
        ], $admin->id);
        $this->get(route('retail.purchase.show', $rPur->id))
            ->assertOk()
            ->assertSee('Hardware, Doors')
            ->assertDontSee('Dry & Gel Battery')
            ->assertDontSee('Dry &amp; Gel Battery');

        // 4. latestReceipt() scopes strictly to current cashier
        $cashierA = $this->makeUser('cashier', ['pos_terminal' => true]);
        $cashierB = $this->makeUser('cashier', ['pos_terminal' => true]);

        $orderCashierA = $rSales->createOrder([
            'customer_id' => $rfx['customerA']->id,
            'invoice_date' => '2026-12-01',
            'paid_amount' => '100.00',
            'items' => [['product_id' => $rfx['product']->id, 'quantity' => 1, 'selling_price' => '100.00']],
        ], $cashierA->id);

        $this->actingAs($cashierB)
            ->get(route('retail.invoice.receipt'))
            ->assertNotFound(); // Cashier B must NEVER see Cashier A's receipt!

        $this->actingAs($cashierA)
            ->get(route('retail.invoice.receipt'))
            ->assertOk()
            ->assertSee($orderCashierA->order_no);

        // 5. Customer profile renders img_url (NOT $customer->image)
        $this->actingAs($admin);
        $tempAvatarDir = public_path('uploads/customers');
        $tempBatAvatarDir = public_path('uploads/battery_customers');
        if (! is_dir($tempAvatarDir)) {
            mkdir($tempAvatarDir, 0755, true);
        }
        if (! is_dir($tempBatAvatarDir)) {
            mkdir($tempBatAvatarDir, 0755, true);
        }
        $rAvatarRel = 'uploads/customers/test-b4-retail-' . uniqid() . '.png';
        $bAvatarRel = 'uploads/battery_customers/test-b4-bat-' . uniqid() . '.png';
        file_put_contents(public_path($rAvatarRel), base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        file_put_contents(public_path($bAvatarRel), base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));

        try {
            $rfx['customerA']->update(['img_url' => $rAvatarRel]);
            $bfx['customerA']->update(['img_url' => $bAvatarRel]);

            Livewire::test(RetailCustomerProfile::class, ['id' => $rfx['customerA']->id])
                ->assertSee($rAvatarRel);
            Livewire::test(BatteryCustomerProfile::class, ['id' => $bfx['customerA']->id])
                ->assertSee($bAvatarRel);
        } finally {
            @unlink(public_path($rAvatarRel));
            @unlink(public_path($bAvatarRel));
        }

        // 6. Battery POS quick product modal renders $u->unit_name
        Livewire::test(BatteryPosTerminal::class)
            ->set('showProductModal', true)
            ->assertSee('BatUniqueUnit');
    }

    /**
     * [NEW-30] SafeImageUploadService rejects disguised PHP/SVG uploads by MIME, resolves legacy Product-img fallback,
     * handles leading /uploads/ in delete(); BatteryPosTerminal saves quick customers to battery_customers;
     * PurchaseService::update() persists new attach_document.
     */
    public function test_new30_upload_mime_validation_linux_case_fallback_battery_folder_and_purchase_attachment(): void
    {
        $uploads = app(SafeImageUploadService::class);

        // 1. Reject disguised PHP script with .jpg extension
        $fakePhpAsJpg = UploadedFile::fake()->createWithContent('evil.jpg', '<?php system($_GET["cmd"]); ?>');
        try {
            $uploads->store($fakePhpAsJpg, 'products');
            $this->fail('Expected disguised PHP file with .jpg extension to be rejected by MIME validation');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('MIME', $e->getMessage());
        }

        // 2. Reject SVG XSS payload
        $fakeSvg = UploadedFile::fake()->createWithContent('xss.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        try {
            $uploads->store($fakeSvg, 'products');
            $this->fail('Expected SVG upload to be rejected by MIME validation');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('MIME', $e->getMessage());
        }

        // 3. Legacy Product-img case-sensitivity fallback & leading-slash delete()
        $caseDir = public_path('uploads/Product-img');
        if (! is_dir($caseDir)) {
            mkdir($caseDir, 0755, true);
        }
        $fname = 'b4-case-test-' . uniqid() . '.png';
        $diskPath = $caseDir . DIRECTORY_SEPARATOR . $fname;
        file_put_contents($diskPath, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));

        try {
            $resolved = SafeImageUploadService::resolvePublicPath("uploads/product-img/{$fname}");
            $this->assertNotNull($resolved, 'Legacy lowercase uploads/product-img/... must resolve against Product-img on disk');
            $this->assertNotNull(SafeImageUploadService::publicUrl("/uploads/product-img/{$fname}"));

            // Leading-slash delete() MUST remove file cleanly
            $uploads->delete("/uploads/Product-img/{$fname}");
            $this->assertFileDoesNotExist($diskPath);
        } finally {
            if (is_file($diskPath)) {
                @unlink($diskPath);
            }
        }

        // 4. BatteryPosTerminal::createQuickCustomer() stores photo in uploads/battery_customers/ (NOT Retail customers/)
        $admin = $this->makeUser('admin');
        $this->actingAs($admin);
        $this->seedBatteryFixture();

        $avatarUpload = UploadedFile::fake()->image('bat-cust.png', 40, 40);
        Livewire::test(BatteryPosTerminal::class)
            ->set('newCustName', 'Battery Avatar Buyer')
            ->set('newCustMobile', '01899999999')
            ->set('newCustPhoto', $avatarUpload)
            ->call('createQuickCustomer');

        $createdBatCust = BatteryCustomer::where('customer_name', 'Battery Avatar Buyer')->firstOrFail();
        $this->assertNotNull($createdBatCust->img_url);
        $this->assertStringStartsWith('uploads/battery_customers/', $createdBatCust->img_url);
        $uploads->delete($createdBatCust->img_url);

        // 5. PurchaseService::update() persists new attach_document (Retail & Battery)
        $rfx = $this->seedRetailFixture();
        $rPurchases = app(RetailPurchaseService::class);
        $rp = $rPurchases->create([
            'supplier_id' => $rfx['supplierA']->id,
            'date' => '2026-12-01',
            'paid_amount' => '0.00',
            'attach_document' => 'uploads/purchases/old-doc.pdf',
            'items' => [['product_id' => $rfx['product']->id, 'quantity' => 2, 'cost_price' => '80.00']],
        ], $admin->id);

        $rpUpdated = $rPurchases->update($rp->id, [
            'supplier_id' => $rfx['supplierA']->id,
            'date' => '2026-12-01',
            'attach_document' => 'uploads/purchases/new-doc.pdf',
            'items' => [['id' => $rp->orderDetails->first()->id, 'product_id' => $rfx['product']->id, 'quantity' => 2, 'cost_price' => '80.00']],
        ], $admin->id);
        $this->assertSame('uploads/purchases/new-doc.pdf', $rpUpdated->attach_document);

        $bfx = $this->seedBatteryFixture();
        $bPurchases = app(BatteryPurchaseService::class);
        $bp = $bPurchases->create([
            'supplier_id' => $bfx['supplierA']->id,
            'date' => '2026-12-01',
            'paid_amount' => '0.00',
            'attach_document' => 'uploads/battery_purchases/old-bat.pdf',
            'items' => [['product_id' => $bfx['product']->id, 'quantity' => 2, 'cost_price' => '80.00']],
        ], $admin->id);

        $bpUpdated = $bPurchases->update($bp->id, [
            'supplier_id' => $bfx['supplierA']->id,
            'date' => '2026-12-01',
            'attach_document' => 'uploads/battery_purchases/new-bat.pdf',
            'items' => [['id' => $bp->orderDetails->first()->id, 'product_id' => $bfx['product']->id, 'quantity' => 2, 'cost_price' => '80.00']],
        ], $admin->id);
        $this->assertSame('uploads/battery_purchases/new-bat.pdf', $bpUpdated->attach_document);
    }

    /**
     * [NEW-31] .gitignore ignores *.sql and *.zip; base schema mysql-schema.sql exists with zero business-data inserts;
     * BatteryPosTerminal has no door-handedness stub.
     */
    public function test_new31_gitignore_base_schema_and_battery_pos_door_stub_removed(): void
    {
        $gitignore = file_get_contents(base_path('.gitignore'));
        $this->assertStringContainsString('*.sql', $gitignore);
        $this->assertStringContainsString('*.zip', $gitignore);

        $schemaPath = database_path('schema/mysql-schema.sql');
        $this->assertFileExists($schemaPath);
        $schemaSql = file_get_contents($schemaPath);
        // Verify ZERO business data INSERT statements (only INSERT INTO `migrations` allowed)
        preg_match_all('/^INSERT INTO `([^`]+)`/m', $schemaSql, $matches);
        $insertedTables = array_unique($matches[1] ?? []);
        $this->assertSame(['migrations'], array_values($insertedTables));

        // Verify BatteryPosTerminal no longer defines door-handedness stub properties/methods or UI
        $this->assertFalse(property_exists(BatteryPosTerminal::class, 'newProdDoorSide'));
        $this->assertFalse(method_exists(BatteryPosTerminal::class, 'isDoorCategory'));
        $this->assertFalse(method_exists(BatteryPosTerminal::class, 'calculateDoorTotal'));

        $admin = $this->makeUser('admin');
        $this->actingAs($admin);
        Livewire::test(BatteryPosTerminal::class)
            ->assertDontSee('Door Handedness');
    }

    /**
     * [NEW-32] $perPage=0 and 999999 clamp safely without DivisionByZeroError; BarcodePrint caps seqCount <= 1000;
     * summaryMetrics() handles empty string '' and negative-stock (-1) rows safely without SQL 1292 or subtracting from positive valuation.
     */
    public function test_new32_dos_pagination_barcode_caps_and_summary_metrics_negative_and_empty_string_safety(): void
    {
        $admin = $this->makeUser('admin');
        $this->actingAs($admin);

        // 1. $perPage = 0 and $perPage = 999999 clamp safely on Retail & Battery lists and PaginatesCollections reports
        $rPurList = Livewire::test(RetailPurchaseList::class)->set('perPage', 0);
        $this->assertGreaterThanOrEqual(1, $rPurList->get('perPage'));
        $rPurList->set('perPage', 999999);
        $this->assertLessThanOrEqual(200, $rPurList->get('perPage'));

        $bPurList = Livewire::test(BatteryPurchaseList::class)->set('perPage', 0);
        $this->assertGreaterThanOrEqual(1, $bPurList->get('perPage'));
        $bPurList->set('perPage', 999999);
        $this->assertLessThanOrEqual(200, $bPurList->get('perPage'));

        $rInvList = Livewire::test(RetailInvoiceList::class)->set('perPage', 0);
        $this->assertGreaterThanOrEqual(1, $rInvList->get('perPage'));
        $bInvList = Livewire::test(BatteryInvoiceList::class)->set('perPage', 0);
        $this->assertGreaterThanOrEqual(1, $bInvList->get('perPage'));

        // Report using PaginatesCollections trait MUST NOT throw DivisionByZeroError when perPage=0
        $rSalesRep = Livewire::test(RetailSalesReport::class)->set('perPage', 0);
        $this->assertGreaterThanOrEqual(1, $rSalesRep->get('perPage'));

        // POS productLimit caps cleanly at <= 200
        $rPos = Livewire::test(RetailPosTerminal::class)->set('productLimit', 999999);
        $this->assertLessThanOrEqual(200, $rPos->get('productLimit'));
        $bPos = Livewire::test(BatteryPosTerminal::class)->set('productLimit', 999999);
        $this->assertLessThanOrEqual(200, $bPos->get('productLimit'));

        // 2. BarcodePrint caps seqCount <= 1000 and blocks huge range DoS (Retail & Battery)
        $rBar = Livewire::test(RetailBarcodePrint::class)
            ->set('seqCount', 50000000)
            ->call('generateSequentialLabels');
        $this->assertCount(1000, $rBar->get('labels'));
        $this->assertSame(1000, $rBar->get('seqCount'));

        $rBarRange = Livewire::test(RetailBarcodePrint::class)
            ->set('startBarcode', 'MC-1')
            ->set('endBarcode', 'MC-50000')
            ->call('generateSequentialLabels');
        $this->assertCount(0, $rBarRange->get('labels'));

        $bBar = Livewire::test(BatteryBarcodePrint::class)
            ->set('seqCount', 50000000)
            ->call('generateSequentialLabels');
        $this->assertCount(1000, $bBar->get('labels'));
        $this->assertSame(1000, $bBar->get('seqCount'));

        $bBarRange = Livewire::test(BatteryBarcodePrint::class)
            ->set('startBarcode', 'MCB-1')
            ->set('endBarcode', 'MCB-50000')
            ->call('generateSequentialLabels');
        $this->assertCount(0, $bBarRange->get('labels'));

        // 3. summaryMetrics() handles empty string '' and negative-stock (-1) rows cleanly (Retail & Battery)
        $rfx = $this->seedRetailFixture();
        $rStock = app(RetailStockService::class);
        $beforeR = $rStock->summaryMetrics();

        // Insert negative-stock product (-1) and empty-string VARCHAR product ('')
        RetailProduct::create([
            'product_name' => 'B4 Neg Retail',
            'quantity' => '-5',
            'cost_price' => '500.00',
            'sell_price' => '700.00',
            'status' => 'Out of Stock',
            'product_code' => json_encode(['B4-R-NEG']),
            'brand_id' => $rfx['brand']->id,
            'category_id' => $rfx['category']->id,
            'unit_id' => $rfx['unit']->id,
            'user_id' => 1,
        ]);
        DB::table('products')->insert([
            'product_name' => 'B4 Empty Str Retail',
            'quantity' => '',
            'cost_price' => '',
            'sell_price' => '',
            'status' => 'Out of Stock',
            'product_code' => json_encode(['B4-R-EMPTY']),
            'brand_id' => $rfx['brand']->id,
            'category_id' => $rfx['category']->id,
            'unit_id' => $rfx['unit']->id,
            'user_id' => 1,
        ]);

        $afterR = $rStock->summaryMetrics();
        $this->assertSame($beforeR['total_units'], $afterR['total_units'], 'Negative-stock retail rows must NOT subtract from positive total_units');
        $this->assertSame($beforeR['cost_value'], $afterR['cost_value'], 'Negative-stock retail rows must NOT distort cost_value');
        $this->assertSame($beforeR['out_of_stock'] + 2, $afterR['out_of_stock']);

        // Battery equivalent
        $bfx = $this->seedBatteryFixture();
        $bStock = app(BatteryStockService::class);
        $beforeB = $bStock->summaryMetrics();

        BatteryProduct::create([
            'product_name' => 'B4 Neg Battery',
            'quantity' => '-5',
            'cost_price' => '500.00',
            'sell_price' => '700.00',
            'status' => 'Out of Stock',
            'product_code' => ['B4-B-NEG'],
            'brand_id' => $bfx['brand']->id,
            'category_id' => $bfx['category']->id,
            'unit_id' => $bfx['unit']->id,
            'user_id' => 1,
        ]);

        $afterB = $bStock->summaryMetrics();
        $this->assertSame($beforeB['total_units'], $afterB['total_units'], 'Negative-stock battery rows must NOT subtract from positive total_units');
        $this->assertSame($beforeB['cost_value'], $afterB['cost_value']);
        $this->assertSame($beforeB['out_of_stock'] + 1, $afterB['out_of_stock']);
    }

    /**
     * [Laravel 13 Cache Hotfix] Serializing `database` cache store with `serializable_classes => false`
     * must render NotificationBell (Retail & Battery), RetailPosTerminal, BatteryPosTerminal, and /admin-dashboard
     * cleanly across BOTH cache MISS (1st render) and cache HIT (2nd render) without __PHP_Incomplete_Class errors.
     */
    public function test_serializing_database_cache_miss_and_hit_with_serializable_classes_false(): void
    {
        $admin = $this->makeUser('admin');
        $this->actingAs($admin);

        $rfx = $this->seedRetailFixture();
        $bfx = $this->seedBatteryFixture();

        // Seed lowest-stock products (sorted ASC limit 10) so NotificationBell always includes them in cached top-10
        RetailProduct::create([
            'product_name' => 'CacheHotfix Low Retail',
            'quantity' => '-9999',
            'cost_price' => '50.00',
            'sell_price' => '80.00',
            'status' => 'Available',
            'product_code' => json_encode(['CH-R-LOW']),
            'brand_id' => $rfx['brand']->id,
            'category_id' => $rfx['category']->id,
            'unit_id' => $rfx['unit']->id,
            'user_id' => $admin->id,
        ]);

        BatteryProduct::create([
            'product_name' => 'CacheHotfix Low Battery',
            'quantity' => '-9999',
            'cost_price' => '500.00',
            'sell_price' => '700.00',
            'status' => 'Available',
            'product_code' => ['CH-B-LOW'],
            'brand_id' => $bfx['brand']->id,
            'category_id' => $bfx['category']->id,
            'unit_id' => $bfx['unit']->id,
            'user_id' => $admin->id,
        ]);

        // Seed orders with due > 0 so POS dueMap caches are non-empty
        RetailOrder::create([
            'order_no' => '#CH-R-'.uniqid(),
            'sub_total' => '500.00',
            'paid_amount' => '100.00',
            'due_amount' => '400.00',
            'discount_amount' => '0.00',
            'customer_id' => $rfx['customerA']->id,
            'invoice_date' => '2026-12-10',
            'user_id' => $admin->id,
        ]);

        BatteryOrder::create([
            'order_no' => '#CH-B-'.uniqid(),
            'sub_total' => '1000.00',
            'paid_amount' => '200.00',
            'due_amount' => '800.00',
            'discount_amount' => '0.00',
            'customer_id' => $bfx['customerA']->id,
            'invoice_date' => '2026-12-10',
            'user_id' => $admin->id,
        ]);

        $prevDefault = config('cache.default');
        $prevSerializable = config('cache.serializable_classes');

        try {
            config([
                'cache.default' => 'database',
                'cache.serializable_classes' => false,
            ]);
            Cache::purge('database');
            Cache::setDefaultDriver('database');

            $keys = [
                'marss.notif.low_stock.v2.retail',
                'marss.notif.low_stock.v2.battery',
                'marss.retail.pos.customer_due_map.v2',
                'marss.battery.pos.customer_due_map.v2',
            ];
            foreach ($keys as $k) {
                Cache::forget($k);
            }

            // 1. NotificationBell (Retail): 1st render (Cache MISS) -> 2nd render (Cache HIT from MySQL `cache` table)
            Livewire::test(NotificationBell::class, ['module' => 'retail'])
                ->assertSee('CacheHotfix Low Retail');
            Livewire::test(NotificationBell::class, ['module' => 'retail'])
                ->assertSee('CacheHotfix Low Retail');

            $cachedRetailNotif = Cache::get('marss.notif.low_stock.v2.retail');
            $this->assertIsArray($cachedRetailNotif);
            $this->assertIsArray($cachedRetailNotif['items']);
            $this->assertNotEmpty($cachedRetailNotif['items']);
            $this->assertIsArray($cachedRetailNotif['items'][0]);
            $this->assertArrayHasKey('product_name', $cachedRetailNotif['items'][0]);

            // 2. NotificationBell (Battery): MISS -> HIT
            Livewire::test(NotificationBell::class, ['module' => 'battery'])
                ->assertSee('CacheHotfix Low Battery');
            Livewire::test(NotificationBell::class, ['module' => 'battery'])
                ->assertSee('CacheHotfix Low Battery');

            $cachedBatteryNotif = Cache::get('marss.notif.low_stock.v2.battery');
            $this->assertIsArray($cachedBatteryNotif);
            $this->assertIsArray($cachedBatteryNotif['items'][0]);

            // 3. RetailPosTerminal: MISS -> HIT
            Livewire::test(RetailPosTerminal::class)->assertOk();
            Livewire::test(RetailPosTerminal::class)->assertOk();
            $cachedRetailDue = Cache::get('marss.retail.pos.customer_due_map.v2');
            $this->assertIsArray($cachedRetailDue);
            $this->assertArrayHasKey($rfx['customerA']->id, $cachedRetailDue);
            $this->assertIsString($cachedRetailDue[$rfx['customerA']->id]);

            // 4. BatteryPosTerminal: MISS -> HIT
            Livewire::test(BatteryPosTerminal::class)->assertOk();
            Livewire::test(BatteryPosTerminal::class)->assertOk();
            $cachedBatteryDue = Cache::get('marss.battery.pos.customer_due_map.v2');
            $this->assertIsArray($cachedBatteryDue);
            $this->assertArrayHasKey($bfx['customerA']->id, $cachedBatteryDue);
            $this->assertIsString($cachedBatteryDue[$bfx['customerA']->id]);

            // 5. Full HTTP dashboard renders TWICE consecutively (MISS + HIT on database cache store)
            Cache::forget('marss.notif.low_stock.v2.retail');
            $this->get(route('retail.dashboard'))->assertOk()->assertSee('CacheHotfix Low Retail');
            $this->get(route('retail.dashboard'))->assertOk()->assertSee('CacheHotfix Low Retail');

            foreach ($keys as $k) {
                Cache::forget($k);
            }
        } finally {
            config([
                'cache.default' => $prevDefault,
                'cache.serializable_classes' => $prevSerializable,
            ]);
            Cache::purge('database');
            Cache::setDefaultDriver((string) $prevDefault);
        }
    }
}
