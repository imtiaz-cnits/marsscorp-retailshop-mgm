# MARSS Corp — Forensic Architecture, Financial & Security Audit (V1 `Git HEAD` vs V2 Fresh Rewrite)

**Audit Date:** 2026-12-15  
**Auditor Role:** Principal PHP/Laravel & TALL Stack Architect + Financial Systems Auditor  
**Audit Mode:** STRICTLY READ-ONLY (Zero modifications to source code, migrations, configs, routes, or Git state)  
**Target Live Database Analyzed:** `marsscorpdb.sql` (phpMyAdmin dump dated `2026-12-14 19:23`, 55 tables, MySQL 8.0.45 / PHP 8.3.36)  
**Git Baseline (`V1`):** `HEAD = bc34bd0` (`main`, Laravel 12, PHP `^8.2`, Blade + jQuery + Sanctum API)  
**Working Tree (`V2`):** Uncommitted rewrite on `main` (`58 M`, `551 D`, `268 ??` — **note:** `v2-fresh-rewrite` branch has NOT been created yet), upgraded to **Laravel 13.43.0**, **Livewire 4.4.8**, **PHP `^8.3`** (tested on PHP `8.3.30`), **PHPUnit 12.5.44**.

> [!CAUTION]
> **Independent Verification Verdict:** Do **NOT** cut over V2 to live production yet. While V2 eliminates many catastrophic V1 flaws (unauthenticated admin APIs, double-counted due collections, missing transactions, arbitrary file upload RCE), independent line-by-line inspection uncovered **17 P0 Critical**, **15 P1 High**, and **7 P2 Medium** defects in V2—including Livewire 4 RBAC persistent-middleware bypass, `super_admin` role injection in Expense quick-staff, hardcoded plaintext developer credentials, arbitrary file deletion in `public/uploads/`, COGS tampering, AB-BA InnoDB deadlocks, `return_quantity` doubling on 2-line invoice edits, omitted return-discount reversals & due-collection discounts in profit reports (confirmed live drift on `marsscorpdb.sql`), and `openingBalanceForDate()` resetting to `0.00` when no manual anchor exists.

---

## Executive Summary Table

| Category | Count / Verdict | Highlights |
| :--- | :---: | :--- |
| **V1 (`Git HEAD`) Root-Cause Bugs** | **18** (`12 P0`, `5 P1`, `1 P2`) | Unauthenticated `/create-user-admin` & `/delete-user-admin`, double-counted cash collections, double-deducted supplier returns, missing `Schema` import crash in Battery POS, arbitrary file upload RCE, silent negative stock, broken closing balances. |
| **V2 (Working Tree) P0 Critical Bugs** | **17** | Livewire 4 persistent middleware bypass (`63/65` components unguarded), `super_admin` injection via `saveQuickStaff()`, hardcoded `'Developer@2027!'`, arbitrary file delete via unlocked `$existingImage`, cashier COGS leakage/tampering, AB-BA deadlocks, empty-table duplicate doc numbers, `updateFullInvoice` `return_quantity` doubling, purchase `update()` orphaning returns & WAC corruption, `splitInvoice()` zeroing cash, profit report missing return-discount reversals & due-collection discounts (`৳700` live overstatement + `৳7.79` live understatement), `openingBalanceForDate()` returning `0.00`, silent overpayment drop. |
| **V2 (Working Tree) P1 High Bugs** | **15** | Percent-discount purchase corruption after payment, purchase return ignoring purchase discount, WAC blowup after partial sales, live legacy Order `#83/#100/#56` mutation traps, `Purchase::delete()` orphaning `supplier_due_collections`, profit/cost leaks in views/exports, Activity Log RBAC leak, revoked-user infinite 302 loop, `UTC` timezone & `DateFilter` date-overflow bugs, cross-report sales/return mismatches, POS percent+exchange mismatch, null `return_number` cross-customer voucher merge, Linux `Product-img` case bomb + upload folder fragmentation, `.gitignore` exposing `marsscorpdb.sql` & `38.1 MB` `project.zip` + 64 deleted base migrations, severe N+1 & DoS (`$perPage=0`, unbounded barcode loop). |
| **V2 (Working Tree) P2 Medium Issues** | **7** | Missing `#[Locked]` attributes, direct Model writes bypassing `StockService` & clobbering `products.status`, non-SARGable SQL date filters & missing indexes, `Money::toWords()` negative sign & scale-6 truncation, raw `$e->getMessage()` in toasts, minor report threshold mismatches, 42 KB God-Classes & Retail/Battery copy-paste duplication. |
| **DB Schema Compatibility (`marsscorpdb.sql`)** | **CONDITIONAL PASS (Migration Required + Legacy Data Hazards)** | All 48 Models match `marsscorpdb.sql` + the 5 incremental migrations (`user_activity_logs`, `investor_infos`, `invests`, `users.remember_token`, `battery_products.door_side`). However, `marsscorpdb.sql` has **real live anomalies** (10 orphan `order_details`, 1 orphan `battery_purchase_payment_details`, 2 negative-stock products `#779/#802`, 4 `DD-MM-YYYY` `product_returns.date` rows, 3 `orders.paid_amount` mismatches, 2 duplicate-discount legacy orders `#83/#100`, 0 `opening_balances` rows) that trigger V2 bugs if not handled. Base 64 migrations were deleted. |
| **Existing Test Suite (`php artisan test`)** | **31 / 31 PASS (296 assertions, 9.04s)** | Runs `DatabaseTransactions` safely against `marsscorp-temp-db`. **Major blind spots:** passes despite all 17 P0 issues because tests do not cover Livewire `/livewire/update` middleware revocation, quick-staff role injection, unlocked property tampering, discounted returns/due-discounts in profit reports, zero-anchor opening balances, overpayments, concurrent deadlocks, or live `marsscorpdb.sql` legacy rows. |

---

## PART A — OLD CODEBASE (`Git HEAD: bc34bd0`) ROOT-CAUSE BUGS

Independent inspection of `git show HEAD:...` cross-referenced against `docs/LEGACY_CODE_ANALYSIS.md`, `docs/KNOWN_ISSUES.md`, and `docs/FINANCIAL_RISK_ASSESSMENT.md`.

### A.1. Stock Calculation & Concurrency Bugs

#### `OLD-01` | Severity: **P0** | Fatal Runtime Crash & Missing Stock/Lock Guards in Battery POS Order Creation
- **Location:** `HEAD:app/Http/Controllers/Battery/BatteryOrderController.php` :: `OrderCreate()` (L19–108, specifically L47–52, L58–79)
- **Technical Root Cause:**
  1. L47 & L50 call `Schema::hasColumn('battery_orders', ...)` without importing `use Illuminate\Support\Facades\Schema;`, causing `Error: Class "App\Http\Controllers\Battery\Schema" not found` on every Battery POS sale.
  2. Zero `lockForUpdate()` on `BatteryProduct`, zero stock-sufficiency check (silently decrements into negative stock at L74), and blindly trusts client-submitted `sub_total`, `paid_amount`, `due_amount`, `discount_amount`, `cost_price`, and `selling_price`.
- **V2 Status:** Fixed in `BatterySalesService::createOrder()` (except lock-ordering deadlock `NEW-01` & empty-table code race `NEW-02`).

#### `OLD-02` | Severity: **P0** | Retail POS Trusts Client Financial Payload & Non-Atomic Invoice Numbering
- **Location:** `HEAD:app/Http/Controllers/OrderController.php` :: `OrderCreate()` (L268–330) & `generateOrderNumber()` (L458–471)
- **Technical Root Cause:** Blindly persists client-submitted `sub_total`, `paid_amount`, `discount_amount`, `due_amount`, line `price` (cost), and `selling_price` without server-side recomputation from line items or product cost. `generateOrderNumber()` executes unlocked `Order::latest('id')->first()`, allowing duplicate `order_no` under concurrent POS sales. Always inserts an `OrderPaymentDetails` row even when `paid_amount == 0`.
- **V2 Status:** Fixed in `RetailSalesService::createOrder()` (note remaining empty-table/deadlock issues in `NEW-01`/`NEW-02`).

#### `OLD-03` | Severity: **P0** | Battery Invoice Edit Double-Restocks Returned Items, Wipes Payment History & Ignores Delivery Charge
- **Location:** `HEAD:app/Http/Controllers/Battery/BatteryInvoiceController.php` :: `updateInvoiceDetails()` (L170–281)
- **Technical Root Cause:**
  1. L185–190 restores full `$oldDetail->quantity` without subtracting `return_quantity` (double-restocking already-returned units) and L192 deletes all `BatteryOrderDetail` rows without checking `BatteryProductReturn`, destroying `return_quantity` and `order_detail_id` links.
  2. L253 executes `BatteryOrderPaymentDetail::where('order_id', $order->id)->delete()` and replaces all multi-installment payment history (methods, dates, transaction IDs) with a single `'Cash'` row dated `$invoiceDate`.
  3. L186/L215 have zero `lockForUpdate()` and zero negative-stock check; L228 drops `delivery_charge` from `$dueAmount`.
- **V2 Status:** Largely fixed in `BatterySalesService::updateFullInvoice()`, with new regressions `NEW-03`, `NEW-06`, `NEW-16`.

#### `OLD-04` | Severity: **P0** | Retail Invoice Edit Drops `delivery_charge` & Desyncs Multi-Payment Invoices
- **Location:** `HEAD:app/Http/Controllers/InvoiceController.php` :: `updateInvoiceDetails()` (L826, L850–868)
- **Technical Root Cause:** L826 computes `$dueAmount = max(0, $subTotal - $discountAmount - $paidAmount)` omitting `delivery_charge`, silently forgiving delivery charges on edit. At L850–868, if `$lockedPayments->count() > 1`, changing `paid_amount` updates `orders.paid_amount` while skipping `order_payment_details`, causing `orders.paid_amount != SUM(order_payment_details.paid_amount)` (proven on live `marsscorpdb.sql` Orders `#40`, `#42`, `#56`).
- **V2 Status:** Fixed in `RetailSalesService::updateFullInvoice()` (with remaining edge cases `NEW-03`, `NEW-06`, `NEW-21`).

#### `OLD-05` | Severity: **P0** | Battery Purchase Return Silently Skips Stock Decrement & Lacks Locks/Ownership Validation
- **Location:** `HEAD:app/Http/Controllers/Battery/BatteryPurchaseReturnController.php` :: `PurchaseReturnProductCreate()` (L166–222)
- **Technical Root Cause:** Zero `lockForUpdate()` on `BatteryPurchase`, `BatterySupplier`, `BatteryPurchaseOrderDetail`, or `BatteryProduct`. L183 does not verify `$orderDetail->purchase_id === $purchase->id`. L213–215 checks `if ($product->quantity >= $returnQty) { $product->decrement('quantity', $returnQty); }`—if stock is insufficient, it **silently skips decrementing stock** while still creating the return voucher and deducting supplier payable.
- **V2 Status:** Fixed in `BatteryReturnService::createPurchaseReturn()` (with remaining `NEW-01`, `NEW-19`).

#### `OLD-06` | Severity: **P1** | Battery Purchase Delete Pre-Commit File Unlink, Unsorted Locks & Missing Payment/Supplier Guards
- **Location:** `HEAD:app/Http/Controllers/Battery/BatteryPurchaseController.php` :: `PurchasesDelete()` (L613–737)
- **Technical Root Cause:** Locks products one-by-one in arbitrary order (deadlock risk), never checks subsequent payments or `BatterySupplierDueCollection` linkage (unlike patched Retail `PurchasesController::PurchasesDelete`), and unlinks `attach_document` at L717 **before** `DB::commit()` (permanent file loss on rollback).
- **V2 Status:** Partially fixed in `BatteryPurchaseService::delete()`, but pre-commit unlink (`NEW-37`) and single-payment FIFO deletion (`NEW-22`) remain.

---

### A.2. Financial & Ledger Discrepancies

#### `OLD-07` | Severity: **P0** | Systematic Cash Collection Double-Counting in Both Retail & Battery Due Collections
- **Location:**
  - `HEAD:app/Http/Controllers/CustomerDueCollectionController.php` :: `CustomerPaymentDetailsUpdate()` (L1362–1402)
  - `HEAD:app/Http/Controllers/Battery/BatteryCustomerDueCollectionController.php` :: `CustomerPaymentDetailsUpdate()` (L190–229)
  - `HEAD:app/Http/Controllers/DashboardController.php` (L59–67) & `HEAD:app/Http/Controllers/Battery/BatteryDashboardController.php` (L60–68)
- **Technical Root Cause:** When collecting invoice dues (`collection_type = 'all'` or `'invoice'`), both controllers write the payment to `order_payment_details` (per invoice) **AND** write a summary row with the same `paid_amount` to `customer_payment_details`. Dashboard and Daily Ledger then sum `order_payment_details.paid_amount + customer_payment_details.paid_amount`, **double-counting 100% of every invoice due collection**. Additionally, both controllers have **zero `lockForUpdate()`** and zero overpayment bounds.
- **V2 Status:** Fixed via `previous_due_amount > 0` filtering in reports (with silent overpayment bug `NEW-11` remaining).

#### `OLD-08` | Severity: **P0** | Systematic Supplier Payment Double-Counting in Retail & Battery Due Collections
- **Location:**
  - `HEAD:app/Http/Controllers/SupplierDueCollectionController.php` :: `SupplierPaymentDetailsUpdate()` (L469–509)
  - `HEAD:app/Http/Controllers/DashboardController.php` (L77–88) & `HEAD:app/Http/Controllers/Battery/BatteryDashboardController.php` (L78–89)
- **Technical Root Cause:** Identical double-write bug: FIFO purchase payments insert into BOTH `purchase_payment_details` AND `supplier_due_collections` (`purchase_payable_amount = 0`), and both Dashboards sum both tables unconditionally, double-counting every purchase due settlement.
- **V2 Status:** Fixed in V2 reports (see parity gap `NEW-33`).

#### `OLD-09` | Severity: **P0** | Purchase Return Double-Deducts Supplier Payable & Breaks `purchases.grand_subtotal`
- **Location:**
  - `HEAD:app/Http/Controllers/ProductReturnController.php` :: `PurchaseReturnProductCreate()` (L1129–1143)
  - `HEAD:app/Http/Controllers/Battery/BatteryPurchaseReturnController.php` :: `PurchaseReturnProductCreate()` (L225–239)
- **Technical Root Cause:** Reduces `purchases.due_amount` by `$totalReturnAmount` **AND** simultaneously reduces `suppliers.purchase_payable_amount` (opening payable) by `$totalReturnAmount`, double-crediting the supplier's total payable (`supplier.purchase_payable_amount + SUM(purchases.due_amount)`). Also recalculates `grand_subtotal = SUM(purchase_order_details.subtotal)` even though line `subtotal` was never changed (only `return_quantity` incremented), leaving `grand_subtotal` stale while `due_amount` drops.
- **V2 Status:** Double-deduction fixed in `RetailReturnService` / `BatteryReturnService` (proportional purchase discount still missing — `NEW-19`).

#### `OLD-10` | Severity: **P0** | Sales Return Never Updates `orders.due_amount`, Over-Deducts Invoice Discount in Profit & Corrupts Date Format
- **Location:**
  - `HEAD:app/Http/Controllers/ProductReturnController.php` :: `ReturnProductCreate()` (L515–560)
  - `HEAD:app/Http/Controllers/Battery/BatteryProductReturnController.php` :: `ReturnProductCreate()` (L308–341)
  - `HEAD:app/Http/Controllers/DashboardController.php` (L40–51) & `HEAD:app/Http/Controllers/Battery/BatteryDashboardController.php` (L41–52)
- **Technical Root Cause:**
  1. Writes `product_returns.due_amount` and `orders.return_adjustment_amount`, but leaves `orders.due_amount` completely unchanged—so Customer Due Lists and FIFO due collections still demand payment for returned goods.
  2. Stores proportional discount reversal in `product_returns.discount_amount` while keeping `orders.discount_amount` untouched; Dashboard subtracts full `orders.discount_amount` from post-return margin (over-deducting discount).
  3. Persists raw `$request->date` without `Y-m-d` normalization, producing the 4 `DD-MM-YYYY` strings (`06-10-2026`, `24-10-2026`, `30-09-2026`, `18-11-2026`) observed in live `marsscorpdb.sql`.
- **V2 Status:** `orders.due_amount` sync & date normalization fixed; **return-discount reversal omission in profit reports STILL PRESENT in V2 (`NEW-07`)!**

#### `OLD-11` | Severity: **P0** | Daily Receipt/Payment Report Internal Contradiction, Wrong Column Summed & Missing Tables
- **Location:** `HEAD:app/Http/Controllers/ReportManagementController.php` :: `DailyReceiptPaymentReport()` (L96–146), `getOpeningBalanceForDate()` (L154–179), `calculateNetFlowFrom()` (L182–203)
- **Technical Root Cause:**
  1. L100–102 sums `customer_payment_details.previous_due_amount` (which includes non-cash `discount_amount`!) instead of `paid_amount`.
  2. L104/L139 returns `CollectionFromSales = $collectionFromSales + $collectionFromCustomerDue`, yet L115–118 computes `$closingBalance = $openingBalance + $collectionFromSales - $totalPaidToSupplier - $totalExpense` (**omitting `$collectionFromCustomerDue`**), so displayed columns mathematically fail `Opening + Receipts - Payments = Closing`.
  3. Completely omits `supplier_due_collections` from outflows and omits both `customer_payment_details` and `supplier_due_collections` from `calculateNetFlowFrom()`, plus L176 (`$manualDate->copy()->addDay()`) drops the anchor day's own transactions.
- **V2 Status:** Largely fixed, but `openingBalanceForDate()` zero-anchor bug (`NEW-09`) and `INNER JOIN` divergence (`NEW-10`) remain in V2.

#### `OLD-12` | Severity: **P0** | Daily Ledger Omits Direct Purchase Payments & Ignores Opening Balance; Summary Report Ignores Returns & Drops `DD-MM-YYYY`
- **Location:** `HEAD:app/Http/Controllers/ReportManagementController.php` :: `DailyLedgerReportList()` (L709–815) & `AllSummeryReport()` (L480–495)
- **Technical Root Cause:** `DailyLedgerReportList()` sums BOTH `OrderPaymentDetails` and `CustomerPaymentDetails` (double-counting FIFO), completely **omits `purchase_payment_details`** (direct purchase payments), and starts `$runningBalance = 0` ignoring `opening_balances`. `AllSummeryReport()` sums `order_details.price * quantity` and `selling_price * quantity` without subtracting `return_quantity`, and applies MySQL `DATE()` to `product_returns.date` which returns `NULL` for `DD-MM-YYYY` rows (dropping 4 live returns).
- **V2 Status:** Fixed in `RetailReportService` / `BatteryReportService` (except `NEW-07`, `NEW-08`, `NEW-09`, `NEW-10`).

#### `OLD-13` | Severity: **P1** | Non-Transactional Unvalidated Direct Payment Updates & Float Precision Drift Across All Reports
- **Location:**
  - `HEAD:app/Http/Controllers/InvoiceController.php` :: `InvoicePaymentDetailsUpdate()` (L349–414)
  - `HEAD:app/Http/Controllers/Battery/BatteryInvoiceController.php` :: `InvoicePaymentDetailsUpdate()` (L83–126)
  - `HEAD:app/Http/Controllers/Battery/BatteryPurchaseController.php` :: `updatePaymentDetails()` (L755–789)
  - `HEAD:app/Http/Controllers/PurchasesController.php` :: `updatePaymentDetails()` (L776)
- **Technical Root Cause:** First three methods run with **zero `DB::transaction()`**, **zero `lockForUpdate()`**, and no overpayment guard. Retail `InvoicePaymentDetailsUpdate` does not add `$applicableDiscount` to `orders.discount_amount`, whereas Battery `InvoicePaymentDetailsUpdate` (L101) does—causing cross-module accounting inconsistency. Every controller relies on raw PHP `float` / `floatval` (81 casts in `PurchasesController`, 40 in `DashboardController`, 39 in `BatteryDashboardController`).
- **V2 Status:** Fixed via `DB::transaction()`, `lockForUpdate()`, and `bcmath` `Money` (see `NEW-08`, `NEW-18`).

---

### A.3. Security, Validation & Data-Integrity Flaws

#### `OLD-14` | Severity: **P0** | Unauthenticated Admin User Management Endpoints (Full Account Takeover)
- **Location:** `HEAD:routes/web.php` (L94–98) & `HEAD:app/Http/Controllers/UserController.php` (L425–627)
- **Technical Root Cause:** `/get-all-users`, `/create-user-admin`, `/update-user-role-status`, and `/delete-user-admin` have **zero authentication and zero authorization middleware**. Any unauthenticated internet user can enumerate all users, create an `admin`/`super_admin` account, escalate privileges, or delete staff accounts. Print/detail web routes (`/invoice/{id}`, `/purchase-invoice/{id}`, `/return/{id}`, `/purchase-return/{id}`, `/admin-dashboard-low-stock-notifications`) are likewise completely public.
- **V2 Status:** Replaced with authenticated Livewire routes (though V2 introduced Livewire persistent-middleware & quick-staff RBAC bugs — see `NEW-12`, `NEW-13`).

#### `OLD-15` | Severity: **P0** | Unauthenticated Public Financial & Customer PII API Endpoints + Zero Role/Permission Checks on APIs
- **Location:** `HEAD:routes/api.php` (L80, L144, L206, L305, L315) & `HEAD:routes/battery_api.php` (L35)
- **Technical Root Cause:** Five sensitive endpoints lack `auth:sanctum` completely: `/api/all-products-data-show` (exposes all product cost prices), `/invoice-print-receipt`, `/daily-receipt-payment-report`, `/customer-invoice-report`, and `/customer-profile-data/{id}` (IDOR exposing customer PII, dues, and invoices). Every authenticated route in `api.php` and `battery_api.php` checks only `auth:sanctum` with zero RBAC—any cashier can delete purchases, adjust stock, or edit invoices.
- **V2 Status:** Legacy JSON APIs removed; see V2 RBAC gaps `NEW-12`, `NEW-16`, `NEW-17`.

#### `OLD-16` | Severity: **P0** | Arbitrary File Upload / Remote Code Execution (RCE) in User & Purchase Uploads
- **Location:** `HEAD:app/Http/Controllers/UserController.php` :: `CreateUserByAdmin()` (L481–488), `UpdateUserRoleStatus()` (L554–562); `HEAD:app/Http/Controllers/PurchasesController.php` (L284–295)
- **Technical Root Cause:** Moves uploaded files using raw `$img->getClientOriginalName()` directly into web-executable `public/uploads/user-img/` and `public/uploads/purchases-img/` with **zero MIME or extension validation** (a `.php` shell uploaded to `public/uploads/...` executes directly on Nginx/Apache).
- **V2 Status:** Replaced with `SafeImageUploadService` (note remaining MIME & unlocked `$existingImage` issues `NEW-15`, `NEW-30`).

#### `OLD-17` | Severity: **P1** | Historical Orphan Records & Product Deletion Gaps
- **Location:** `HEAD:app/Http/Controllers/ProductController.php` :: `ProductDelete()` (L732–736) + Live `marsscorpdb.sql`
- **Technical Root Cause:** `ProductDelete()` checks `order_details`, `purchase_order_details`, and `purchase_returns`, omitting `product_returns`—and prior to that guard, live products (`358, 359, 361, 362, 363, 566`) were deleted leaving **10 orphan `order_details` rows** across 7 live invoices (`#InvID00020`, `#InvID00022`, `#InvID00025`, `#InvID00028`, `#InvID00030`, `#InvID00031`, `#InvID00032`). Similarly, the prior battery reset left **1 orphan row** in `battery_purchase_payment_details` (`id=1, purchases_id=1`) while `battery_purchases` has 0 rows, causing raw `marsscorpdb.sql` re-imports to fail MySQL Error `1452` at line 4303.
- **V2 Status:** Orphan rows remain in live `marsscorpdb.sql`; needs pre-cutover cleanup & null-safe handling.

#### `OLD-18` | Severity: **P2** | `ProductController` Case-Sensitivity Bomb (`uploads/product-img` vs `public/uploads/Product-img`)
- **Location:** `HEAD:app/Http/Controllers/ProductController.php` (L208–209, L516–517)
- **Technical Root Cause:** Writes lowercase `'uploads/product-img/...'` to DB while the tracked folder on disk is `public/uploads/Product-img` (capital `P`, 38 tracked files). Works silently on Windows NTFS; fails 404 on Linux ext4.
- **V2 Status:** Legacy `Product-img` directory still exists in repo; V2 introduced further folder fragmentation (`NEW-30`).

---

## PART B — NEW CODEBASE (CURRENT WORKING TREE — V2) FORENSIC AUDIT

All findings below were verified directly against actual PHP source code, Blade templates, migrations, and live `marsscorpdb.sql` data—independently of `docs/FINAL_ACCEPTANCE_REPORT.md` and `docs/FINAL_AUDIT_EVIDENCE.md`.

### B.1. Stock, Inventory & Concurrency Audit (`app/Services/{Retail,Battery}/*`)

#### `NEW-01` | Severity: **P0** | Multi-Path AB-BA InnoDB Lock-Order Deadlocks Across Sales, Purchases, Returns & Due Collection
- **Files & Lines:**
  - `app/Services/Retail/RetailSalesService.php`: `createOrder()` L36, L39, L94 → `generateOrderNo()` L392 (`customers` → `products` → `orders(max_id)`) vs `updateFullInvoice()` L218–226 (`orders` → `order_details` → `product_returns` → `order_payment_details` → `products`)
  - `app/Services/Retail/RetailReturnService.php`: `createSalesReturn()` L41, L54, L63, L65 → `generateSalesReturnNumber()` L257 (`orders` → `order_details` → `products` → `product_returns(max_id)`); `createPurchaseReturn()` L167–191 (`purchases` → `suppliers` → `purchase_order_details` → `products` → `purchase_returns(max_id)`)
  - `app/Services/Retail/RetailPurchaseService.php`: `create()` L38, L41, L83 (`suppliers` → `products` → `purchases(max_id)`) vs `update()` L153, L160 & `delete()` L381, L394 (`purchases` → `products`) vs `RetailDueCollectionService::paySupplierDue()` L209, L213 (`suppliers` → `purchases`)
  - **Identical in Battery:** `BatterySalesService.php` (L35–89→L373; L206–214), `BatteryPurchaseService.php` (L36–78; L145–152; L351–364), `BatteryReturnService.php` (L41–64→L251; L162–186→L258), `BatteryDueCollectionService.php` (L204–208).
- **Technical Root Cause & Failure Scenario:** Opposite table lock acquisition orders under concurrent usage trigger MySQL InnoDB Error `1213` Deadlock: (1) Cashier A creates a sale (`products` → latest `orders`) while Cashier B edits/returns that latest order (`orders` → `products`); (2) `createPurchaseReturn()` locks `purchases` → `suppliers` while `paySupplierDue()` locks `suppliers` → `purchases`; (3) `updateFullInvoice()` locks `product_returns` → `products` while `createSalesReturn()` locks `products` → `product_returns`.
- **Proposed Minimal Safe Fix:** Enforce one canonical lock order across every service: `customers/suppliers` → `orders/purchases (id ASC)` → `details (id ASC)` → `returns/payments (id ASC)` → `products (id ASC)`. Eliminate `lockForUpdate()->max('id')` inside business transactions by generating document numbers from a dedicated sequence counter or post-insert `AUTO_INCREMENT` ID.

#### `NEW-02` | Severity: **P0** | Concurrent Duplicate Document Numbers on Empty Tables & Post-Delete Collisions (No `UNIQUE` Index)
- **Files & Lines:**
  - `RetailSalesService.php::generateOrderNo()` L390–403 & `BatterySalesService.php::generateOrderNo()` L371–384
  - `RetailPurchaseService.php::create()` L83–84, `splitInvoice()` L503–504 & `BatteryPurchaseService.php` L78–79, L465–466
  - `RetailReturnService.php::generateSalesReturnNumber()` L255–260, `generatePurchaseReturnNumber()` L262–267 & `BatteryReturnService.php` L249–261
- **Technical Root Cause & Failure Scenario:** None of `orders.order_no`, `battery_orders.order_no`, `purchases.purchase_id`, `battery_purchases.purchase_id`, or any `*_returns.return_number` has a `UNIQUE` constraint in `marsscorpdb.sql`. All Battery tables and Retail `purchase_returns` are **empty (0 rows)** in live `marsscorpdb.sql`. On an empty table, concurrent `SELECT MAX(id) FOR UPDATE` transactions acquire compatible supremum gap locks, compute identical `#BAT-INV00001` / `#PurID00001` / `#BRET00001`, and commit duplicate numbers (or deadlock on insert-intention lock). For returns, colliding `return_number` causes `RetailPrintController` / `RetailReturnManagement::openSummary()` (`where('return_number', ...)`) to merge two unrelated customers' returns onto one voucher. Also `max('id') + 1` collides after deletions or imported numbers.
- **Proposed Minimal Safe Fix:** Allocate numbers from a seeded `document_sequences` table using atomic `UPDATE ... SET next_val = LAST_INSERT_ID(next_val + 1)` (or derive from inserted PK `id`) and add `UNIQUE` indexes on `order_no` and `purchase_id`.

#### `NEW-03` | Severity: **P0** | `updateFullInvoice()` Doubles `return_quantity` on Unmodified 2-Line Invoices, Permits `detail_id` Swap/Duplication & Orphans Returns
- **Files & Lines:** `app/Services/Retail/RetailSalesService.php::updateFullInvoice()` (L235–237, L280–319) & `app/Services/Battery/BatterySalesService.php::updateFullInvoice()` (L223–225, L266–305)
- **Technical Root Cause & Failure Scenario:**
  1. **Doubling `return_quantity`:** Order has 2 lines of Product A: Line 1 (`qty=5, return_quantity=0`) and Line 2 (`qty=5, return_quantity=3`). Total returned = 3. Saving untouched: Line 1 gets `max(0, min(5, 3)) = 3`; Line 2 keeps `max(3, 0) = 3`. Total `return_quantity` doubles **3 → 6**, corrupting gross profit (`qty - return_qty`) and permanently blocking returns on Line 1.
  2. **`detail_id` swap/duplication:** L285 matches `$existingById->has($line['detail_id'])` without verifying `$matchedDetail->product_id === $line['product_id']` or `! in_array($detailId, $keptIds, true)`. Duplicate `detail_id` overwrites Line 1 while `sub_total` and stock count both; swapping `product_id` transfers the old product's return history to the new product.
  3. **Orphaned returns & legacy live data bug:** L319 deletes unmatched `oldDetails` even when referenced by `product_returns.order_detail_id`. On live Orders `#42` and `#56` (where legacy `order_details` were deleted leaving `order_detail_id = NULL` returns), re-adding that product during edit stamps the brand-new line as already returned. Also L235 `groupBy('product_id')` lacks `whereNotNull('product_id')`.
- **Proposed Minimal Safe Fix:** Match `detail_id` strictly when unused AND matching `product_id`; enforce per-detail minimum quantity (`>= max(detail.return_quantity, linked returns)`) without pooling `return_quantity` across sibling lines; block deleting any detail with linked `product_returns`; isolate legacy `order_detail_id IS NULL` return checks from newly added lines.

#### `NEW-04` | Severity: **P0** | `RetailPurchaseService::update()` & `BatteryPurchaseService::update()` Orphan `purchase_returns`, Break `return_quantity`, and Corrupt WAC on Duplicate SKUs
- **Files & Lines:** `app/Services/Retail/RetailPurchaseService.php::update()` (L163–240) & `app/Services/Battery/BatteryPurchaseService.php::update()` (L154–224)
- **Technical Root Cause & Failure Scenario:**
  1. L227/L212 executes `PurchaseOrderDetail::where('purchase_id', $purchase->id)->delete()` and re-inserts fresh rows, **orphaning every `purchase_returns.purchase_order_detail_id`** and setting `purchase_payment_details.purchase_order_details_id = NULL` (`ON DELETE SET NULL`).
  2. L226/L211 ignores the `max(..., sum(purchase_returns))` computed at L202–205; on split multi-line edits for a returned SKU (`returned=5`, new lines `qty=3` & `qty=4`), assigns `return_quantity=5` to the `qty=3` line and `0` to the `qty=4` line, allowing 4 extra over-returns (9 returned out of 7 bought!).
  3. L169 & L188–191 collapse duplicate SKU lines using only the first old cost and last new cost: re-saving a purchase with 5 @ ৳100 + 5 @ ৳200 untouched computes `deltaValue = +৳1,000`, inflating `products.cost_price` out of thin air.
- **Proposed Minimal Safe Fix:** Reconcile `purchase_order_details` in-place (preserving IDs referenced by `purchase_returns` and guarding per-line `return_quantity`) and accumulate exact line value `SUM(cost_price * quantity)` per product when computing purchase WAC deltas.

#### `NEW-05` | Severity: **P0** | `splitInvoice()` Silently Wipes Settled Cash Payments to `'0.00'` When `$combinedPayable <= 0`
- **Files & Lines:** `app/Services/Retail/RetailPurchaseService.php::splitInvoice()` (L487–490, L540–552) & `app/Services/Battery/BatteryPurchaseService.php::splitInvoice()` (L449–452, L501–513)
- **Technical Root Cause & Failure Scenario:** Splitting a fully paid ৳1,000 purchase with 100% discount on both parts yields `$combinedPayable = '0.00'`, setting `$newPaid = '0.00'`, `$remPaid = '0.00'`, and overwriting every historical `purchase_payment_details` row's `paid_amount` to `'0.00'`—erasing ৳1,000 of real cash outflow and breaking the Daily Ledger.
- **Proposed Minimal Safe Fix:** Reject split (`InvalidArgumentException`) whenever `Money::cmp($combinedPayable, $historicalPaid) < 0`.

#### `NEW-06` | Severity: **P0** | `updateFullInvoice()` & Purchase `update()` Silently Allow Overpayment (`paid > netPayable`) & Leave Stale `payment_status`
- **Files & Lines:** `RetailSalesService.php::updateFullInvoice()` (L334–364), `BatterySalesService.php` (L320–350), `RetailPurchaseService.php::update()` (L252–284), `BatteryPurchaseService.php::update()` (L236–268)
- **Technical Root Cause & Failure Scenario:** Editing an invoice/purchase total downward below already-paid `paid_amount` without changing `paid_amount` skips the `$requestedPaid != $existingPaid` payment-reconciliation block entirely—leaving `paid_amount > netPayable` with `due_amount = 0.00` (untracked overpayment). In Purchase `update()` L260–266, `$first->payment_status` is **never updated** when editing a single-payment purchase, and increasing `netPayable` without editing `paid_amount` leaves a now-partial invoice/purchase payment marked `'Paid'`/`'Fully Paid'`.
- **Proposed Minimal Safe Fix:** Reject edits that reduce `netPayable` below `existingPaid` on multi-payment records; on single-payment records, clamp paid amount to `min($requestedPaid, $netPayable)` and unconditionally recompute `payment_status`.

#### `NEW-18` | Severity: **P1** | `recordPayment()` & `paySupplierDue()` Corrupt Percent-Discounted Purchases on Subsequent Edit/Split
- **Files & Lines:** `RetailPurchaseService.php::recordPayment()` (L359–361), `update()` (L243–247), `splitInvoice()` (L469–471); `RetailDueCollectionService.php::paySupplierDue()` (L301–303); Battery equivalents (`BatteryPurchaseService.php` L332–334, L227–231, L431–433; `BatteryDueCollectionService.php` L289–291)
- **Technical Root Cause & Failure Scenario:** Settlement discounts added via `recordPayment()` or `paySupplierDue()` are added onto `purchases.discount_amount` while leaving `discount_type = 'percent'` and `discount_rate` unchanged. Any subsequent `update()` or `splitInvoice()` recalculates `discount_amount = percent(grandSubtotal, discountRate)`, **erasing the settlement discount and resurrecting phantom supplier payable**.
- **Proposed Minimal Safe Fix:** Convert `discount_type = 'fixed'` and `discount_rate = null` when settlement discounts are folded into `purchases.discount_amount`, or isolate payment discounts from header discounts (matching the Sales model).

#### `NEW-19` | Severity: **P1** | `createPurchaseReturn()` Missing `purchase_returns` Table Cross-Check & Ignores Proportional Purchase Discount
- **Files & Lines:** `RetailReturnService.php::createPurchaseReturn()` (L200–231) & `BatteryReturnService.php::createPurchaseReturn()` (L195–226)
- **Technical Root Cause & Failure Scenario:** Reads only `$detail->return_quantity` (can over-return if stale from `NEW-04`), and hardcodes `'discount_amount' => '0.00'` when returning goods from a discounted purchase (returning 50% of a ৳1,000 purchase with 10% discount deducts ৳500 instead of ৳450 from `due_amount`, shorting the supplier ৳50).
- **Proposed Minimal Safe Fix:** Cross-check `SUM(purchase_returns.quantity)` (matching `createSalesReturn()`) and apply proportional purchase discount reversal capped at remaining purchase discount.

#### `NEW-20` | Severity: **P1** | Weighted Average Cost (WAC) Blowup/Collapse on Purchase Edit/Delete After Partial Sales & Removed-Line Fallback Bug
- **Files & Lines:** `RetailStockService.php::applyPurchaseDelta()` (L54–75), `reverseForPurchaseDelete()` (L96–112); `RetailPurchaseService.php::update()` (L219); Battery equivalents (`BatteryStockService.php` L51–72, L90–106; `BatteryPurchaseService.php` L204)
- **Technical Root Cause & Failure Scenario:**
  1. Buy 10 @ ৳100 (stock=10, WAC=৳100); sell 9 (stock=1); edit purchase cost ৳100 → ৳120: `deltaValue = +৳200` is divided across the single remaining unit, producing **`cost_price = ৳300.00`** (3× true cost!). Deleting a 10 @ ৳100 purchase after selling 8 out of 20 units (WAC ৳150) sets remaining 2 units to **`৳400.00`**!
  2. Removing a product line on `update()` (`newQty = 0`) passes `$newCost = $oldCost`; when `finalStock === 0`, L69 keeps the deleted line's cost instead of calling `fallbackLatestPurchaseCost()`.
  3. `applyPurchaseDelta()` L59 does not guard existing negative stock (`products.id = 779, 802` in live `marsscorpdb.sql` have `quantity = '-1'`).
- **Proposed Minimal Safe Fix:** Route `$newQty === 0` to `reverseForPurchaseDelete(..., $purchase->id)`, and proportion cost-edit deltas only over remaining in-stock units (`min($currentStock, $oldQty)`) with sane fallback to remaining active purchase costs when `currentStock < oldQty`.

#### `NEW-21` | Severity: **P1** | Legacy Live Data Mutation Traps in `updateFullInvoice()` & `openEdit()` (`marsscorpdb.sql` Orders `#83`, `#100`, `#56`, `#42`)
- **Files & Lines:** `RetailSalesService.php::updateFullInvoice()` (L327–332), `RetailInvoiceList.php::openEdit()` (L254–275), `BatterySalesService.php` (L313–318)
- **Technical Root Cause & Failure Scenario:** Verified in live `marsscorpdb.sql`:
  1. Legacy Orders `#83` (৳30) and `#100` (৳195) have their invoice discount stored in **both** `orders.discount_amount` AND their single `order_payment_details` row. Editing Order `#100` double-subtracts ৳195, silently losing ৳195 of customer receivable.
  2. Legacy Orders `#56` (`orders.paid_amount=1480` vs `order_payment_details=1740`) and `#42` (`45600` vs `51300`) have drifted headers. Because `openEdit()` loads `orders.paid_amount`, merely editing `order_note` on Order `#56` silently overwrites its historical cash receipt from ৳1,740 → ৳1,480.
- **Proposed Minimal Safe Fix:** Normalize the 2 legacy duplicate discount rows (`#158`, `#171`) in a vetted data cleanup script before cutover, and load `$editPaidAmount` from `payments->sum('paid_amount')` in `openEdit()`.

#### `NEW-22` | Severity: **P1** | `Purchase::delete()` Orphans FIFO Audit Rows, `splitInvoice()` Shifts Cash Dates & Party Reassignment Orphans Returns
- **Files & Lines:** `RetailPurchaseService.php::delete()` (L387–407), `splitInvoice()` (L448–552), `update()` (L286); `RetailSalesService.php::updateFullInvoice()` (L367); Battery equivalents
- **Technical Root Cause & Failure Scenario:**
  1. Credit purchase (`paid_amount=0`, 0 initial payment rows) paid later via FIFO creates 1 `purchase_payment_details` + 1 `supplier_due_collections` row. `delete()` checks only `$payments->count() > 1`, so it deletes the purchase + payment, **orphaning `supplier_due_collections`** and mutating past-date cash ledgers.
  2. `splitInvoice()` sets new split payment date to `$splitDate` (shifting cash dates), drops `transaction_id`, leaves zombie `0.00` `'Fully Paid'` rows, and skips checking `purchase_returns` table directly.
  3. Changing `customer_id` / `supplier_id` during edit does not lock/validate the target party or update linked `product_returns.customer_id` / `purchase_returns.supplier_id`.
- **Proposed Minimal Safe Fix:** Block `Purchase::delete()` whenever any payment exists on a date `!= purchase.date` (or any linked `supplier_due_collections` exists); preserve original payment dates/`transaction_id` in `splitInvoice()`; block party change when returns exist (or update return party IDs atomically).

---

### B.2. Financial Math, Due Collection, Reconciliation & Reporting Audit

#### `NEW-07` | Severity: **P0** | Sales Return Discount Reversal Omitted in ALL 4 Profit Formulas (Confirmed Live Error on Order `#160`)
- **Files & Lines:**
  - `RetailReportService.php`: `periodKpis()` L104–105, L153–167; `trendSeries()` L227, L261–263; `salesReport()` L498, L503; `incomeExpenseSummary()` L647, L678, L682
  - `BatteryReportService.php`: `periodKpis()` L101–102, L147–161; `trendSeries()` L219, L252–254; `salesReport()` L470, L475; `incomeExpenseSummary()` L601, L632, L636
- **Technical Root Cause & Failure Scenario:** `createSalesReturn()` records proportional discount reversal in `product_returns.discount_amount` while keeping `orders.discount_amount` at the gross pre-return value. All 4 report methods compute margin on post-return qty (`quantity - return_quantity`) and subtract the **full gross `orders.discount_amount`** without subtracting `SUM(product_returns.discount_amount)`:
  - **100% return of a ৳200-discounted invoice** yields **-৳200.00 phantom loss** (true profit: ৳0.00).
  - **Live Proof (`marsscorpdb.sql` Order `#160` / `#InvID00157`):** `discount_amount = 20.00`, return `#14` (`#RET00005`) reversed `discount_amount = 7.79`. True gross profit = `555.00 - (20.00 - 7.79) = ৳542.79`; all 4 V2 reports output **`৳535.00`** (understated by `৳7.79`).
- **Proposed Minimal Safe Fix:** Deduct `GREATEST(0, orders.discount_amount - COALESCE(SUM(product_returns.discount_amount by order_id), 0))` in all 4 report methods across both Retail & Battery.

#### `NEW-08` | Severity: **P0** | Due-Collection Discounts (`order_payment_details.discount_amount`) Completely Omitted from ALL Profit & Discount Reports (Live ৳700.00 Overstatement)
- **Files & Lines:** `RetailDueCollectionService.php` (L132–145), `BatteryDueCollectionService.php` (L127–140), `RetailReportService.php` (L105, L166, L227, L263, L498, L503, L647, L682), `BatteryReportService.php` (L102, L160, L219, L254, L470, L475, L601, L636)
- **Technical Root Cause & Failure Scenario:** Discounts waived during due collection (`collectCustomerDue()` / `recordDirectPayment()`) are stored exclusively in `order_payment_details.discount_amount` (never added to `orders.discount_amount`). All 4 profit/discount reports sum only `orders.discount_amount`.
  - **Live Proof (`marsscorpdb.sql`):** Order `#43` (`opd#201`: ৳250), Order `#47` (`opd#205`: ৳200), Order `#153` (`opd#225`: ৳250) → **Live Retail Gross Profit & Net Profit are overstated by ৳700.00 today** (plus 100% of all future due-collection discounts).
- **Proposed Minimal Safe Fix:** Include `COALESCE(SUM(order_payment_details.discount_amount), 0)` in effective discount deducted by all 4 reports (after normalizing legacy duplicate discount rows `#158` and `#171` on Orders `#100` & `#83` per `NEW-21`).

#### `NEW-09` | Severity: **P0** | `openingBalanceForDate()` Hardcodes `'0.00'` When No Anchor Row Exists (Breaks Cash Continuity Across Live DB)
- **Files & Lines:** `RetailReportService.php::openingBalanceForDate()` (L273–297, specifically L281–283) & `BatteryReportService.php::openingBalanceForDate()` (L261–284, specifically L269–271); `RetailOpeningBalanceList.php::save()` (L60)
- **Technical Root Cause & Failure Scenario:** Live `marsscorpdb.sql` has **0 rows** in both `opening_balances` and `battery_opening_balances`. Because `openingBalanceForDate()` returns `'0.00'` when `! $latest`, `dailyLedger('2026-10-01', '2026-10-01')` starts at **`৳0.00`** instead of September's closing balance—so **Day N Closing Balance != Day N+1 Opening Balance on every live date**. Additionally, `RetailOpeningBalanceList::save()` calls `updateOrCreate(['id' => null], ...)` which crashes with a MySQL unique-key error on `opening_balances_date_user_id_unique` if the same user saves a second anchor on the same date.
- **Proposed Minimal Safe Fix:** When `! $latest`, compute cumulative net cash flow strictly prior to `$target` (`date < $target`). Fix `RetailOpeningBalanceList::save()` to key `updateOrCreate` by `['date' => ..., 'user_id' => ...]` when `$editingId` is null (or validate uniqueness cleanly).

#### `NEW-10` | Severity: **P0** | `dailyReceiptPayment()` vs `dailyLedger()` vs `netCashFlowBetween()` Join & Filter Divergence + Supplier Name Collision
- **Files & Lines:** `RetailReportService.php` (L305–322, L336–443, L554–611) & `BatteryReportService.php` (L292–312, L323–424, L512–567)
- **Technical Root Cause & Failure Scenario:** `dailyReceiptPayment()` uses `INNER JOIN` on `purchases`, `suppliers`, and `expense_types`, whereas `dailyLedger()`, `netCashFlowBetween()`, and `periodKpis()` do not join `suppliers`/`expense_types` (and Retail omits `purchases` join). Furthermore, `dailyLedger()` filters `> 0` while `netCashFlowBetween()` omits `> 0`, and `dailyReceiptPayment()` keys supplier breakdown by `$row->name` (silently merging two suppliers with the same name). Any orphaned payment or null expense type causes `ledger_closing != receipt_payment_closing`.
- **Proposed Minimal Safe Fix:** Use `LEFT JOIN` with `COALESCE` fallback labels in `dailyReceiptPayment()`, enforce identical orphan-purchase filters across all 4 cash-flow methods, and key supplier maps by `suppliers.id`.

#### `NEW-11` | Severity: **P0** | Overpayments & Zero-Target Due Collections Silently Swallowed With Green Success Toast
- **Files & Lines:** `RetailDueCollectionService.php` (`collectCustomerDue()` L28–188, `paySupplierDue()` L196–357), `BatteryDueCollectionService.php` (L27–182, L191–325), plus Livewire callers (`RetailCustomerDueList.php` L89–105, `RetailCustomerProfile.php` L52–68, `RetailSupplierDueList.php` L90–105, `RetailSupplierProfile.php` L81–98, and Battery mirrors)
- **Technical Root Cause & Failure Scenario:**
  1. Paying `৳1,500` on a `৳1,000` customer due applies `৳1,000`, silently drops `৳500` (cash drawer vs ledger ৳500 mismatch), and shows `"Due collected!"`.
  2. Submitting `paid_amount = 500` with `collection_type = 'previous'` when `previous_due = 0` writes **0 DB rows**, logs `"Prev: ৳0.00, Invoices: ৳0.00"`, and shows a green success toast.
  3. `RetailSupplierDueList` / `BatterySupplierDueList` validate against unlocked `$payTotalDue` using raw `(float)` + `0.009` even when `$collection_type !== 'all'`.
- **Proposed Minimal Safe Fix:** Inside `DB::transaction()` right after acquiring locks, compute `$targetDue` for `$collectionType` and throw `InvalidArgumentException` if `$targetDue <= 0` or `Money::add($availPaid, $availDiscount) > $targetDue`.

#### `NEW-26` | Severity: **P1** | Timezone Hardcoded to `'UTC'` + `DateFilter` Overflow & Semantic Mismatch Bugs
- **Files & Lines:** `config/app.php` (L68), `.env` (L5), `app/Support/DateFilter.php` (`resolveRange()` L44–49, `parseDateString()` L80–103, `dateSql()` L108–118, `applyDateFilter()` L120–131), all 9 Report Livewire components (e.g. `RetailSalesReport.php` L40), `RetailDueCollectionService.php` (L47–50, L215–218), `BatteryDueCollectionService.php` (L46–49, L210–213)
- **Technical Root Cause & Empirically Verified Failure Scenarios:**
  1. **`APP_TIMEZONE=UTC` instead of `Asia/Dhaka` (UTC+6):** Between 00:00–05:59 AM BST, `Carbon::today()` resolves to yesterday. Live `marsscorpdb.sql` Order `#158` already exhibits this (`invoice_date='2026-12-01'`, `created_at='2026-11-30 23:00:00'`).
  2. **`DateFilter::parseDateString()` silent corruption (empirically tested in PHP 8.3):** `'10/25/2026'` → **`'2028-01-10'`** (+15 months!), `'2026-02-30'` → `'2026-03-02'`, `'31-02-2026'` → `'2026-03-03'`. Missing `!` reset and round-trip `$dt->format($fmt) === $datePart` check.
  3. **`'last_month'` mismatch + Day-31 overflow:** `DateFilter::resolveRange('last_month')` returns **Last 30 Days** (`subDays(29)`), whereas all 9 Report Livewire components return **previous calendar month** using `subMonth()`—which on Day 29–31 (e.g., `2026-03-31`) overflows back to **`2026-03-01`..`2026-03-31`**!
  4. **`dateSql()` & `applyDateFilter()`:** Drops single-digit (`6-10-2026`) / slash-YMD (`2026/09/15`) / leading-space strings, drops `NULL` dates in `'all_time'` report queries (`2020-01-01`..today) while Dashboard `'all_time'` includes them, and does not normalize/swap direct calls.
  5. **Due Collection `Carbon::parse()`:** `Carbon::parse('06/10/2026')` swaps to June 10 (`2026-06-10`); FIFO sorts raw strings instead of normalized ISO dates.
- **Proposed Minimal Safe Fix:** Set `APP_TIMEZONE=Asia/Dhaka`; enforce strict round-trip format validation in `parseDateString()`; replace `subMonth()` with `subMonthNoOverflow()`; align `'last_month'` vs `'last_30_days'`; normalize inputs inside `applyDateFilter()` and Due Collection services.

#### `NEW-27` | Severity: **P1** | Cross-Report Discrepancies, Float-Cast Reconciliation & Missed Reconciliation Invariants
- **Files & Lines:** `RetailReportService.php` (L51, L104, L130, L145, L494–501, L643–651), `BatteryReportService.php` (L101, L121, L140, L466–472), `RetailDueCollectionService.php` (L371, L405), `RetailSupplierDueList.php` (L140), `FinancialReconciliationService.php` (Retail L102–108, L87, L179–192; Battery L58–64, L100–106, L175–188)
- **Technical Root Cause & Failure Scenarios:**
  1. **Gross vs Net Sales Mismatch (`৳25,997.00` live difference):** Dashboard `periodKpis()` & `trendSeries()` sum GROSS `orders.sub_total` (pre-return), while `salesReport()` & `incomeExpenseSummary()` sum NET post-return `selling_price * (qty - return_qty)`. Dashboard filters returns by `product_returns.date`; `salesReport()` filters by `orders.invoice_date` (`2026-10-20` shows `৳0` return on Dashboard vs `৳8,500` on Sales Report).
  2. **VARCHAR `withSum` float math:** `RetailSupplierDueList.php:140` runs `withSum('purchases', 'due_amount')` on `VARCHAR(255)` (MySQL sums as `DOUBLE` float).
  3. **Integer truncation in `salesReport()`:** `(int) round((float) $d->quantity)` truncates fractional quantities (`2.5` → `3`), unlike SQL `DECIMAL(15,2)` used in `periodKpis()`/`incomeExpenseSummary()`.
  4. **`FinancialReconciliationService` gaps:** Uses raw `abs((float) Money::sub(...)) > 0.05` in Retail `reconcileOrders()` and both Battery methods; eager-loads `productReturns` and never checks `return_adjustment_amount` or `return_quantity` sync (missed live Order `#40` `3840.31` vs `1982.70` mismatch); ignores `purchase_payable_amount == due_amount` (missed live Purchase `#34`: `due=193635` vs `payable=65808`); ignores orphan rows (missed 10 orphan `order_details` and 1 orphan `battery_purchase_payment_details`); hardcodes `$start = '2026-01-01'` and never checks `Day N closing == Day N+1 opening`.
- **Proposed Minimal Safe Fix:** Standardize Net vs Gross sales labels/math across Dashboard & Reports; cast `purchases.due_amount` as `DECIMAL(15,2)` in `RetailSupplierDueList`; use `Money` in `salesReport()` and `FinancialReconciliationService` (`0.01` tolerance); add return-sync, orphan-row, `purchase_payable_amount`, and opening-balance roll-forward assertions to `reconcile()`.

---

### B.3. Database Compatibility with Existing Live `marsscorpdb.sql` & Migrations Audit

#### B.3.1. Model-vs-Schema Compatibility Matrix (`48` Models vs `marsscorpdb.sql` 55 Tables)

Automated inspection of all 48 Eloquent Models (`6` Shared, `22` Retail, `20` Battery) against `marsscorpdb.sql` + `php artisan migrate --pretend` confirmed:

| Schema Element | Status in `marsscorpdb.sql` | Covered by V2 Migration? | Risk / Action Required |
| :--- | :---: | :---: | :--- |
| `user_activity_logs` table | **Missing** | Yes (`2026_11_19_000001_..._if_missing.php`) | Safe additive migration. |
| `investor_infos` & `invests` tables | **Missing** | Yes (`2026_11_19_000002_..._if_missing.php`) | Safe additive migration. |
| `users.remember_token` (`varchar(100)`) | **Missing** | Yes (`2026_11_21_000001_..._if_missing.php`) | **Required** before login with "Remember me" works. |
| `battery_products.door_side` (`varchar(255)`) | **Missing** | Yes (`2026_11_29_000001_..._if_missing.php`) | See `NEW-31` below (copy-pasted Retail POS stub). |
| `products.door_side` (`varchar(50)`) | **Already Exists** | N/A (already in live DB) | Fully used in Retail POS, Product List & Invoice Print. |
| `battery_migration_mappings` table | **Exists (0 rows)** | Unused in V2 | Harmless legacy table; safe to leave intact. |
| All other 54 live tables & columns | **100% Matched** | N/A | All `$fillable` / `$casts` columns exist, **but 51 numeric/monetary/date columns are `VARCHAR(255)`** requiring defensive SQL casts (`NEW-32`, `NEW-35`). |

#### B.3.2. Live Production Data Anomalies Discovered in `marsscorpdb.sql`

| Live Anomaly in `marsscorpdb.sql` | Exact Records | Impact on V2 Cutover |
| :--- | :--- | :--- |
| **10 Orphan `order_details` rows** (`product_id` missing from `products`) | `OD#28,29,31,35,36,77,78,80,81,82` across 7 invoices (`#InvID00020`, `00022`, `00025`, `00028`, `00030`, `00031`, `00032`); missing product IDs `358,359,361,362,363,566` | Raw `marsscorpdb.sql` import fails MySQL Error `1452` without `FOREIGN_KEY_CHECKS=0`. Opening/editing those 7 invoices in V2 must handle `$detail->product === null` cleanly. |
| **1 Orphan `battery_purchase_payment_details` row** | `id=1, purchases_id=1, paid_amount=0.00, 2026-10-06` (`battery_purchases` has 0 rows) | Fails raw `marsscorpdb.sql` import at line 4303 (Error `1452`). Battery reports guard via `INNER JOIN battery_purchases`, but row should be removed via approved cleanup script. |
| **2 Negative-Stock Retail Products** | Product `#779` (`SWD- Lacquared`, `qty=-1`, `cost=12988.26`) & Product `#802` (`China Ban(R)`, `qty=-1`, `cost=0`) | `StockService::summaryMetrics()` subtracts `-2` from `total_units` (`NEW-32`). POS blocks selling them; physical stock recount needed. |
| **4 Non-ISO `DD-MM-YYYY` `product_returns.date` rows** | `'06-10-2026'`, `'24-10-2026'`, `'30-09-2026'`, `'18-11-2026'` | Parsed by `DateFilter::dateSql()`, but breaks any raw `whereDate`/`DATE()` query. |
| **3 Drifted `orders.paid_amount` vs `order_payment_details`** | Order `#40` (`39063.95` vs `40000.00`), Order `#42` (`45600.00` vs `51300.00`), Order `#56` (`1480.00` vs `1740.00`) | Triggered by V1 bugs; editing Order `#56` in V2 currently overwrites its receipt (`NEW-21`). |
| **2 Duplicate-Discount Legacy Orders** | Order `#83` (৳30) & Order `#100` (৳195) stored on both `orders` and `order_payment_details` | Double-deducted in `updateFullInvoice()` and `reconcileOrders()` (`NEW-21`). |
| **3 Due-Collection Discount Orders** | Orders `#43` (৳250), `#47` (৳200), `#153` (৳250) in `order_payment_details.discount_amount` | Omitted from all V2 profit reports (`+৳700.00` overstatement, `NEW-08`). |
| **1 Discounted Return Order** | Order `#160` (`#InvID00157`, `discount=20.00`, return `#14` `discount_amount=7.79`) | Return discount reversal omitted from V2 profit reports (`-৳7.79` understatement, `NEW-07`). |
| **1 `purchase_payable_amount` Mismatch** | Purchase `#34`: `due_amount=193635` vs `purchase_payable_amount=65808` | Unchecked by `FinancialReconciliationService` (`NEW-27`). |
| **0 `opening_balances` Rows** | Retail `0` rows, Battery `0` rows | Triggers `openingBalanceForDate()` returning `'0.00'` on every date (`NEW-09`). |
| **9 Missing Legacy Upload Files** | 1 row in `purchases` (`uploads/purchases-img/...`) + 8 rows in `suppliers` (`uploads/supplier-img/...`) absent from local repo | Must `rsync` live `/www/wwwroot/marsscorp.injaazh.com/public/uploads/` before cutover. |

#### `NEW-31` | Severity: **P1** | Migration & Git Hygiene Blockers (`.gitignore` Regressions, Deleted Base Migrations & `battery_products.door_side` Copy-Paste Stub)
- **Files & Lines:**
  - `.gitignore` (missing `*.sql` and `*.zip`, previously present in `HEAD:.gitignore`)
  - Repo root untracked files: `marsscorpdb.sql` (`365,380 B`), `project.zip` (`39,918,417 B` / `38.1 MB`), plus `public/uploads/` (`147` tracked legacy files + `8` untracked files; note `bootstrap/cache/*.php` IS properly ignored via `bootstrap/cache/.gitignore`)
  - `database/migrations/` (all **64 base migrations** from `HEAD` deleted; only 5 incremental migrations remain)
  - `database/migrations/2026_11_29_000001_add_door_side_to_battery_products_table_if_missing.php` + `app/Livewire/Battery/Pos/BatteryPosTerminal.php` (L87, L311–363, L418) + `resources/views/livewire/battery/pos/battery-pos-terminal.blade.php` (L1091–1142)
- **Technical Root Cause:**
  1. Removing `*.sql` from `.gitignore` exposes live production SQL dump `marsscorpdb.sql` (and `38.1 MB` `project.zip`) to accidental `git add .` commit & data leak.
  2. Deleting all 64 base migrations breaks fresh database bootstrapping (`php artisan migrate` / CI / new staging setups cannot create the 55 core tables without an external SQL dump).
  3. **`battery_products.door_side` investigation:** Added solely because `BatteryPosTerminal.php` copy-pasted Retail POS's "Door Handedness" quick-add modal (`isDoorCategory()`, `calculateDoorTotal()`, `newProdDoorSide`, writing `'door_side'` at L418), which crashed without the column. Meanwhile `BatteryProductList`, Battery services, and `BatteryPrintController.php:34` (`'door_side' => null`) never use it—while Retail `products` already has `door_side` (`varchar(50)`) in live `marsscorpdb.sql`.
  4. **Docs-vs-Disk Drift:** `docs/DATABASE_INTEGRITY_REPORT.md` still describes 2 batch-9 migrations and a 306 KB `marsscorp-temp-db.sql`, whereas disk has 5 migrations through batch 12 and a 318 KB HeidiSQL dump.
- **Proposed Minimal Safe Fix:** Restore `*.sql`, `*.zip`, and user uploads rules in `.gitignore` and remove `marsscorpdb.sql` / `project.zip` before pushing; restore a base schema dump (`database/schema/mysql-schema.sql`) or the 64 base migrations for reproducibility; remove the copy-pasted "Door Handedness" UI from `BatteryPosTerminal` (or leave the nullable migration harmlessly if door-side battery metadata is desired).

---

### B.4. Livewire Authorization, Security, Linux Case-Sensitivity, Print & Performance Audit

#### `NEW-12` | Severity: **P0** | Livewire 4 Persistent Middleware Missing Custom RBAC/Approval Middlewares (`63/65` Components Unguarded)
- **Files & Lines:** `app/Providers/AppServiceProvider.php` (`boot()` L18–30), `bootstrap/app.php` (L22–31), and 63 of 65 components in `app/Livewire/`
- **Technical Root Cause & Failure Scenario:** Livewire 4 only re-executes Laravel's built-in `Authenticate`/`Authorize` middlewares on `/livewire/update`. Custom aliases `CheckPermission`, `EnsureAdmin`, and `EnsureDeveloper` are never registered via `Livewire::addPersistentMiddleware(...)`, and 63/65 Livewire components perform **zero** authorization checks inside their `public` methods. If an admin revokes a user's `status` (`rejected`) or removes a permission (`purchase`, `invoice_list`), that user can keep executing `savePurchase()`, `deletePurchase()`, `submitFullEdit()`, `submitCollect()`, etc. indefinitely over `/livewire/update`.
- **Proposed Minimal Safe Fix:** Register `Livewire::addPersistentMiddleware([CheckPermission::class, EnsureAdmin::class, EnsureDeveloper::class]);` in `AppServiceProvider::boot()` AND enforce explicit `abort_unless(...)` permission checks inside every mutating public Livewire method.

#### `NEW-13` | Severity: **P0** | Unauthorized User Creation & Arbitrary `super_admin` Role Injection via Expense Quick-Staff Modal
- **Files & Lines:** `app/Livewire/Retail/Expense/RetailExpenseList.php` (`saveQuickStaff()` L328–347, `$quickStaffRole` L91) & `app/Livewire/Battery/Expense/BatteryExpenseList.php` (`saveQuickStaff()` L333–352, `$quickStaffRole` L92)
- **Technical Root Cause & Failure Scenario:** Any non-admin holding `perm:expense` can invoke `saveQuickStaff()` directly, creating rows in `users` with unvalidated `$quickStaffRole` (e.g. `'super_admin'` or `'admin'`), unvalidated email (no `unique` or `User::DEVELOPER_EMAIL` guard), and zero `ActivityLogger` audit entry—bypassing the Developer-only user management boundary.
- **Proposed Minimal Safe Fix:** Restrict `saveQuickStaff()` strictly to `isDeveloper()`, OR hardcode `'role' => 'staff'`, `'status' => 'pending'`, validate unique email blocking `User::DEVELOPER_EMAIL`, and log via `ActivityLogger`.

#### `NEW-14` | Severity: **P0** | Hardcoded Plaintext Developer Backdoor Password in Version-Controlled Migration + Missing Update Guard
- **Files & Lines:** `database/migrations/2026_11_21_000002_create_hidden_developer_user.php` (`up()` L19–30, plaintext `'Developer@2027!'` at L24) & `app/Models/Shared/User.php` (`booted()` L20–27)
- **Technical Root Cause & Failure Scenario:** Hardcodes `dev@marsscorp.com` / `Developer@2027!` as a hidden `super_admin` using `updateOrCreate` (any repo leak exposes full super-admin takeover, and re-running the migration resets any rotated password back to `'Developer@2027!'`). `User::booted()` hooks only `deleting` (no `updating` protection against role/email tampering).
- **Proposed Minimal Safe Fix:** Read initial password exclusively from `env('DEVELOPER_INITIAL_PASSWORD')` (skip/throw if unset), switch `updateOrCreate` to `firstOrCreate`, rotate production password immediately, and add a `static::updating` guard on `User`.

#### `NEW-15` | Severity: **P0** | Arbitrary File Deletion Inside `public/uploads/` via Unlocked `$existingImage` / `$existingLogo` Livewire Properties
- **Files & Lines:** `app/Services/Shared/SafeImageUploadService.php` (`store()` L42–44, `delete()` L49–61) + 10 Livewire components (`RetailProductList.php` L60/285, `BatteryProductList.php` L68/272, `RetailCustomerList.php` L44/116, `BatteryCustomerList.php` L44/116, `RetailSupplierList.php` L56/104, `BatterySupplierList.php` L52/95, `RetailBrandList.php` L40/97, `BatteryBrandList.php` L38/88, `RetailCategoryList.php` L40/97, `BatteryCategoryList.php` L38/88)
- **Technical Root Cause & Failure Scenario:** Unlocked public `$existingImage`/`$existingLogo` properties are passed straight as `$oldPath` into `SafeImageUploadService::store()`, which unlinks any path under `public/uploads/`. Any editor can tamper `$existingImage` in the Livewire snapshot to delete another entity's purchase receipt or user avatar.
- **Proposed Minimal Safe Fix:** Load the previous path strictly from the database record inside `save()` (`$this->editingId ? Model::findOrFail($this->editingId)->img_url : null`) and mark `$editingId` / `$existingImage` `#[Locked]`.

#### `NEW-16` | Severity: **P0** | Cashier COGS Leakage in POS & Unauthorized Historical COGS Tampering via `updateFullInvoice()`
- **Files & Lines:** `RetailPosTerminal.php` (L58, L203) + `retail-pos-terminal.blade.php` (L444, L650), `BatteryPosTerminal.php` (L57, L197) + `battery-pos-terminal.blade.php` (L434, L621), `RetailInvoiceList.php` (L98, L269, L291, L308–325), `BatteryInvoiceList.php` (L91, L253, L268, L280–296), `RetailSalesService.php::updateFullInvoice()` (L250), `BatterySalesService.php::updateFullInvoice()` (L238)
- **Technical Root Cause & Failure Scenario:** Cashiers (`canViewProfit = false`) see every product's purchase cost on POS cards and editable cart inputs, and receive `'price'` (COGS) in `RetailInvoiceList::$editItems`. Both `SalesService::updateFullInvoice()` methods trust client-supplied `$item['price']`, allowing any cashier with `invoice_list` to tamper with historical COGS and falsify net profit reports.
- **Proposed Minimal Safe Fix:** Strip `cost_price`/`price` from POS & Invoice Edit payloads when `! canViewProfit()`, wrap POS cost UI in `@if($canViewProfit)`, and ignore client-supplied `price` inside `updateFullInvoice()` (preserve `$matchedDetail->price` for existing lines and `$product->cost_price` for newly added lines).

#### `NEW-17` | Severity: **P0** | Cross-Module Privilege Escalation via Inline Quick-Actions, Unenforced 21 Child Permissions & Investor CRUD Under `perm:report`
- **Files & Lines:** `RetailPosTerminal.php` (`createQuickCustomer()` L372, `createQuickProduct()` L408), `BatteryPosTerminal.php` (L365, L400), `RetailInvoiceList.php` (`submitReturn()` L185, `submitPayment()` L226, `submitFullEdit()` L308), `BatteryInvoiceList.php` (L178, L218, L280), `RetailPurchaseList.php` (L482–902) & `BatteryPurchaseList.php` (L481–894), `routes/retail.php` (L113–114 & all groups), `routes/battery.php`
- **Technical Root Cause & Failure Scenario:** None of the 21 child permissions defined in `PermissionRegistry::GROUPS` are enforced on any route or Livewire method. A cashier (`product=false`, `customer=false`, `return=false`) can create products with arbitrary stock/cost, create customers with arbitrary opening debt, process sales returns, and edit invoices. A user with read-only `perm:report` can create/edit/delete Investor & Investment records (`RetailInvestorInfoList` / `RetailInvestList`).
- **Proposed Minimal Safe Fix:** Enforce granular child/cross-module permissions on routes and inside every mutating Livewire action (`canAccess('product_list')`, `canAccess('return_list')`, `canAccess('due_payment')`, etc.), and gate Investor CRUD behind `admin` or a dedicated write permission.

#### `NEW-23` | Severity: **P1** | Profit & Cost Valuation Leaked to Non-Admin Staff Across Multiple Views & JSON Exports
- **Files & Lines:** `retail-income-expense-report.blade.php` (L69–72) & `battery-income-expense-report.blade.php` (L69–72 — NET PROFIT KPI card missing `@if($canViewProfit)`), `retail-dashboard.blade.php` (L455–459) & `battery-dashboard.blade.php` (L444–447 — `Total Stock Cost Value` unconditional), `RetailStockOutReport.php` (L62) / `BatteryStockOutReport.php` (L62), `RetailStockOverview.php` (L144, L157) / `BatteryStockOverview.php` (L142, L155 — embeds `cost` column in `data-rows` JSON), `RetailProductList.php` (L382–383) / `BatteryProductList.php` (L353–354), `RetailReturnManagement.php` (L46, L245) / `BatteryReturnManagement.php` (L46, L252)
- **Proposed Minimal Safe Fix:** Gate all profit, cost valuation, and `cost_price` fields/exports behind `auth()->user()?->canViewProfit()` and gate the Purchase Return tab behind `canAccess('purchase')`.

#### `NEW-24` | Severity: **P1** | Activity Log RBAC Contradiction — Regular `admin` Discovers Hidden Developer & Can Wipe Entire Audit Trail
- **Files & Lines:** `routes/web.php` (L40–42 uses `middleware('admin')` instead of `'developer'`), `app/Livewire/Shared/Settings/UserActivityLogPage.php` (`mount()` L32, `clearAllLogs()` L78–86 check `isAdmin()`; `render()` L94–101 queries `User` & `UserActivityLog` without excluding `User::DEVELOPER_EMAIL`), contradicting `PermissionRegistry::canViewActivityLog()` (L138–141 -> `isDeveloper()`).
- **Proposed Minimal Safe Fix:** Align `routes/web.php` L41 (`middleware('developer')`), `UserActivityLogPage::mount()` & `clearAllLogs()` to `isDeveloper()` (or, if admins get read-only audit access, filter developer records out and restrict `clearAllLogs()` strictly to `isDeveloper()`).

#### `NEW-25` | Severity: **P1** | Revoked User Infinite HTTP 302 Redirect Loop, Unguarded Profile Route & Missing Login Rate Limiting
- **Files & Lines:** `CheckPermission.php` (L16–18), `EnsureAdmin.php` (L16–18), `EnsureDeveloper.php` (L15–17), `bootstrap/app.php` (L29–30), `routes/web.php` (L22–32), `app/Livewire/Shared/Auth/LoginPage.php` (`authenticate()` L30–68)
- **Technical Root Cause & Failure Scenario:** When an active user's status is changed to `'rejected'`/`'pending'`, middlewares redirect to `login` **without calling `Auth::logout()`**, causing `guest` middleware to redirect back to `/admin-dashboard` in an infinite 302 loop. `/admin-dashboard-user-profile` omits approval verification. `LoginPage::authenticate()` has zero `RateLimiter` throttling (enabling unlimited brute-force against `dev@marsscorp.com`) and matches non-unique `mobile`.
- **Proposed Minimal Safe Fix:** Call `Auth::logout()`, invalidate session, and regenerate CSRF token on unapproved user detection; apply approval check to all `auth` routes; add `RateLimiter` (e.g., 5 attempts/min per identifier+IP) to `LoginPage::authenticate()`.

#### `NEW-28` | Severity: **P1** | POS Percentage Discount + Exchange Amount Calculation Divergence & POS-to-Invoice 403 Redirect
- **Files & Lines:** `RetailPosTerminal.php` (`subTotal()` L288–291, `netPayable()` L303–311, `completeSale()` L464–489), `BatteryPosTerminal.php` (L282–304, L453–478), `RetailSalesService.php::createOrder()` (L79–86), `BatterySalesService.php` (L74–81), `routes/retail.php` (L47–56)
- **Technical Root Cause & Failure Scenario:** When `discount_type === 'percent'` AND `exchange_amount > 0` (or `delivery_charge > 0`), POS calculates percent discount on `itemsTotal + delivery_charge` and subtracts `exchange_amount`, whereas `createOrder()` recomputes discount solely on `itemsTotal` and **silently drops `exchange_amount`**, creating phantom `due_amount`. Also `completeSale()` redirects to `*.invoice.show` (`perm:invoice_list`), throwing 403 for cashiers granted `pos_terminal=true, invoice_list=false`.
- **Proposed Minimal Safe Fix:** Pass `exchange_amount` explicitly into `createOrder()`, compute percent discount consistently on `itemsTotal`, and allow invoice print routes for users holding `pos_terminal` OR `invoice_list`.

#### `NEW-29` | Severity: **P1** | Print Controllers & View Bugs (Null `return_number` Voucher Leak, Missing Delivery Charge, Wrong Branding & Broken Customer/Unit Fields)
- **Files & Lines:**
  - `RetailPrintController.php` (`latestReceipt()` L24–31, `purchase()` L101, `salesReturn()` L127, `purchaseReturn()` L152), `BatteryPrintController.php` (`salesReturn()` L112, `purchaseReturn()` L137), `RetailReturnManagement.php` (`openSummary()` L286–295), `BatteryReturnManagement.php` (L293–302)
  - `resources/views/print/marss-invoice.blade.php` (L7–8, L105–117) & `resources/views/print/marss-return.blade.php` (L26)
  - `resources/views/livewire/retail/customer/retail-customer-profile.blade.php` (L27–28) & `battery-customer-profile.blade.php` (L27–28)
  - `resources/views/livewire/battery/pos/battery-pos-terminal.blade.php` (L1073)
- **Technical Root Cause & Failure Scenarios:**
  1. Legacy returns with `return_number = null` or `''` match ALL other null/empty returns across unrelated customers/suppliers in `where('return_number', $ret->return_number)`, merging strangers' returns onto one printed voucher.
  2. `marss-invoice.blade.php` L7–8 computes `$netBill = (subTotal - discountAmount) - returnedAmount`, **omitting `$deliveryCharge`**, so printed `Net Amount` and `In Words` disagree with `Paid + Due`.
  3. `RetailPrintController::purchase()` L101 and `marss-return.blade.php` L26 hardcode `'All Kinds of Dry & Gel Battery Supplier'` on Retail documents.
  4. `RetailPrintController::latestReceipt()` returns the globally latest order across all cashiers rather than the current cashier's order.
  5. Both customer profile Blade views read **`$customer->image`** instead of **`$customer->img_url`** (avatars never render).
  6. `battery-pos-terminal.blade.php` L1073 renders **`{{ $u->name }}`** instead of **`{{ $u->unit_name }}`** (blank unit dropdown in Battery POS Quick Product modal).
- **Proposed Minimal Safe Fix:** Guard `filled($ret->return_number)` before batching; include `$deliveryCharge` in `$netBill`; pass module tagline dynamically; scope `latestReceipt()` to `Auth::id()`; fix `$customer->img_url` and `$u->unit_name`.

#### `NEW-30` | Severity: **P1** | Linux Case-Sensitivity (`Product-img`), Upload Folder Fragmentation, Cross-Module Leak & Dropped Purchase Edits
- **Files & Lines:** `SafeImageUploadService.php` (L17–61), 24 `store()` call sites across Retail & Battery Livewire components (specifically `BatteryPosTerminal.php:379`, `RetailSupplierList.php:106` vs `RetailPurchaseList.php:492`, `BatteryProductList.php:274` vs `BatteryPurchaseList.php:541`, `BatterySupplierList.php:97` vs `BatteryPurchaseList.php:490`), `RetailPurchaseList.php:665–695`, `RetailPurchaseService.php:285–297`, `BatteryPurchaseService.php:269–281`, `RetailCustomerList.php:156`, `RetailSupplierList.php:152`, `UserRoleManagementPage.php:220`
- **Technical Root Cause & Failure Scenarios:**
  1. **Linux Case Bomb:** Legacy `public/uploads/Product-img` (capital `P`, 38 files) vs lowercase `uploads/product-img/...` strings written by V1 fails 404 on Linux ext4; V2 writes to a third folder `'products'`.
  2. **Cross-Module Isolation Leak:** `BatteryPosTerminal.php:379` stores quick-added Battery customer avatars into Retail's `'customers'` directory instead of `'battery_customers'`.
  3. **Internal Fragmentation:** Same entity saves to multiple folders (`supplier-img` vs `suppliers`, `battery-products` vs `battery_products`, `battery-supplier-img` vs `battery_suppliers`).
  4. **Weak MIME validation & Dropped Purchase Edits:** `savePurchase()` validates only `file|max:5120` (no `mimes:`), `SafeImageUploadService::store()` checks only filename extension (no real MIME), uploads before `DB::transaction()` (leaking files on rollback), and `RetailPurchaseService::update()` / `BatteryPurchaseService::update()` **never persist `$data['attach_document']`** (silently discarding updated receipts!).
  5. **Orphaned disk files:** Deleting customers, suppliers, or users never calls `SafeImageUploadService::delete()`, and `delete()` silently skips paths starting with `/uploads/`.
- **Proposed Minimal Safe Fix:** Standardize one canonical lowercase upload folder per entity/module (preserving backward-compatible reads of legacy folders on Linux via `rsync` + lowercase symlink or path normalization), fix `BatteryPosTerminal.php:379`, enforce real MIME validation in `SafeImageUploadService`, persist `attach_document` in `PurchaseService::update()`, and clean up old files via `DB::afterCommit()`.

#### `NEW-32` | Severity: **P1** | Severe N+1 Queries, Full-Table Memory Leaks, Unbounded Loops (DoS) & `summaryMetrics()` Strict-Mode / Negative-Stock Bugs
- **Files & Lines:** `RetailPurchaseList.php` (L954–963, L1060), `BatteryPurchaseList.php` (L945–954, L1048), `RetailPosTerminal.php` (L509–512), `BatteryPosTerminal.php` (L498–501), `RetailInvoiceList.php` (L157–166, L366–368), `BatteryInvoiceList.php` (L150–158, L333–335), `RetailProductList.php` (L380), `RetailStockOverview.php` (L142–161), `RetailBarcodePrint.php` (L135, L160), `BatteryBarcodePrint.php` (L128, L152), `PaginatesCollections.php` (L19), `NotificationBell.php` (L12, L25–39), `RetailStockService.php::summaryMetrics()` (L197–205), `BatteryStockService.php` (L174–182)
- **Technical Root Cause & Failure Scenarios:**
  1. **DoS Vectors:** Setting `seqCount = 50000000` in `BarcodePrint::generateSequentialLabels()` exhausts CPU/RAM; setting unlocked `$perPage = 0` across ~25 Livewire components triggers fatal `DivisionByZeroError` (and `$perPage = 1000000` causes OOM).
  2. **OOM & 65,535 Bind-Param Crash:** `RetailPurchaseList` / `BatteryPurchaseList` run `(clone $query)->pluck('id')` into PHP memory and pass all IDs into `PurchaseReturn::whereIn('purchase_id', $allIds)` on every render, plus retain `->with(...)` on aggregate `$totalsRow` clones (firing 4–5 wasted eager-load queries per keystroke).
  3. **POS & Modal Bottlenecks:** POS loads 100% of customers with correlated `withSum('orders', 'due_amount')` on every cart click; `openReturn()` executes N+1 queries per line item; `StockOverview` serializes the entire catalog into HTML `data-rows` JSON on every render; `NotificationBell` runs 2 full-table `CAST(quantity)` scans on every page load for every user.
  4. **`summaryMetrics()` SQL Hazard:** `CAST(COALESCE(varchar_col, 0) AS DECIMAL(15,2))` throws strict-mode Error `1292` on empty string `''`, and `total_units` subtracts live negative-stock products (`#779`, `#802` with `-1`) from positive stock totals.
- **Proposed Minimal Safe Fix:** Cap `BarcodePrint` sequential labels (`<= 1000`), clamp `$perPage` to `[1..200]` and `$productLimit <= 200`, call `->setEagerLoads([])` on aggregate clones, replace PHP `pluck()`/`get()` sums with SQL subqueries/aggregates, batch-load returns in `openReturn()`, use `NULLIF(TRIM(col), '')` and positive-stock sums in `summaryMetrics()`.

---

### B.5. Medium / Hardening & Refactoring Findings (P2)

#### `NEW-33` | Severity: **P2** | Missing `#[Locked]` Attributes, Battery Supplier Due History Parity Gap & Snapshot `due_amount` Summing
- **Files & Lines:** All mutating Livewire components (target IDs `$editingId`, `$payOrderId`, `$supplierId`, `$customerId`, `$hasMultiplePayments`, `$editHasMultiplePayments`, `NotificationBell::$module`), `BatteryDueCollectionService.php` (L307), `RetailCustomerDueList.php` (L160), `BatteryCustomerDueList.php` (L157), `RetailSupplierDueCollectionList.php` (L77), `BatterySupplierDueCollectionList.php` (L76)
- **Root Cause & Fix:** Annotate server-controlled IDs/flags with `#[Locked]`. Stop summing running-snapshot `due_amount` columns across historical collection rows (currently sums `228635 + 202827 + 193635 = 625,097` across 3 live rows!). Unify `BatterySupplierDueCollectionList` to show both Step-1 and Step-2 FIFO settlements.

#### `NEW-34` | Severity: **P2** | Direct Model Writes Bypassing `StockService`, Catalog `status` Clobbering & Missing FK Child Checks
- **Files & Lines:** `RetailProductList.php` (L241, L262, L295–309), `BatteryProductList.php` (L261–293), `RetailStockService.php` (L40, L74, L115, L135, L151, L170), `BatteryStockService.php` (L40, L71, L109, L126, L139, L155), `BatteryInvoiceList.php` (L274–278), `RetailExpenseList.php` (L287–290), master CRUD lists (`BrandList`, `CategoryList`, `SubCategoryList`, `UnitList`, `ExpenseTypeList`, `InvestorInfoList`), unlocked `max('id')+1` code generators
- **Root Cause & Fix:** Route product quantity edits through `StockService` with `min:0`; stop mutating catalog `products.status` (`'Active'`/`'inactive'`) inside `StockService` (derive stock badge dynamically from `quantity`); preserve multi-barcode arrays in `RetailProductList::save()`; add duplicate-barcode check to `BatteryProductList::save()` and `return_quantity > 0` check to `BatteryInvoiceList::removeEditItem()`; wrap multi-expense save in `DB::transaction()`; add child-record existence checks before master deletes.

#### `NEW-35` | Severity: **P2** | Non-SARGable SQL Date Filters, Missing Date Indexes & Unsafe VARCHAR Casts in Reports
- **Files & Lines:** `app/Support/DateFilter.php` (L108–146), `RetailReportService.php` (L238, L586, L642–643, L653, L760–762), `BatteryReportService.php` (L230, L596–597, L607), `RetailExpenseList.php` (L403–404), `BatteryExpenseList.php` (L408–409), `RetailSupplierDueCollectionList.php` (L65), `BatterySupplierDueCollectionList.php` (L65)
- **Root Cause & Fix:** Use native `whereBetween` for the 10 native `DATE` columns (only 6 columns are `VARCHAR`), add B-tree indexes on business date columns, replace raw `whereDate`/`whereMonth` on VARCHAR `expenses.date` with `DateFilter::applyDateFilter()`, and wrap every `CAST(varchar_col AS DECIMAL(15,2))` with `COALESCE(NULLIF(TRIM(col), ''), '0')`.

#### `NEW-36` | Severity: **P2** | `Money.php` Edge Cases (`toWords()` Drops Negative Sign & Scale-6 Truncation)
- **Files & Lines:** `app/Support/Money.php` (`add()` L50–53, `sub()` L55–58, `mul()` L60–63, `percent()` L75–80, `toWords()` L148–169)
- **Root Cause & Fix:** `Money::toWords(-500.50)` returns positive `'Five Hundred Taka and Fifty Poisha Only'` (drops minus sign), and `mul('0.1234', '0.5678', 6)` truncates at `CALC_SCALE = 6` before rounding (`0.070066` instead of `0.070067`). Prefix `'Minus '` when negative and compute intermediates at `max(self::CALC_SCALE, $scale + 2)`.

#### `NEW-37` | Severity: **P2** | Security & UX Hardening (Raw Exceptions in Toasts, GET Logout, `remember_token` Exposure, Fail-Open Permissions, Pre-Commit Unlink, Silent Zero Selling Price)
- **Files & Lines:** 18 Livewire components (`catch (\Throwable $e)` → toast), `routes/web.php` (L29 GET `/naxus-pos-logout`), `app/Models/Shared/User.php` (L60–63 missing `'remember_token'` in `$hidden`), `PermissionRegistry.php::effectiveFor()` (L173–182 fail-open defaults on partial JSON), `RetailPurchaseService.php::delete()` (L411–413 pre-commit unlink), `RetailSalesService.php::createOrder()` (L68 silent `0.00` clamp on negative/empty `selling_price`)
- **Root Cause & Fix:** Log unexpected exceptions and return generic user messages; require POST+CSRF logout; add `'remember_token'` to `User::$hidden`; fail-closed in `effectiveFor()`; move file unlink to `DB::afterCommit()`; reject negative `selling_price` instead of clamping to free `'0.00'`.

#### `NEW-38` | Severity: **P2** | Minor Reporting & Schema Polish (Low-Stock Thresholds, `bestSellingProducts`, `personalTransactionReport`, `invests` Cash Flow, `decimal(10,2)` Cap)
- **Files & Lines:** `RetailReportService.php` (L59, L717, L743–767), `RetailStockService.php` (L202–204), live `marsscorpdb.sql` `orders`/`order_payment_details`/`purchase_payment_details` (`decimal(10,2)` vs Battery `decimal(15,2)`)
- **Root Cause & Fix:** Align low-stock threshold (`< 10` on Dashboard vs `1..5` on Stock Overview); add `HAVING total_quantity > 0` to `bestSellingProducts()`; configure owner/personal expense types instead of `LIKE '%Personal%'` (live DB uses `'Owner Cost/kaka'`); document or integrate `invests` capital inflows into cash ledger.

#### `NEW-39` | Severity: **P2** | God-Class Decomposition & Retail/Battery Duplication Reduction
- **Files & Lines:** `RetailPurchaseList.php` (`42.8 KB`) / `BatteryPurchaseList.php` (`42.1 KB`), `RetailReportService.php` (`35.3 KB`) / `BatteryReportService.php` (`31.9 KB`), and near-100% duplicated logic across 14 Retail/Battery service classes & ~30 Livewire components.
- **Root Cause & Fix:** Duplication has already caused real drift bugs (`NEW-18`, `NEW-30`, `NEW-31`, `NEW-33`, `NEW-34`). Post-launch, extract shared base traits/abstract services parameterized by module models and split quick-add/pay/split/return modals out of the 42 KB Purchase List components.

---

### B.6. Existing Test Suite Verification (`php artisan test --testdox`)

Executed read-only against `marsscorp-temp-db` (every feature test uses `DatabaseTransactions` — zero persistent writes).

- **Result:** **PASS — 31 / 31 tests passed, 296 assertions, 9.04s** (PHP 8.3.30, PHPUnit 12.5.44)
- **Test Files Inventory (9 files):**
  1. `tests/Feature/Smoke/AllModulesRenderTest.php` (1 test — all shared/retail/battery GET routes render 200 for Admin)
  2. `tests/Feature/Auth/AuthenticationAndRbacTest.php` (7 tests — guest redirect, pending user login block, cashier redirect/RBAC, manager/admin profit & log isolation, hidden developer checks, logout)
  3. `tests/Feature/Financial/RetailFinancialTest.php` (7 tests — WAC & split, POS negative stock, sales/purchase return sync, FIFO no double counting & ledger balance, FIN-13 full edit, FIN-14 profiles, FIN-15 purchase return stock rollback)
  4. `tests/Feature/Financial/BatteryFinancialTest.php` (6 tests — Battery equivalents of RetailFinancialTest)
  5. `tests/Feature/Isolation/CrossModuleIsolationTest.php` (1 test — 12 isolation guarantees)
  6. `tests/Feature/Livewire/LivewireEndToEndWorkflowsTest.php` (4 tests — Retail/Battery POS order+redirect, Battery expense type save, Retail duplicate barcode guard)
  7. `tests/Unit/MoneyAndPermissionsTest.php` (3 tests — `bcmath` arithmetic, BD currency/taka words, role permissions)
  8. `tests/Feature/ExampleTest.php` (1 test) & `tests/Unit/ExampleTest.php` (1 test)

**Why 31/31 Passed Despite 17 P0 Bugs (Test Blind Spots):**
- Tests check GET route RBAC, never revoked-user `/livewire/update` persistent middleware (`NEW-12`) or direct Livewire action calls (`NEW-13`, `NEW-15`, `NEW-16`, `NEW-17`).
- Profit tests never assert a **discounted invoice with partial/full return** (`NEW-07`) or a **due-collection discount** (`NEW-08`).
- Ledger tests run against `marsscorp-temp-db` or single-range checks without verifying **zero-anchor Day N closing == Day N+1 opening** (`NEW-09`) or **overpayments** (`NEW-11`).
- Invoice/Purchase edit tests use single-SKU lines and matching payments, missing **2-line same-SKU `return_quantity` doubling** (`NEW-03`), **duplicate-SKU WAC inflation** (`NEW-04`), **`splitInvoice()` zeroing cash** (`NEW-05`), and **live `marsscorpdb.sql` legacy rows `#40/#42/#56/#83/#100/#153/#160`** (`NEW-21`).

---

## PART C — PRIORITIZED IMPROVEMENT ROADMAP & VERIFIED STRENGTHS

### C.1. Strictly Prioritized Fix Checklist

| Priority | IDs | Mandatory Before Live Cutover? | Core Scope |
| :---: | :--- | :---: | :--- |
| **P0 (Critical)** | `NEW-01` through `NEW-17` (**17 items**) | **YES — HARD BLOCKER** | Livewire 4 persistent middleware + per-action RBAC (`NEW-12`, `NEW-13`, `NEW-16`, `NEW-17`), remove hardcoded `'Developer@2027!'` (`NEW-14`), fix `$existingImage` arbitrary file delete (`NEW-15`), canonical lock ordering & safe doc sequences (`NEW-01`, `NEW-02`), fix `updateFullInvoice()` / `PurchaseService::update()` / `splitInvoice()` / overpayment guards (`NEW-03`..`NEW-06`), fix profit return-discount reversals, due-collection discounts, zero-anchor opening balance, `dailyReceiptPayment` joins & overpayment rejection (`NEW-07`..`NEW-11`). |
| **P1 (High)** | `NEW-18` through `NEW-32` (**15 items**) | **Fix Before Cutover (Security/Data/Linux) or Day-1** | Fix `.gitignore` (`*.sql`, `*.zip`) + base schema + live orphan cleanup (`NEW-31`), Linux `Product-img` / upload folder standardization & `attach_document` on purchase edit (`NEW-30`), `APP_TIMEZONE=Asia/Dhaka` & `DateFilter` overflow fixes (`NEW-26`), profit/cost view leaks & Activity Log RBAC (`NEW-23`, `NEW-24`), revoked-user 302 loop & login rate limit (`NEW-25`), POS percent+exchange fix (`NEW-28`), print/view fixes (`NEW-29`), legacy `#83/#100/#56` handling, WAC/purchase-return/delete guards (`NEW-18`..`NEW-22`), cross-report & reconciliation parity (`NEW-27`), N+1 & DoS caps (`NEW-32`). |
| **P2 (Medium)** | `NEW-33` through `NEW-39` (**7 items**) | **Post-Launch Hardening & Refactor** | `#[Locked]` attributes, direct `StockService` routing & catalog `status` separation, SARGable date indexes, `Money.php` edge cases, exception toast sanitization, GET logout deprecation, God-Class & Retail/Battery deduplication. |

### C.2. What Passed Verification Cleanly in V2 (Do NOT Break During Fixes)

1. **`App\Support\Money` core 2dp math & BD formatting:** Zero float drift at 2dp (`0.1 + 0.2 === '0.30'`), round-half-up, `-0.00` prevention, safe zero-division, accurate Lakh/Crore grouping.
2. **Transaction wrapping across all 11 core service write entry points** (`Sales`, `Purchase`, `Return`, `DueCollection`, `Stock::manualAdjust`) and per-query ascending product ID locking inside individual queries.
3. **Oversell & duplicate cart-line protection** in both Retail & Battery `createOrder()` (aggregates per SKU before validating stock, blocks selling negative-stock live rows `#779`/`#802`).
4. **Elimination of V1 double-counting (`FIN-01`/`FIN-02`) & supplier return double-deduction (`FIN-04`)** across due collection and reporting queries.
5. **Strong Retail vs Battery database isolation** across all 14 domain services (zero cross-module table/model queries — only 1 upload-folder leak in `BatteryPosTerminal.php:379` and 2 tagline strings in print views).
6. **100% additive, idempotent V2 migrations** (`if (!Schema::hasTable/hasColumn)`) verified cleanly via `php artisan migrate --pretend` against live `marsscorpdb.sql`.
