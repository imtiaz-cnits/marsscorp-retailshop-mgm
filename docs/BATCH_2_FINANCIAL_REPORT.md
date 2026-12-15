# MARSS Corp V2 — Batch 2 Financial Math, Reporting, Opening Balance, Overpayment & Timezone Report

- **Date:** 2026-12-15
- **Workspace:** `d:\Running Works\04. Clients Back-end Projects - 2025\PHP - Laravel\MARSS Corp\marsscorp-retailshop-mgm`
- **Runtime Stack:** PHP `8.3.30` | Laravel `13.43.0` | Livewire `4.4.8` | PHPUnit `12.5.44`
- **Batch Scope:** **Batch 2 ONLY** — `NEW-07`, `NEW-08`, `NEW-09`, `NEW-10`, `NEW-11`, `NEW-26`, `NEW-27`
- **Overall Verdict:** **PASS — 46 / 46 PHPUnit Tests Passed (547 Assertions), 30 / 30 Batch 2 PHP Files Linted Clean**

---

## 1. Git Branch & Safety Verification

| Check | Result |
| --- | --- |
| Active Branch | `v2-fresh-rewrite` |
| `main` Branch Commit | `bc34bd0df17ee332007583fbab1c7b96e9c8e3fb` (`update: all work done`) — **Untouched** |
| `HEAD` Commit | `bc34bd0df17ee332007583fbab1c7b96e9c8e3fb` — **No commit created** |
| `git push` Executed? | **NO** |
| Batch 1 Security / RBAC Logic Touched? | **NO** (`AuthorizesActions`, `SafeImageUploadService`, `RetailSalesService`, `BatterySalesService` untouched) |
| Batch 3–6 Files Touched? | **NO** (`*PurchaseService`, `*ReturnService`, `*StockService`, Print Controllers, `.gitignore`, `composer.json` untouched) |

---

## 2. Ticket-by-Ticket Verification Matrix (All 7 Batch 2 Tickets)

| Ticket | Severity | Title | Fix Implemented | Automated Test Coverage | Status |
| --- | --- | --- | --- | --- | --- |
| **NEW-07** | P0 | Sales Return Discount Reversal in ALL 4 Profit Reports (Retail & Battery) | Added grouped subquery helpers `returnedDiscountSubquery()` (safe `CAST(COALESCE(NULLIF(TRIM(discount_amount), ''), '0') AS DECIMAL(15,2))` grouped by `order_id`, zero Cartesian joins) and `effectiveDiscountSql()` / `effectiveDiscountForOrder()` in both `RetailReportService` and `BatteryReportService`. Deducted `remaining_invoice_discount = GREATEST(0, o.discount_amount - returned_discount)` consistently across `periodKpis()`, `trendSeries()`, `salesReport()`, and `incomeExpenseSummary()`. | `Batch2FinancialAccuracyTest::test_full_return_of_discounted_invoice_yields_zero_profit_across_all_four_reports` (`0.00` profit, not `-200.00`) + `test_partial_return_proportional_discount_reversal_matches_order_160_across_all_four_reports` (`555.00 - (20.00 - 7.79) = 542.79`, not `535.00`) across all 4 methods in Retail & Battery | **PASS** |
| **NEW-08** | P0 | Due-Collection Discounts Included in ALL 4 Profit & Discount Reports (Retail & Battery) | Added grouped subquery helper `paymentDiscountSubquery()` (`SUM(order_payment_details.discount_amount)` / `battery_order_payment_details.discount_amount` grouped by `order_id`) and combined into canonical `effective_discount = remaining_invoice_discount + due_collection_discount` across `periodKpis()`, `trendSeries()`, `salesReport()`, and `incomeExpenseSummary()` in both Retail and Battery. Eager-loaded `payments` in `salesReport()`. | `Batch2FinancialAccuracyTest::test_due_collection_discounts_are_deducted_across_all_four_reports` (inv disc `20.00` + collection disc `50.00` = `70.00` effective discount; profit `400.00 - 70.00 = 330.00` across all 4 methods in Retail & Battery) | **PASS** |
| **NEW-09** | P0 | Continuous Zero-Anchor Roll-Forward Opening Balance + Safe Anchor Save | Updated `openingBalanceForDate()` in both `RetailReportService` and `BatteryReportService` so when no manual anchor exists on or before `$target`, it delegates to `netCashFlowBefore($target)` (`date < $target`, via shared `netCashFlowRange(null, $prevDay)`), guaranteeing `Day N Closing === Day N+1 Opening` with or without anchor rows. Hardened `RetailOpeningBalanceList::save()` and `BatteryOpeningBalanceList::save()` to prevent SQL `1062` duplicate-key crashes on `(date, user_id)` (updating existing same-date same-user record with explicit toast on create, and validating duplicate-date conflicts on edit). | `Batch2FinancialAccuracyTest::test_zero_anchor_opening_balance_rolls_forward_and_duplicate_save_avoids_sql_1062` (both Retail & Battery zero-anchor continuity + duplicate Livewire anchor saves) | **PASS** |
| **NEW-10** | P0 | `dailyReceiptPayment()` vs `dailyLedger()` vs `netCashFlowBetween()` Parity & Supplier Name Collision | Replaced `INNER JOIN` on `suppliers` and `expense_types` in `dailyReceiptPayment()` with `LEFT JOIN` + `COALESCE(..., 'Unknown Supplier')` / `COALESCE(..., 'Uncategorized')`. Unified orphan-purchase filtering (`INNER JOIN purchases` / `battery_purchases` or `whereHas('purchase')`) and positive-amount filtering (`CAST(COALESCE(..., 0) AS DECIMAL(15,2)) > 0`) across all 5 cash-flow methods (`periodKpis`, `netCashFlowBetween`, `netCashFlowBefore`, `dailyLedger`, `dailyReceiptPayment`) in Retail and Battery. Aggregated supplier payments by `supplier_id` first, disambiguating duplicate names as `"Name (#id)"` in `supplier_payments` (preserving Blade `array<string, string>` compatibility) and exposing `supplier_payments_by_id`. | `Batch2FinancialAccuracyTest::test_daily_receipt_payment_matches_daily_ledger_with_missing_parents_duplicate_suppliers_and_orphans` (duplicate supplier names, missing supplier, missing expense_type, orphan purchase_payment_details row in both Retail & Battery) | **PASS** |
| **NEW-11** | P0 | Atomic Overpayment & Zero-Target Due Collection Guards | Inside `DB::transaction()` right after acquiring `lockForUpdate()` locks in `RetailDueCollectionService` & `BatteryDueCollectionService` (`collectCustomerDue()` & `paySupplierDue()`), computed exact `$targetDue` for `$collectionType` (`'previous'`, `'invoice'`/`'purchase'`, `'all'`) and threw `\InvalidArgumentException` if `$targetDue <= 0`, `paid + discount <= 0`, or `paid + discount > $targetDue`. Removed raw `(float)` + `0.009` checks from `RetailSupplierDueList` & `BatterySupplierDueList`, replacing with `Money` validation against the selected scope across all 8 Livewire due-collection callers. | `Batch2FinancialAccuracyTest::test_overpayments_and_zero_target_due_collections_throw_and_write_zero_rows` (service + Livewire tests for customer & supplier overpayments and zero-target previous collections in Retail & Battery) | **PASS** |
| **NEW-26** | P1 | Timezone `Asia/Dhaka`, Strict `DateFilter` Parsing, Day-31 Overflow & ISO FIFO Sorting | Set `'timezone' => env('APP_TIMEZONE', 'Asia/Dhaka')` in `config/app.php` and `APP_TIMEZONE=Asia/Dhaka` in `.env` and `.env.example`. Rewrote `DateFilter::parseDateString()` with regex + `checkdate()` + `!Y-m-d` strict round-trip validation so impossible dates (`'10/25/2026'`, `'2026-02-30'`, `'31-02-2026'`) return `null` while DMY/YMD single-digit & slash forms parse accurately. Fixed `DateFilter::resolveRange('last_month')` and all 10 Report Livewire components to use `subMonthNoOverflow()` (previous calendar month) and added explicit `'last_30_days'` option in `DateFilter` & Dashboard Blade dropdowns. Enhanced `DateFilter::dateSql()` with `TRIM()` & single-digit/slash-YMD support; normalized & auto-swapped bounds inside `applyDateFilter()` & `applyInvoiceDateFilter()`. Switched Due Collection services to `DateFilter::parseDateString()` and normalized ISO FIFO sorting. | `Batch2FinancialAccuracyTest::test_timezone_asia_dhaka_and_date_filter_strict_parsing_and_day_31_overflow_guard` (timezone, invalid/valid date strings, `2026-03-31` `last_month` -> `2026-02-01`..`2026-02-28` in `DateFilter`, `RetailSalesReport`, `BatterySalesReport`) | **PASS** |
| **NEW-27** | P1 | Cross-Report Consistency, Safe VARCHAR DECIMAL Casts & Hardened `FinancialReconciliationService` | Added `Money::abs()`. Replaced `(int) round((float) $d->quantity)` in `salesReport()` (Retail & Battery) with decimal-safe `Money` quantity math (`scale 4`). Exposed consistent `gross_sales`, `sales_returns`, `net_sales` across `periodKpis()`, `trendSeries()`, `salesReport()`, and `incomeExpenseSummary()` without breaking existing Blade keys. Replaced raw `withSum('purchases'/'orders', 'due_amount')` on VARCHAR columns in all 4 Due Lists with SQL `DECIMAL(15,2)` subqueries. Hardened both `Retail\FinancialReconciliationService` and `Battery\FinancialReconciliationService`: replaced `0.05` float checks with `Money::cmp(Money::abs(...), '0.01') > 0`, added `return_adjustment_amount` & `return_quantity` checks, `purchase_payable_amount == due_amount` check, `reconcileOrphans()` check (orphan `order_details` & `purchase_payment_details`), dynamic earliest transaction date bounds, and continuous `Day N Closing === Day N+1 Opening` verification. | `Batch2FinancialAccuracyTest::test_reconciliation_detects_return_drift_payable_mismatch_orphans_and_two_poisha_drift` (fractional qty `2.5`, `0.02` drift detection, return adjustment/qty drift, `purchase_payable_amount` mismatch, orphan payments, dynamic roll-forward in Retail & Battery) | **PASS** |

---

## 3. Canonical Accounting Formulas Enforced

### 3.1 Effective Order Discount (`NEW-07` & `NEW-08`)
For every order `o` (both Retail and Battery, computed in grouped SQL subqueries keyed by `order_id` — zero row duplication):
- `returned_discount` = `COALESCE(SUM(CAST(COALESCE(NULLIF(TRIM(product_returns.discount_amount), ''), '0') AS DECIMAL(15,2))), 0)`
- `remaining_invoice_discount` = `GREATEST(0, CAST(COALESCE(o.discount_amount, 0) AS DECIMAL(15,2)) - returned_discount)`
- `due_collection_discount` = `COALESCE(SUM(CAST(COALESCE(NULLIF(TRIM(order_payment_details.discount_amount), ''), '0') AS DECIMAL(15,2))), 0)`
- `effective_discount` = `remaining_invoice_discount + due_collection_discount`
- `gross_profit` = `post_return_item_margin - effective_discount`
- `net_profit` = `gross_profit - operating_expenses`

### 3.2 Opening Balance Roll-Forward (`NEW-09` & `NEW-10`)
- If a manual anchor exists on or before `$targetDate`:
  - `opening($targetDate) = anchor.amount + netCashFlowRange(anchor.date, $targetDate - 1 day)`
- If NO manual anchor exists on or before `$targetDate`:
  - `opening($targetDate) = netCashFlowRange(null, $targetDate - 1 day)`
- All 5 cash-flow sources use identical `> 0` filters and parent-purchase `INNER JOIN` orphan guards across `periodKpis()`, `netCashFlowBetween()`, `netCashFlowBefore()`, `dailyLedger()`, and `dailyReceiptPayment()`.

---

## 4. Inventory of Batch 2 Files (34 Files: 1 Created, 33 Updated)

### Created (1)
- `tests/Feature/Financial/Batch2FinancialAccuracyTest.php`

### Updated (33)
- **Config & Environment (3):** `config/app.php`, `.env`, `.env.example`
- **Core Support Utilities (2):** `app/Support/Money.php`, `app/Support/DateFilter.php`
- **Financial & Report Services (6):**
  - `app/Services/Retail/RetailReportService.php`
  - `app/Services/Battery/BatteryReportService.php`
  - `app/Services/Retail/RetailDueCollectionService.php`
  - `app/Services/Battery/BatteryDueCollectionService.php`
  - `app/Services/Retail/FinancialReconciliationService.php`
  - `app/Services/Battery/FinancialReconciliationService.php`
- **Opening Balance & Due Collection Livewire Components (10):**
  - `app/Livewire/Retail/Finance/RetailOpeningBalanceList.php`
  - `app/Livewire/Battery/Finance/BatteryOpeningBalanceList.php`
  - `app/Livewire/Retail/Customer/RetailCustomerDueList.php`
  - `app/Livewire/Retail/Customer/RetailCustomerProfile.php`
  - `app/Livewire/Retail/Supplier/RetailSupplierDueList.php`
  - `app/Livewire/Retail/Supplier/RetailSupplierProfile.php`
  - `app/Livewire/Battery/Customer/BatteryCustomerDueList.php`
  - `app/Livewire/Battery/Customer/BatteryCustomerProfile.php`
  - `app/Livewire/Battery/Supplier/BatterySupplierDueList.php`
  - `app/Livewire/Battery/Supplier/BatterySupplierProfile.php`
- **Report Livewire Components — `subMonthNoOverflow()` (10):**
  - `app/Livewire/Retail/Report/RetailDailyLedgerReport.php`
  - `app/Livewire/Retail/Report/RetailDailyReceiptPaymentReport.php`
  - `app/Livewire/Retail/Report/RetailIncomeExpenseReport.php`
  - `app/Livewire/Retail/Report/RetailPersonalTransactionReport.php`
  - `app/Livewire/Retail/Report/RetailSalesReport.php`
  - `app/Livewire/Battery/Report/BatteryDailyLedgerReport.php`
  - `app/Livewire/Battery/Report/BatteryDailyReceiptPaymentReport.php`
  - `app/Livewire/Battery/Report/BatteryIncomeExpenseReport.php`
  - `app/Livewire/Battery/Report/BatteryPersonalTransactionReport.php`
  - `app/Livewire/Battery/Report/BatterySalesReport.php`
- **Dashboard Blade Filter Labels (2):**
  - `resources/views/livewire/retail/dashboard/retail-dashboard.blade.php`
  - `resources/views/livewire/battery/dashboard/battery-dashboard.blade.php`

---

## 5. Verification Outputs

### 5.1 Full PHPUnit Test Suite (`php artisan test --testdox`)

```text
PHPUnit 12.5.44 by Sebastian Bergmann and contributors.
Runtime: PHP 8.3.30
Configuration: D:\Running Works\04. Clients Back-end Projects - 2025\PHP - Laravel\MARSS Corp\marsscorp-retailshop-mgm\phpunit.xml
Time: 00:09.623, Memory: 72.00 MB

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

Batch2Financial Accuracy (Tests\Feature\Financial\Batch2FinancialAccuracy)
 ✔ Full return of discounted invoice yields zero profit across all four reports
 ✔ Partial return proportional discount reversal matches order 160 across all four reports
 ✔ Due collection discounts are deducted across all four reports
 ✔ Zero anchor opening balance rolls forward and duplicate save avoids sql 1062
 ✔ Daily receipt payment matches daily ledger with missing parents duplicate suppliers and orphans
 ✔ Overpayments and zero target due collections throw and write zero rows
 ✔ Timezone asia dhaka and date filter strict parsing and day 31 overflow guard
 ✔ Reconciliation detects return drift payable mismatch orphans and two poisha drift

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

OK (46 tests, 547 assertions)
```

### 5.2 PHP Syntax Lint Across All Batch 2 PHP Files

```text
Linted 30 Batch 2 PHP files. Failures: 0
```

---

## 6. Readiness for Batch 3

- **Batch 2 Status:** **COMPLETE & VERIFIED** on `v2-fresh-rewrite` (uncommitted, `main` untouched at `bc34bd0`).
- **Next:** Ready for architect review before starting **Batch 3 (Stock Concurrency, Deadlock Lock-Ordering, Safe Document Sequences, Invoice/Purchase Edit & WAC Fixes)**.
