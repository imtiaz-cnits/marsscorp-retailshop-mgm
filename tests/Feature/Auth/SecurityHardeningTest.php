<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureApproved;
use App\Http\Middleware\EnsureDeveloper;
use App\Livewire\Battery\Catalog\BatteryBrandList;
use App\Livewire\Battery\Catalog\BatteryProductList;
use App\Livewire\Battery\Catalog\BatteryStockOverview;
use App\Livewire\Battery\Dashboard\BatteryDashboard;
use App\Livewire\Battery\Expense\BatteryExpenseList;
use App\Livewire\Battery\Invoice\BatteryInvoiceList;
use App\Livewire\Battery\Pos\BatteryPosTerminal;
use App\Livewire\Battery\Report\BatteryIncomeExpenseReport;
use App\Livewire\Battery\Report\BatteryStockOutReport;
use App\Livewire\Battery\Returns\BatteryReturnManagement;
use App\Livewire\Retail\Catalog\RetailBrandList;
use App\Livewire\Retail\Catalog\RetailProductList;
use App\Livewire\Retail\Catalog\RetailStockOverview;
use App\Livewire\Retail\Dashboard\RetailDashboard;
use App\Livewire\Retail\Expense\RetailExpenseList;
use App\Livewire\Retail\Investment\RetailInvestList;
use App\Livewire\Retail\Investment\RetailInvestorInfoList;
use App\Livewire\Retail\Invoice\RetailInvoiceList;
use App\Livewire\Retail\Pos\RetailPosTerminal;
use App\Livewire\Retail\Report\RetailIncomeExpenseReport;
use App\Livewire\Retail\Report\RetailStockOutReport;
use App\Livewire\Retail\Returns\RetailReturnManagement;
use App\Livewire\Shared\Auth\LoginPage;
use App\Livewire\Shared\Settings\UserActivityLogPage;
use App\Livewire\Shared\Settings\UserProfilePage;
use App\Models\Battery\BatteryBrand;
use App\Models\Battery\BatteryCategory;
use App\Models\Battery\BatteryCustomer;
use App\Models\Battery\BatteryProduct;
use App\Models\Battery\BatteryUnit;
use App\Models\Retail\RetailBrand;
use App\Models\Retail\RetailCategory;
use App\Models\Retail\RetailCustomer;
use App\Models\Retail\RetailProduct;
use App\Models\Retail\RetailUnit;
use App\Models\Shared\User;
use App\Services\Battery\BatterySalesService;
use App\Services\Retail\RetailSalesService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use DatabaseTransactions;

    private function makeUser(string $role, array $overrides = []): User
    {
        return User::create(array_merge([
            'name' => ucfirst($role).' Security Test',
            'email' => $role.'.'.uniqid('', true).'@marss.local',
            'password' => Hash::make('secret123'),
            'role' => $role,
            'status' => 'approved',
        ], $overrides));
    }

    /**
     * NEW-12 + NEW-25:
     * 1. All RBAC/approval middlewares are registered as Livewire 4 Persistent Middleware.
     * 2. Revoked users are logged out cleanly without a 302 loop on protected routes AND /admin-dashboard-user-profile.
     * 3. Real /livewire/update POST after permission/status revocation is blocked with 403/redirect.
     */
    public function test_revoked_user_is_logged_out_without_redirect_loop_and_blocked_on_profile_and_livewire_update(): void
    {
        // 1. Verify Livewire 4 Persistent Middleware registration
        $persistent = Livewire::getPersistentMiddleware();
        $this->assertContains(EnsureApproved::class, $persistent);
        $this->assertContains(CheckPermission::class, $persistent);
        $this->assertContains(EnsureAdmin::class, $persistent);
        $this->assertContains(EnsureDeveloper::class, $persistent);

        // 2. Approved user can access dashboard, expenses, and profile
        $user = $this->makeUser('manager', [
            'permissions' => [
                'dashboard' => true,
                'expense' => true,
                'expense_list' => true,
            ],
        ]);

        $this->actingAs($user)->get(route('retail.dashboard'))->assertOk();
        $this->actingAs($user)->get(route('settings.profile'))->assertOk();

        // Capture a real mounted Livewire snapshot from GET /retail/expenses while authorized
        $pageResponse = $this->actingAs($user)->get(route('retail.expenses'));
        $pageResponse->assertOk();
        $html = $pageResponse->getContent();
        preg_match('/wire:snapshot="([^"]+)"/', $html, $snapshotMatches);
        $this->assertNotEmpty($snapshotMatches[1] ?? null, 'Expected Livewire wire:snapshot in /retail/expenses HTML.');
        $snapshot = html_entity_decode($snapshotMatches[1], ENT_QUOTES, 'UTF-8');

        // 3. Revoke ONLY expense permission mid-session -> /livewire/update MUST fail with 403 via Persistent Middleware
        $user->update(['permissions' => ['dashboard' => true, 'expense' => false, 'expense_list' => false]]);
        $user->refresh();

        $updateUri = app(\Livewire\Mechanisms\HandleRequests\HandleRequests::class)->getUpdateUri();
        $lwUpdateForbidden = $this->actingAs($user)->postJson($updateUri, [
            'components' => [
                [
                    'snapshot' => $snapshot,
                    'updates' => [],
                    'calls' => [
                        ['path' => '', 'method' => 'save', 'params' => []],
                    ],
                ],
            ],
        ], [
            'X-Livewire' => 'true',
        ]);
        $lwUpdateForbidden->assertForbidden();

        // 4. Revoke user status -> protected routes log user out and redirect to login with NO infinite 302 loop
        $user->update(['status' => 'pending']);
        $user->refresh();

        $this->actingAs($user)
            ->get(route('retail.dashboard'))
            ->assertRedirect(route('login'));
        $this->assertGuest();

        // Following redirect to login MUST return 200 (not 302 back to dashboard)
        $this->get(route('login'))->assertOk();

        // Profile route MUST also reject revoked user and log them out
        $this->actingAs($user)
            ->get(route('settings.profile'))
            ->assertRedirect(route('login'));
        $this->assertGuest();
        $this->get(route('login'))->assertOk();

        // Direct Livewire action calls by revoked user are blocked with 403
        Livewire::actingAs($user)
            ->test(UserProfilePage::class)
            ->call('updateProfile')
            ->assertForbidden();

        Livewire::actingAs($user)
            ->test(RetailExpenseList::class)
            ->call('save')
            ->assertForbidden();
    }

    /**
     * NEW-13:
     * Quick-Staff modal in Retail & Battery ExpenseList cannot escalate privileges to admin/super_admin,
     * cannot auto-approve accounts, cannot register/overwrite developer email, and requires expense_list permission.
     */
    public function test_quick_staff_privilege_escalation_and_developer_email_spoofing_are_blocked(): void
    {
        $expenseUser = $this->makeUser('cashier', [
            'permissions' => [
                'expense' => true,
                'expense_list' => true,
            ],
        ]);

        // Retail Quick Staff escalation attempt
        $retailEmail = 'escalate.retail.'.uniqid().'@marss.local';
        Livewire::actingAs($expenseUser)
            ->test(RetailExpenseList::class)
            ->set('quickStaffName', 'Escalated Retail User')
            ->set('quickStaffEmail', $retailEmail)
            ->set('quickStaffPhone', '01700001111')
            ->set('quickStaffRole', 'super_admin')
            ->call('saveQuickStaff')
            ->assertHasNoErrors();

        $createdRetail = User::where('email', $retailEmail)->firstOrFail();
        $this->assertSame('staff', $createdRetail->role);
        $this->assertSame('pending', $createdRetail->status);
        $this->assertFalse($createdRetail->isAdmin());
        $this->assertFalse($createdRetail->isSuperAdmin());

        // Battery Quick Staff escalation attempt
        $batteryEmail = 'escalate.battery.'.uniqid().'@marss.local';
        Livewire::actingAs($expenseUser)
            ->test(BatteryExpenseList::class)
            ->set('quickStaffName', 'Escalated Battery User')
            ->set('quickStaffEmail', $batteryEmail)
            ->set('quickStaffPhone', '01700002222')
            ->set('quickStaffRole', 'admin')
            ->call('saveQuickStaff')
            ->assertHasNoErrors();

        $createdBattery = User::where('email', $batteryEmail)->firstOrFail();
        $this->assertSame('staff', $createdBattery->role);
        $this->assertSame('pending', $createdBattery->status);

        // Developer email spoofing is blocked
        $devBefore = User::where('email', User::DEVELOPER_EMAIL)->firstOrFail();
        Livewire::actingAs($expenseUser)
            ->test(RetailExpenseList::class)
            ->set('quickStaffName', 'Fake Dev')
            ->set('quickStaffEmail', User::DEVELOPER_EMAIL)
            ->call('saveQuickStaff')
            ->assertHasErrors(['quickStaffEmail']);
        $this->assertSame($devBefore->name, User::where('email', User::DEVELOPER_EMAIL)->firstOrFail()->name);

        // User without expense_list permission cannot call saveQuickStaff
        $noExpenseUser = $this->makeUser('cashier', [
            'permissions' => ['pos' => true, 'pos_terminal' => true, 'expense' => false, 'expense_list' => false],
        ]);
        Livewire::actingAs($noExpenseUser)
            ->test(RetailExpenseList::class)
            ->set('quickStaffName', 'Blocked Staff')
            ->call('saveQuickStaff')
            ->assertForbidden();
    }

    /**
     * NEW-15:
     * Locked $editingId / $existingImage / $existingLogo properties reject client tampering and
     * save() resolves existing image path strictly from DB so arbitrary files cannot be deleted.
     */
    public function test_locked_image_properties_and_db_authoritative_paths_prevent_arbitrary_file_deletion(): void
    {
        $admin = User::where('email', 'admin@gmail.com')->firstOrFail();

        $brand = RetailBrand::create([
            'name' => 'Lock Test Brand',
            'logo' => null,
            'status' => 'active',
            'user_id' => $admin->id,
        ]);

        $batBrand = BatteryBrand::create([
            'name' => 'Lock Test Battery Brand',
            'img_url' => null,
            'user_id' => $admin->id,
        ]);

        $sentinelRel = 'uploads/batch1-sentinel-'.uniqid().'.png';
        $sentinelAbs = public_path($sentinelRel);
        if (! is_dir(dirname($sentinelAbs))) {
            mkdir(dirname($sentinelAbs), 0775, true);
        }
        file_put_contents($sentinelAbs, 'sentinel-content');

        $uploadedFilePath = null;
        try {
            // Attempting to tamper #[Locked] existingLogo throws CannotUpdateLockedPropertyException
            $caughtLogoLock = false;
            try {
                Livewire::actingAs($admin)
                    ->test(RetailBrandList::class)
                    ->call('openEdit', $brand->id)
                    ->set('existingLogo', $sentinelRel);
            } catch (CannotUpdateLockedPropertyException) {
                $caughtLogoLock = true;
            }
            $this->assertTrue($caughtLogoLock, 'Expected CannotUpdateLockedPropertyException on RetailBrandList::$existingLogo.');

            // Attempting to tamper #[Locked] existingImage on BatteryBrandList throws CannotUpdateLockedPropertyException
            $caughtBatteryLock = false;
            try {
                Livewire::actingAs($admin)
                    ->test(BatteryBrandList::class)
                    ->call('openEdit', $batBrand->id)
                    ->set('existingImage', $sentinelRel);
            } catch (CannotUpdateLockedPropertyException) {
                $caughtBatteryLock = true;
            }
            $this->assertTrue($caughtBatteryLock, 'Expected CannotUpdateLockedPropertyException on BatteryBrandList::$existingImage.');

            // Attempting to tamper #[Locked] existingImage on RetailProductList throws CannotUpdateLockedPropertyException
            $caughtProdLock = false;
            try {
                Livewire::actingAs($admin)
                    ->test(RetailProductList::class)
                    ->set('existingImage', $sentinelRel);
            } catch (CannotUpdateLockedPropertyException) {
                $caughtProdLock = true;
            }
            $this->assertTrue($caughtProdLock, 'Expected CannotUpdateLockedPropertyException on RetailProductList::$existingImage.');

            // Legitimate image upload on a DB-null brand must NOT delete the sentinel file
            Livewire::actingAs($admin)
                ->test(RetailBrandList::class)
                ->call('openEdit', $brand->id)
                ->set('name', 'Lock Test Brand Updated')
                ->set('logo', UploadedFile::fake()->image('brand.png', 40, 40))
                ->call('save')
                ->assertHasNoErrors();

            $brand->refresh();
            $uploadedFilePath = $brand->logo ? public_path($brand->logo) : null;
            $this->assertFileExists($sentinelAbs, 'Sentinel file must remain untouched.');
        } finally {
            if (file_exists($sentinelAbs)) {
                @unlink($sentinelAbs);
            }
            if ($uploadedFilePath && file_exists($uploadedFilePath)) {
                @unlink($uploadedFilePath);
            }
        }
    }

    /**
     * NEW-16:
     * Cashier cannot see COGS in Retail/Battery POS cart or HTML, does not receive 'price' in
     * Invoice Edit, and tampering 'price' in updateFullInvoice() preserves historical DB COGS.
     */
    public function test_cashier_cannot_see_cogs_in_pos_or_tamper_historical_cogs_on_invoice_edit(): void
    {
        $admin = User::where('email', 'admin@gmail.com')->firstOrFail();
        $cashier = $this->makeUser('cashier');

        // Seed Retail fixture
        $rBrand = RetailBrand::create(['name' => 'COGS Retail Brand', 'status' => 'active', 'user_id' => $admin->id]);
        $rCat = RetailCategory::create(['category_name' => 'COGS Retail Cat', 'status' => 'active', 'user_id' => $admin->id]);
        $rUnit = RetailUnit::first() ?? RetailUnit::create(['unit_name' => 'Pcs', 'status' => 'active', 'user_id' => $admin->id]);
        $rProd = RetailProduct::create([
            'product_name' => 'Secret Cost Retail Item',
            'quantity' => '10',
            'cost_price' => '543.21',
            'sell_price' => '800.00',
            'status' => 'Available',
            'product_code' => ['COGS-R1'],
            'brand_id' => $rBrand->id,
            'category_id' => $rCat->id,
            'unit_id' => $rUnit->id,
            'user_id' => $admin->id,
        ]);
        $rCust = RetailCustomer::create([
            'customer_id' => 'COGS-RC1',
            'customer_name' => 'COGS Retail Cust',
            'mobile' => '01700003333',
            'previous_due_amount' => '0.00',
            'user_id' => $admin->id,
        ]);

        // Retail POS cashier check
        $rPos = Livewire::actingAs($cashier)
            ->test(RetailPosTerminal::class)
            ->call('addToCart', $rProd->id);
        $rCart = $rPos->get('cart');
        $this->assertCount(1, $rCart);
        $this->assertArrayNotHasKey('cost_price', $rCart[0]);
        $rPos->assertDontSee('Cost:')->assertDontSee('543.21');

        // Retail historical COGS preservation on invoice edit
        $rSales = app(RetailSalesService::class);
        $rOrder = $rSales->createOrder([
            'customer_id' => $rCust->id,
            'invoice_date' => '2026-11-20',
            'paid_amount' => '800.00',
            'items' => [
                ['product_id' => $rProd->id, 'quantity' => 1, 'selling_price' => '800.00'],
            ],
        ], $cashier->id);

        $rDetail = $rOrder->details->firstOrFail();
        $this->assertSame('543.21', (string) $rDetail->price);

        // Mutate catalog cost_price later to verify historical order detail preserves original 543.21
        $rProd->update(['cost_price' => '699.99']);

        // Invoice edit modal for cashier must NOT expose 'price' in editItems
        $rInvComp = Livewire::actingAs($cashier)
            ->test(RetailInvoiceList::class)
            ->call('openEdit', $rOrder->id);
        $rEditItems = $rInvComp->get('editItems');
        $this->assertNotEmpty($rEditItems);
        $this->assertArrayNotHasKey('price', $rEditItems[0]);

        // Direct service tamper attempt with 'price' => '0.01' MUST preserve historical 543.21
        $rSales->updateFullInvoice($rOrder->id, [
            'customer_id' => $rCust->id,
            'invoice_date' => '2026-11-20',
            'paid_amount' => '850.00',
            'items' => [
                [
                    'id' => $rDetail->id,
                    'product_id' => $rProd->id,
                    'quantity' => 1,
                    'selling_price' => '850.00',
                    'price' => '0.01',
                ],
            ],
        ], $cashier->id);
        $this->assertSame('543.21', (string) $rDetail->fresh()->price);

        // Seed Battery fixture
        $bBrand = BatteryBrand::create(['name' => 'COGS Bat Brand', 'user_id' => $admin->id]);
        $bCat = BatteryCategory::create(['name' => 'COGS Bat Cat', 'user_id' => $admin->id]);
        $bUnit = BatteryUnit::first() ?? BatteryUnit::create(['unit_name' => 'Pcs', 'user_id' => $admin->id]);
        $bProd = BatteryProduct::create([
            'product_name' => 'Secret Cost Battery Item',
            'quantity' => '10',
            'cost_price' => '1234.56',
            'sell_price' => '2000.00',
            'status' => 'Available',
            'product_code' => ['COGS-B1'],
            'brand_id' => $bBrand->id,
            'category_id' => $bCat->id,
            'unit_id' => $bUnit->id,
            'user_id' => $admin->id,
        ]);
        $bCust = BatteryCustomer::create([
            'customer_id' => 'COGS-BC1',
            'customer_name' => 'COGS Bat Cust',
            'mobile' => '01800003333',
            'previous_due_amount' => '0.00',
            'user_id' => $admin->id,
        ]);

        // Battery POS cashier check
        $bPos = Livewire::actingAs($cashier)
            ->test(BatteryPosTerminal::class)
            ->call('addToCart', $bProd->id);
        $bCart = $bPos->get('cart');
        $this->assertCount(1, $bCart);
        $this->assertArrayNotHasKey('cost_price', $bCart[0]);
        $bPos->assertDontSee('Cost:')->assertDontSee('1,234.56');

        // Battery historical COGS preservation on invoice edit
        $bSales = app(BatterySalesService::class);
        $bOrder = $bSales->createOrder([
            'customer_id' => $bCust->id,
            'invoice_date' => '2026-11-20',
            'paid_amount' => '2000.00',
            'items' => [
                ['product_id' => $bProd->id, 'quantity' => 1, 'selling_price' => '2000.00'],
            ],
        ], $cashier->id);

        $bDetail = $bOrder->details->firstOrFail();
        $this->assertSame('1234.56', (string) $bDetail->price);

        $bProd->update(['cost_price' => '1555.00']);

        $bInvComp = Livewire::actingAs($cashier)
            ->test(BatteryInvoiceList::class)
            ->call('openEdit', $bOrder->id);
        $bEditItems = $bInvComp->get('editItems');
        $this->assertNotEmpty($bEditItems);
        $this->assertArrayNotHasKey('price', $bEditItems[0]);

        $bSales->updateFullInvoice($bOrder->id, [
            'customer_id' => $bCust->id,
            'invoice_date' => '2026-11-20',
            'paid_amount' => '2100.00',
            'items' => [
                [
                    'id' => $bDetail->id,
                    'product_id' => $bProd->id,
                    'quantity' => 1,
                    'selling_price' => '2100.00',
                    'price' => '0.01',
                ],
            ],
        ], $cashier->id);
        $this->assertSame('1234.56', (string) $bDetail->fresh()->price);
    }

    /**
     * NEW-23:
     * Non-admin users (canViewProfit === false) must not see NET PROFIT, Total Stock Cost Value,
     * Cost Price columns/modals, or cost keys inside StockOverview data-rows export JSON.
     * Users without purchase permission cannot access Purchase Return tab.
     */
    public function test_non_admin_cannot_see_profit_or_cost_valuation_in_views_or_export_payloads(): void
    {
        $admin = User::where('email', 'admin@gmail.com')->firstOrFail();
        $manager = $this->makeUser('manager');
        $this->assertFalse($manager->canViewProfit());

        // Dashboards hide Total Stock Cost Value
        Livewire::actingAs($manager)
            ->test(RetailDashboard::class)
            ->assertDontSee('Net Profit (Admin)')
            ->assertDontSee('Total Stock Cost Value');

        Livewire::actingAs($manager)
            ->test(BatteryDashboard::class)
            ->assertDontSee('Net Profit (Admin)')
            ->assertDontSee('Total Stock Cost Value');

        // Income & Expense Reports hide NET PROFIT
        Livewire::actingAs($manager)
            ->test(RetailIncomeExpenseReport::class)
            ->assertDontSee('NET PROFIT');

        Livewire::actingAs($manager)
            ->test(BatteryIncomeExpenseReport::class)
            ->assertDontSee('NET PROFIT');

        // Stock Out Reports hide Total Cost Value & Cost Price
        Livewire::actingAs($manager)
            ->test(RetailStockOutReport::class)
            ->assertDontSee('Total Cost Value')
            ->assertDontSee('Cost Price');

        Livewire::actingAs($manager)
            ->test(BatteryStockOutReport::class)
            ->assertDontSee('Total Cost Value')
            ->assertDontSee('Cost Price');

        // Stock Overview hides Total Cost Value, Cost Price, AND strips "cost" from data-rows JSON
        $retailStockHtml = Livewire::actingAs($manager)
            ->test(RetailStockOverview::class)
            ->assertDontSee('Total Cost Value')
            ->assertDontSee('Cost Price')
            ->html();
        $this->assertStringNotContainsString('&quot;cost&quot;:', $retailStockHtml);
        $this->assertStringNotContainsString('"cost":', $retailStockHtml);

        $batteryStockHtml = Livewire::actingAs($manager)
            ->test(BatteryStockOverview::class)
            ->assertDontSee('Total Cost Value')
            ->assertDontSee('Cost Price')
            ->html();
        $this->assertStringNotContainsString('&quot;cost&quot;:', $batteryStockHtml);
        $this->assertStringNotContainsString('"cost":', $batteryStockHtml);

        // Product Lists hide Cost Price & Total Cost Price and preserve DB cost_price on non-admin edit
        $rBrand = RetailBrand::create(['name' => 'Cost Hide Brand', 'status' => 'active', 'user_id' => $admin->id]);
        $rCat = RetailCategory::create(['category_name' => 'Cost Hide Cat', 'status' => 'active', 'user_id' => $admin->id]);
        $rUnit = RetailUnit::first() ?? RetailUnit::create(['unit_name' => 'Pcs', 'status' => 'active', 'user_id' => $admin->id]);
        $rProd = RetailProduct::create([
            'product_name' => 'Hidden Cost Pipe',
            'quantity' => '5',
            'cost_price' => '777.50',
            'sell_price' => '1100.00',
            'status' => 'active',
            'product_code' => ['HIDE-R1'],
            'brand_id' => $rBrand->id,
            'category_id' => $rCat->id,
            'unit_id' => $rUnit->id,
            'user_id' => $admin->id,
        ]);

        Livewire::actingAs($manager)
            ->test(RetailProductList::class)
            ->assertDontSee('Cost Price')
            ->assertDontSee('Total Cost Price')
            ->call('openEdit', $rProd->id)
            ->set('sell_price', '1150.00')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('777.50', (string) $rProd->fresh()->cost_price);

        Livewire::actingAs($manager)
            ->test(BatteryProductList::class)
            ->assertDontSee('Cost Price')
            ->assertDontSee('Total Cost Price');

        // Return Management: user with return_list but WITHOUT purchase cannot view/switch to Purchase Return tab
        $returnOnlyUser = $this->makeUser('cashier', [
            'permissions' => [
                'return' => true,
                'return_list' => true,
                'purchase' => false,
                'purchase_entry' => false,
            ],
        ]);

        Livewire::actingAs($returnOnlyUser)
            ->test(RetailReturnManagement::class)
            ->assertDontSee('Purchase Returns')
            ->call('switchTab', 'purchase')
            ->assertForbidden();

        Livewire::actingAs($returnOnlyUser)
            ->test(BatteryReturnManagement::class)
            ->assertDontSee('Purchase Returns')
            ->call('switchTab', 'purchase')
            ->assertForbidden();
    }

    /**
     * NEW-17:
     * Investor routes & CRUD are strictly admin-only; granular child permissions and cross-module
     * POS/Invoice inline quick actions enforce exact sub-permissions.
     */
    public function test_granular_permissions_and_admin_only_investor_enforcement(): void
    {
        $admin = User::where('email', 'admin@gmail.com')->firstOrFail();
        $managerWithReport = $this->makeUser('manager'); // Has perm:report, NOT admin

        // Non-admin with perm:report is blocked from Investor routes & Livewire components
        $this->actingAs($managerWithReport)->get(route('retail.investors'))->assertForbidden();
        $this->actingAs($managerWithReport)->get(route('retail.invests'))->assertForbidden();

        Livewire::actingAs($managerWithReport)
            ->test(RetailInvestorInfoList::class)
            ->assertForbidden();

        Livewire::actingAs($managerWithReport)
            ->test(RetailInvestList::class)
            ->assertForbidden();

        // Admin CAN access Investor routes
        $this->actingAs($admin)->get(route('retail.investors'))->assertOk();
        $this->actingAs($admin)->get(route('retail.invests'))->assertOk();

        // Granular child route check: product_list=true, brand_list=false
        $catalogPartial = $this->makeUser('cashier', [
            'permissions' => [
                'product' => true,
                'product_list' => true,
                'brand_list' => false,
            ],
        ]);
        $this->actingAs($catalogPartial)->get(route('retail.products'))->assertOk();
        $this->actingAs($catalogPartial)->get(route('retail.brands'))->assertForbidden();

        // Cashier without product_list / customer_list / return_list cannot invoke POS/Invoice quick mutations
        $strictCashier = $this->makeUser('cashier', [
            'permissions' => [
                'pos' => true,
                'pos_terminal' => true,
                'invoice_list' => true,
                'product' => false,
                'product_list' => false,
                'customer' => false,
                'customer_list' => false,
                'return' => false,
                'return_list' => false,
            ],
        ]);

        Livewire::actingAs($strictCashier)
            ->test(RetailPosTerminal::class)
            ->call('createQuickProduct')
            ->assertForbidden();

        Livewire::actingAs($strictCashier)
            ->test(RetailPosTerminal::class)
            ->call('createQuickCustomer')
            ->assertForbidden();

        Livewire::actingAs($strictCashier)
            ->test(RetailInvoiceList::class)
            ->call('submitReturn')
            ->assertForbidden();

        Livewire::actingAs($strictCashier)
            ->test(BatteryPosTerminal::class)
            ->call('createQuickProduct')
            ->assertForbidden();

        Livewire::actingAs($strictCashier)
            ->test(BatteryPosTerminal::class)
            ->call('createQuickCustomer')
            ->assertForbidden();

        Livewire::actingAs($strictCashier)
            ->test(BatteryInvoiceList::class)
            ->call('submitReturn')
            ->assertForbidden();
    }

    /**
     * NEW-14 + NEW-24 + NEW-25:
     * 1. Regular admin cannot access or clear Activity Logs (developer-only).
     * 2. Hidden developer account cannot be modified by non-developers (model updating guard).
     * 3. LoginPage::authenticate() enforces rate limiting after 5 failed attempts.
     */
    public function test_activity_log_is_developer_only_and_developer_model_guard_and_login_rate_limit_work(): void
    {
        $admin = User::where('email', 'admin@gmail.com')->firstOrFail();
        $dev = User::where('email', User::DEVELOPER_EMAIL)->firstOrFail();

        // 1. Regular admin blocked from Activity Log route & Livewire component
        $this->actingAs($admin)->get(route('settings.activity-log'))->assertForbidden();
        Livewire::actingAs($admin)
            ->test(UserActivityLogPage::class)
            ->assertForbidden();

        // Developer CAN access Activity Log
        $this->actingAs($dev)->get(route('settings.activity-log'))->assertOk();
        Livewire::actingAs($dev)
            ->test(UserActivityLogPage::class)
            ->assertOk();

        // 2. Developer model updating guard blocks non-developer modification
        $this->actingAs($admin);
        $caughtUpdateGuard = false;
        try {
            $dev->update(['role' => 'staff', 'status' => 'pending']);
        } catch (\RuntimeException) {
            $caughtUpdateGuard = true;
        }
        $this->assertTrue($caughtUpdateGuard, 'Expected RuntimeException when non-developer attempts to update hidden developer account.');
        $dev->refresh();
        $this->assertSame('super_admin', $dev->role);
        $this->assertSame('approved', $dev->status);

        // 3. Login rate-limiting (5 failed attempts -> 6th throttled)
        $this->post(route('logout'));
        $email = 'ratelimit.batch1@marss.local';
        $throttleKey = 'login:'.$email.'|127.0.0.1';
        RateLimiter::clear($throttleKey);

        try {
            for ($i = 1; $i <= 5; $i++) {
                Livewire::test(LoginPage::class)
                    ->set('email', $email)
                    ->set('password', 'wrong-password-'.$i)
                    ->call('authenticate')
                    ->assertSet('errorMessage', 'Invalid email/mobile or password. Please try again.');
            }

            $sixth = Livewire::test(LoginPage::class)
                ->set('email', $email)
                ->set('password', 'wrong-password-6')
                ->call('authenticate');

            $this->assertStringContainsString('Too many failed login attempts', (string) $sixth->get('errorMessage'));
        } finally {
            RateLimiter::clear($throttleKey);
        }
    }
}
