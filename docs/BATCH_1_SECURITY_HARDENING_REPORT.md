# MARSS Corp V2 — Batch 1 Security, Livewire 4 RBAC, COGS & File-Delete Hardening Report

- **Date:** 2026-12-15
- **Workspace:** `d:\Running Works\04. Clients Back-end Projects - 2025\PHP - Laravel\MARSS Corp\marsscorp-retailshop-mgm`
- **Runtime Stack:** PHP `8.3.30` | Laravel `13.43.0` | Livewire `4.4.8` | PHPUnit `12.5.44` | Vite `8.3.8`
- **Batch Scope:** **Batch 1 ONLY** — `NEW-12`, `NEW-13`, `NEW-14`, `NEW-15`, `NEW-16`, `NEW-17`, `NEW-23`, `NEW-24`, `NEW-25`
- **Overall Verdict:** **PASS — 38 / 38 PHPUnit Tests Passed (405 Assertions), 66 / 66 PHP Files Linted Clean, Vite Production Bundle Built Clean**

---

## 1. Git Branch & Safety Verification

| Check | Result |
| --- | --- |
| Active Branch | `v2-fresh-rewrite` |
| `main` Branch Commit | `bc34bd0df17ee332007583fbab1c7b96e9c8e3fb` (`update: all work done`) — **Untouched** |
| `HEAD` Commit | `bc34bd0df17ee332007583fbab1c7b96e9c8e3fb` — **No commit created** |
| `git push` Executed? | **NO** |
| Production Touched? | **NO** |
| Out-of-Scope Files Modified? | **NO** (see Section 3) |

---

## 2. Ticket-by-Ticket Verification Matrix (All 9 Batch 1 Tickets)

| Ticket | Severity | Title | Fix Implemented | Automated Test Coverage | Status |
| --- | --- | --- | --- | --- | --- |
| **NEW-12** | P0 | Livewire 4 Persistent Middleware & Action-Level RBAC | Registered `EnsureApproved`, `CheckPermission`, `EnsureAdmin`, and `EnsureDeveloper` via `Livewire::addPersistentMiddleware(...)` in `app/Providers/AppServiceProvider.php`. Changed `CheckPermission` to always `abort(403)` (Livewire 4 `Utils::applyMiddleware()` ignores `JsonResponse`). Created shared `app/Livewire/Concerns/AuthorizesActions.php` trait and enforced server-side authorization (`authorizeApproved`, `authorizePermission`, `authorizeAdmin`, `authorizeDeveloper`) across all mutating public Livewire actions in Retail, Battery, and Shared modules. | `SecurityHardeningTest::test_revoked_user_is_logged_out_without_redirect_loop_and_blocked_on_profile_and_livewire_update` (verifies `Livewire::getPersistentMiddleware()` AND real HTTP `POST` to Livewire 4 update endpoint with `X-Livewire: true` returning `403` after permission revocation) | **PASS** |
| **NEW-13** | P0 | Quick-Staff Privilege Escalation & Unvalidated User Creation | Hardened `RetailExpenseList::saveQuickStaff()` and `BatteryExpenseList::saveQuickStaff()`: enforced `$this->authorizePermission('expense_list')`, ignored client `$quickStaffRole`, hardcoded `'role' => 'staff'` and `'status' => 'pending'`, validated unique email, explicitly blocked `User::DEVELOPER_EMAIL`, generated random hashed password, and logged via `ActivityLogger`. Locked `$editingId` and `$deletingId` with `#[Locked]`. | `SecurityHardeningTest::test_quick_staff_privilege_escalation_and_developer_email_spoofing_are_blocked` | **PASS** |
| **NEW-14** | P0 | Hardcoded Plaintext Developer Password & Developer Account Tampering | Removed hardcoded `'Developer@2027!'` from `database/migrations/2026_11_21_000002_create_hidden_developer_user.php`; switched to `env('DEVELOPER_INITIAL_PASSWORD')` with `firstOrCreate` (skips with `Log::warning` if unset or already exists) and documented `DEVELOPER_INITIAL_PASSWORD=` in `.env.example`. Added `static::updating(...)` model guard in `app/Models/Shared/User.php` throwing `\RuntimeException` if a non-developer attempts to modify the hidden developer record. | `SecurityHardeningTest::test_activity_log_is_developer_only_and_developer_model_guard_and_login_rate_limit_work` | **PASS** |
| **NEW-15** | P0 | Arbitrary File Deletion via Untrusted Livewire Image Properties | Applied `#[Locked]` to `$editingId`, `$existingImage` / `$existingLogo`, and delete target IDs across all 10 image-handling catalog/customer/supplier Livewire components (`RetailBrandList`, `BatteryBrandList`, `RetailCategoryList`, `BatteryCategoryList`, `RetailCustomerList`, `BatteryCustomerList`, `RetailSupplierList`, `BatterySupplierList`, `RetailProductList`, `BatteryProductList`). Rewrote `save()` in all 10 components to load the authoritative old image path directly from the DB record (`$existing?->logo` / `$existing?->img_url`) rather than trusting component state. | `SecurityHardeningTest::test_locked_image_properties_and_db_authoritative_paths_prevent_arbitrary_file_deletion` (confirms `CannotUpdateLockedPropertyException` AND confirms sentinel file on disk survives upload) | **PASS** |
| **NEW-16** | P0 | Cashier COGS Leakage in POS & Historical COGS Tampering in Invoice Edit | Stripped `'cost_price'` from `$cart` items and `restoreHeldOrder()` in `RetailPosTerminal` and `BatteryPosTerminal` when `!$user->canViewProfit()`; wrapped `Cost:` / `Cost Price` UI elements in `@if($canViewProfit)`. Removed `'price'` from `$editItems` and stripped client `'price'` in `RetailInvoiceList::submitFullEdit()` and `BatteryInvoiceList::submitFullEdit()`. Hardened `RetailSalesService::updateFullInvoice()` and `BatterySalesService::updateFullInvoice()` to NEVER trust client-supplied `'price'` — always preserving `$matchedDetail->price` on existing lines and DB `$product->cost_price` on newly added lines. | `SecurityHardeningTest::test_cashier_cannot_see_cogs_in_pos_or_tamper_historical_cogs_on_invoice_edit` (covers both Retail and Battery POS, Invoice Edit payload, and direct service tamper with `'price' => '0.01'`) | **PASS** |
| **NEW-17** | P0 | Granular Sub-Permissions, Cross-Module Quick-Actions & Investor Admin Lock | Enforced granular `PermissionRegistry::GROUPS` child permissions on `routes/retail.php` and `routes/battery.php` (e.g. `product_list`, `brand_list`, `category_list`, `unit_list`, `stock_overview`, `pos_terminal`, `invoice_list`, `customer_list`, `customer_due_collection`, `supplier_list`, `due_payment`, `purchase_entry`, `expense_list`, `expense_category`, `return_list`, `opening_balance`). Moved `retail.investors` and `retail.invests` under `middleware('admin')` and gated `RetailInvestorInfoList` & `RetailInvestList` with `authorizeAdmin()`. Guarded inline quick-actions (`createQuickProduct`, `createQuickCustomer`, `submitReturn`, quick supplier/brand/category/expense-type) with their exact target permissions and hid unauthorized buttons in Blade. | `SecurityHardeningTest::test_granular_permissions_and_admin_only_investor_enforcement` | **PASS** |
| **NEW-23** | P1 | Profit & Cost Valuation Leaks in Non-Admin Views & Export Payloads | Gated `NET PROFIT` & COGS in `RetailIncomeExpenseReport` / `BatteryIncomeExpenseReport` (both PHP collection stripping & Blade), `Total Stock Cost Value` in `RetailDashboard` / `BatteryDashboard`, `Total Cost Value` & `Cost Price` in `RetailStockOutReport` / `BatteryStockOutReport`, `Total Cost Value`, `Cost Price` & `data-rows` JSON `'cost'` key in `RetailStockOverview` / `BatteryStockOverview` (+ updated `window.marssStockOverviewExport` in `resources/js/app.js` to omit Cost Price column in Excel/PDF/Print when `'cost'` key is absent), `Cost Price` / `Total Cost Price` / edit modal / quick view in `RetailProductList` / `BatteryProductList` (preserving DB `cost_price` on non-admin edit), and hid/blocked Purchase Return tab in `RetailReturnManagement` / `BatteryReturnManagement` when user lacks `purchase` permission. | `SecurityHardeningTest::test_non_admin_cannot_see_profit_or_cost_valuation_in_views_or_export_payloads` | **PASS** |
| **NEW-24** | P1 | Activity Log RBAC Alignment & Developer Visibility Isolation | Changed `settings.activity-log` route in `routes/web.php` from `admin` to `developer`, enforced `authorizeDeveloper()` in `UserActivityLogPage` (`mount`, `clearAllLogs`, `render`), and updated `sidebar-retail.blade.php` & `sidebar-battery.blade.php` to display Activity Log only for `isDeveloper()`. Updated `AuthenticationAndRbacTest` L90–99 accordingly. | `AuthenticationAndRbacTest` + `SecurityHardeningTest::test_activity_log_is_developer_only_and_developer_model_guard_and_login_rate_limit_work` | **PASS** |
| **NEW-25** | P1 | Revoked-User 302 Loop, Unprotected Profile Route & Login Rate Limiting | Created `app/Http/Middleware/EnsureApproved.php` (aliased as `'approved'` in `bootstrap/app.php`) and updated `CheckPermission`, `EnsureAdmin`, `EnsureDeveloper` so unapproved/revoked users have `Auth::logout()`, session invalidation, and CSRF token regeneration before redirecting to `route('login')` with error flash — eliminating the 302 redirect loop. Applied `approved` middleware to `/`, `/admin-dashboard-user-profile`, settings, location, Retail, and Battery route groups; enforced `authorizeApproved()` in `UserProfilePage`. Added `RateLimiter` throttling (5 failed attempts / 60s per email + IP) to `LoginPage::authenticate()` and displayed flashed session errors in `LoginPage::mount()`. | `SecurityHardeningTest::test_revoked_user_is_logged_out_without_redirect_loop_and_blocked_on_profile_and_livewire_update` + `test_activity_log_is_developer_only_and_developer_model_guard_and_login_rate_limit_work` | **PASS** |

---

## 3. Strict Scope Boundary Compliance Check (Batch 2–6 Files Untouched)

Verified via filesystem modification timestamps (`LastWriteTime` unchanged from V2 baseline `2026-11-21 11:53:42`):

- `app/Services/Retail/RetailReportService.php` — **UNTOUCHED**
- `app/Services/Battery/BatteryReportService.php` — **UNTOUCHED**
- `app/Support/DateFilter.php` — **UNTOUCHED**
- `app/Support/Money.php` — **UNTOUCHED**
- `app/Services/Retail/RetailPurchaseService.php` — **UNTOUCHED**
- `app/Services/Battery/BatteryPurchaseService.php` — **UNTOUCHED**
- `app/Services/Retail/RetailDueCollectionService.php` — **UNTOUCHED**
- `app/Services/Battery/BatteryDueCollectionService.php` — **UNTOUCHED**
- `app/Services/Retail/RetailReturnService.php` — **UNTOUCHED**
- `app/Services/Battery/BatteryReturnService.php` — **UNTOUCHED**
- `app/Services/Retail/RetailStockService.php` — **UNTOUCHED**
- `app/Services/Battery/BatteryStockService.php` — **UNTOUCHED**
- `app/Http/Controllers/Retail/RetailPrintController.php` & `BatteryPrintController.php` — **UNTOUCHED**
- `composer.json` & `composer.lock` — **UNTOUCHED** (no `laravel/boost` or packages installed)

---

## 4. Per-File Summary of Batch 1 Changes (86 Files: 3 Created, 83 Updated)

### A. Newly Created Files (3)
1. `app/Http/Middleware/EnsureApproved.php` — Approval/revocation enforcement with clean logout + session invalidation (`NEW-12`, `NEW-25`).
2. `app/Livewire/Concerns/AuthorizesActions.php` — Shared Livewire action-level RBAC helper trait (`NEW-12`, `NEW-17`, `NEW-24`, `NEW-25`).
3. `tests/Feature/Auth/SecurityHardeningTest.php` — 7 comprehensive security regression tests covering all 9 Batch 1 tickets.

### B. Middleware, Bootstrap, Provider, Routes, Model, Migration & Env (11)
- `app/Http/Middleware/CheckPermission.php` — Always `abort(403)` for Livewire 4 compatibility; clean logout on revoked status.
- `app/Http/Middleware/EnsureAdmin.php` — Clean logout on revoked status; strict `isAdmin()` enforcement.
- `app/Http/Middleware/EnsureDeveloper.php` — Clean logout on revoked status; strict `isDeveloper()` enforcement.
- `bootstrap/app.php` — Registered `'approved' => EnsureApproved::class` middleware alias.
- `app/Providers/AppServiceProvider.php` — Registered all 4 RBAC/approval middlewares as Livewire 4 persistent middleware.
- `routes/web.php` — Applied `approved` middleware on `/`, profile, settings, and location routes; moved `settings.activity-log` under `developer`.
- `routes/retail.php` — Applied `approved` middleware, granular child permissions, and moved `retail.investors` / `retail.invests` under `admin`.
- `routes/battery.php` — Applied `approved` middleware and granular child permissions across all Battery routes.
- `app/Models/Shared/User.php` — Added `static::updating` guard protecting hidden developer account from non-developer modification.
- `database/migrations/2026_11_21_000002_create_hidden_developer_user.php` — Replaced hardcoded plaintext password with `env('DEVELOPER_INITIAL_PASSWORD')` + `firstOrCreate` + warning skip.
- `.env.example` — Added `DEVELOPER_INITIAL_PASSWORD=` placeholder comment.

### C. Sales Services (2)
- `app/Services/Retail/RetailSalesService.php` — `updateFullInvoice()` ignores client `'price'`, preserving historical `order_details.price` on existing lines and DB `cost_price` on newly added lines (`NEW-16`).
- `app/Services/Battery/BatterySalesService.php` — Identical historical COGS protection in Battery `updateFullInvoice()` (`NEW-16`).

### D. Livewire Components (50)
- **Shared (5):** `LoginPage.php` (rate limiting + flashed error display), `UserProfilePage.php` (`authorizeApproved`), `UserActivityLogPage.php` (`authorizeDeveloper`), `UserRoleManagementPage.php` (`authorizeDeveloper` + `#[Locked]`), `LocationManagerPage.php` (`authorizePermission('settings')` + `#[Locked]`).
- **Retail Catalog & Inventory (5):** `RetailBrandList.php`, `RetailCategoryList.php`, `RetailSubCategoryList.php`, `RetailProductList.php`, `RetailStockOverview.php` — `AuthorizesActions`, `#[Locked]` IDs/image paths, DB-authoritative old image deletion, non-admin cost/valuation hiding & DB cost preservation.
- **Battery Catalog & Inventory (6):** `BatteryBrandList.php`, `BatteryCategoryList.php`, `BatterySubCategoryList.php`, `BatteryUnitList.php`, `BatteryProductList.php`, `BatteryStockOverview.php` — identical hardening for Battery catalog & stock.
- **Retail POS, Invoices, Purchases, Returns, Customers, Suppliers, Expenses, Finance, Investments, Dashboard & Reports (18):** `RetailPosTerminal.php`, `RetailInvoiceList.php`, `RetailPurchaseList.php`, `RetailReturnManagement.php`, `RetailCustomerList.php`, `RetailCustomerDueList.php`, `RetailCustomerProfile.php`, `RetailSupplierList.php`, `RetailSupplierDueList.php`, `RetailSupplierProfile.php`, `RetailExpenseList.php`, `RetailExpenseTypeList.php`, `RetailOpeningBalanceList.php`, `RetailInvestorInfoList.php`, `RetailInvestList.php`, `RetailDashboard.php`, `RetailIncomeExpenseReport.php`, `RetailStockOutReport.php`.
- **Battery POS, Invoices, Purchases, Returns, Customers, Suppliers, Expenses, Finance, Dashboard & Reports (16):** `BatteryPosTerminal.php`, `BatteryInvoiceList.php`, `BatteryPurchaseList.php`, `BatteryReturnManagement.php`, `BatteryCustomerList.php`, `BatteryCustomerDueList.php`, `BatteryCustomerProfile.php`, `BatterySupplierList.php`, `BatterySupplierDueList.php`, `BatterySupplierProfile.php`, `BatteryExpenseList.php`, `BatteryExpenseTypeList.php`, `BatteryOpeningBalanceList.php`, `BatteryDashboard.php`, `BatteryIncomeExpenseReport.php`, `BatteryStockOutReport.php`.

### E. Blade Views & Frontend JS (19)
- **Sidebars (2):** `resources/views/layouts/partials/sidebar-retail.blade.php`, `sidebar-battery.blade.php` — Activity Log strictly hidden from non-developers (`isDeveloper()`).
- **Retail Views (8):** `retail-pos-terminal.blade.php`, `retail-invoice-list.blade.php`, `retail-dashboard.blade.php`, `retail-income-expense-report.blade.php`, `retail-stock-out-report.blade.php`, `retail-stock-overview.blade.php`, `retail-product-list.blade.php`, `retail-return-management.blade.php`.
- **Battery Views (8):** `battery-pos-terminal.blade.php`, `battery-invoice-list.blade.php`, `battery-dashboard.blade.php`, `battery-income-expense-report.blade.php`, `battery-stock-out-report.blade.php`, `battery-stock-overview.blade.php`, `battery-product-list.blade.php`, `battery-return-management.blade.php`.
- **Frontend Export JS (1):** `resources/js/app.js` — `window.marssStockOverviewExport` (`excel()`, `pdf()`, `print()`) dynamically detects presence of `cost` key in `data-rows` JSON and omits the Cost Price column/footer for non-admin exports (+ rebuilt `public/build/` via `npm run build`).

### F. Updated Existing Test (1)
- `tests/Feature/Auth/AuthenticationAndRbacTest.php` — Updated L90–99 (`test_admin_can_access_profit_metrics_but_not_developer_only_logs_or_user_management`) to assert `403 Forbidden` for regular `admin` on `settings.activity-log` per `NEW-24`.

---

## 5. Git Diff Summary (`v2-fresh-rewrite` vs `HEAD bc34bd0`)

Because `v2-fresh-rewrite` holds the entire uncommitted V2 rewrite relative to V1 `bc34bd0`, `git diff --stat` reflects both the V2 rewrite and Batch 1 changes:

```text
# Tracked core files touched in Batch 1 (vs V1 HEAD bc34bd0):
 .env.example                         |   10 +-
 app/Providers/AppServiceProvider.php |   33 +-
 bootstrap/app.php                    |   35 +-
 resources/js/app.js                  | 1376 ++++++++++++++++++++++++++++++++--
 routes/battery.php                   |  144 ++--
 routes/web.php                       |  242 ++----

# Overall working tree on v2-fresh-rewrite (uncommitted vs V1 HEAD bc34bd0):
 609 files changed, 6725 insertions(+), 222204 deletions(-)
 Total `git status --short` entries: 660 (V2 rewrite + Batch 1)
```

---

## 6. Verification Command Outputs

### 6.1 Full PHPUnit Test Suite (`php artisan test --testdox`)

```text
PHPUnit 12.5.44 by Sebastian Bergmann and contributors.
Runtime: PHP 8.3.30
Configuration: D:\Running Works\04. Clients Back-end Projects - 2025\PHP - Laravel\MARSS Corp\marsscorp-retailshop-mgm\phpunit.xml
Time: 00:11.364, Memory: 70.00 MB

All Modules Render (Tests\Feature\Smoke\AllModulesRender)
 ✔ All shared retail and battery routes render http 200 for admin

Authentication And Rbac (Tests\Feature\Auth\AuthenticationAndRbac)
 ✔ Guest is redirected to login page
 ✔ Pending user cannot authenticate
 ✔ Cashier login redirects to pos and enforces server side rbac
 ✔ Manager cannot access admin activity log or profit metrics
 ✔ Admin can access profit metrics but not developer only logs or user management
 ✔ Hidden developer account has full access is hidden and cannot be deleted
 ✔ Logout invalidates session

Battery Financial (Tests\Feature\Financial\BatteryFinancial)
 ✔ Battery pos purchase return and split work without legacy crashes
 ✔ Battery fifo and ledger reconcile without double counting
 ✔ Battery pos blocks negative stock
 ✔ Fin13 battery full invoice edit preserves delivery return adj return qty created at and multi payment history
 ✔ Fin14 battery customer and supplier profiles include all direct payments without fifo summary duplicates
 ✔ Fin15 battery purchase return validates current stock and rolls back multi item tx on failure

Cross Module Isolation (Tests\Feature\Isolation\CrossModuleIsolation)
 ✔ All twelve cross module isolation guarantees

Example (Tests\Feature\Example)
 ✔ Root redirects unauthenticated visitor to login

Example (Tests\Unit\Example)
 ✔ That true is true

Livewire End To End Workflows (Tests\Feature\Livewire\LivewireEndToEndWorkflows)
 ✔ Retail pos creates order and redirects to retail invoice print
 ✔ Battery pos creates isolated order and redirects to battery invoice print
 ✔ Battery expense type saves without nonexistent status column
 ✔ Retail product list prevents duplicate barcode

Money And Permissions (Tests\Unit\MoneyAndPermissions)
 ✔ Bcmath decimal arithmetic avoids float drift
 ✔ Bd currency formatting and taka words
 ✔ Role permissions and admin profit isolation

Retail Financial (Tests\Feature\Financial\RetailFinancial)
 ✔ Purchase weighted average cost and split invoice
 ✔ Pos sale blocks insufficient stock and calculates exact totals
 ✔ Sales return synchronizes due and purchase return never double deducts supplier
 ✔ Fifo collection has zero double counting and ledger balances with receipt payment
 ✔ Fin13 retail full invoice edit preserves delivery return adj return qty created at and multi payment history
 ✔ Fin14 retail customer and supplier profiles include all direct payments without fifo summary duplicates
 ✔ Fin15 retail purchase return validates current stock and rolls back multi item tx on failure

Security Hardening (Tests\Feature\Auth\SecurityHardening)
 ✔ Revoked user is logged out without redirect loop and blocked on profile and livewire update
 ✔ Quick staff privilege escalation and developer email spoofing are blocked
 ✔ Locked image properties and db authoritative paths prevent arbitrary file deletion
 ✔ Cashier cannot see cogs in pos or tamper historical cogs on invoice edit
 ✔ Non admin cannot see profit or cost valuation in views or export payloads
 ✔ Granular permissions and admin only investor enforcement
 ✔ Activity log is developer only and developer model guard and login rate limit work

OK (38 tests, 405 assertions)
```

### 6.2 PHP Syntax Lint Across All Batch 1 PHP Files

```text
Linted 66 PHP files. Failures: 0
```

### 6.3 Vite Production Asset Build (`npm run build`)

```text
vite v8.3.8 building client environment for production...
✓ 293 modules transformed.
public/build/manifest.json                                 2.32 kB │ gzip:   0.50 kB
public/build/assets/app-BOw71Vfc.css                     307.34 kB │ gzip:  56.30 kB
public/build/assets/app-D2PsKlN6.js                    1,908.65 kB │ gzip: 565.45 kB
✓ built in 1.78s
```

---

## 7. Next Step Readiness

- **Batch 1 Status:** **COMPLETE & VERIFIED** (uncommitted on `v2-fresh-rewrite`, ready for architect review before proceeding to **Batch 2 — Financial Math, Accounting & Reporting Fixes**).
- **Important Deployment Reminder (`NEW-14`):** Before running migrations on a brand-new database, set `DEVELOPER_INITIAL_PASSWORD=<strong-secret>` in `.env` (existing databases with the developer user already seeded will safely skip without error).
