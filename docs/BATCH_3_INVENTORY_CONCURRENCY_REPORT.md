# MARSS Corp — Batch 3 Inventory, Concurrency & Transactional Mutation Hardening Report

**Date:** 2026-12-15  
**Active Git Branch:** `v2-fresh-rewrite` (`main` untouched at `bc34bd0`)  
**Git Commit / Push Status:** Not committed, not pushed (per Architect scope lock)  
**Runtime Stack:** PHP 8.3.30 | Laravel 13.43.0 | Livewire 4.4.8 | PHPUnit 12.5.44 | MySQL (`marsscorp-temp-db` test DB)  
**Scope:** Batch 3 — 11 Tickets (`6 P0`: `NEW-01`..`NEW-06`; `5 P1`: `NEW-18`..`NEW-22`)  
**Verification Gate:** **56 / 56 PHPUnit Tests Passed (739 Assertions)** | **17 / 17 PHP Files Lint-Clean (`0` errors)**

---

## 1. Branch & Scope Discipline Verification

| Guardrail | Verification Result |
|---|---|
| Active Git branch | `v2-fresh-rewrite` |
| `main` branch safety | Untouched at `bc34bd0` |
| Git commit / push | None executed |
| Batch 1 Security & RBAC (`NEW-12..17`, `NEW-23..25`) | 100% preserved (`AuthorizesActions`, middlewares, `User`, and `NEW-16` DB-authoritative COGS in `updateFullInvoice()` verified untouched & tested) |
| Batch 2 Financial Reports (`NEW-07..11`, `NEW-26..27`) | 100% preserved (`RetailReportService`, `BatteryReportService`, `DateFilter`, `FinancialReconciliationService` untouched; all 8 Batch 2 tests green) |
| Batch 4–6 Scope (`NEW-28..32`, Print, Upload paths, `.gitignore`) | Completely untouched |

---

## 2. Ticket Resolution Matrix (11 / 11 Completed)

| Ticket | Severity | Summary of Fix | Target Files |
|---|---|---|---|
| **NEW-01** | P0 | Enforced ONE canonical InnoDB lock acquisition order (**Step 0 Sequence → Step 1 Party `id ASC` → Step 2 Document Header `id ASC` → Step 3 Details `id ASC` → Step 4 Returns & Payments `id ASC` → Step 5 Products `id ASC`**) across all 8 transactional services; removed all legacy `lockForUpdate()->max('id')` and `lockForUpdate()->orderByDesc('id')` header-locking queries. | `RetailSalesService`, `BatterySalesService`, `RetailPurchaseService`, `BatteryPurchaseService`, `RetailReturnService`, `BatteryReturnService`, `RetailDueCollectionService`, `BatteryDueCollectionService` |
| **NEW-02** | P0 | Created strictly additive, idempotent migration `2026_12_15_000001_create_document_sequences_table_and_unique_indexes.php` and `DocumentSequenceService::nextFormatted()` backed by `document_sequences` row locks. Prevents empty-table race collisions and post-delete number reuse while keeping existing `#InvID`, `#BAT-INV`, `#PurID`, `#RET`, `#PRET`, `#BRET`, `#BPRET` formats. Added `UNIQUE` indexes ONLY on header columns (`orders.order_no`, `battery_orders.order_no`, `purchases.purchase_id`, `battery_purchases.purchase_id`) after verifying zero duplicates; deliberately omitted `UNIQUE` on all `*_returns.return_number` columns so multi-item return vouchers continue to share a single `return_number`. | `database/migrations/2026_12_15_000001_create_document_sequences_table_and_unique_indexes.php`, `app/Services/Shared/DocumentSequenceService.php`, `RetailSalesService`, `BatterySalesService`, `RetailPurchaseService`, `BatteryPurchaseService`, `RetailReturnService`, `BatteryReturnService` |
| **NEW-03** | P0 | Hardened `updateFullInvoice()` (Retail & Battery): two-pass detail matching validates explicit `detail_id` strictly (exists on invoice, unused in `$usedDetailIds`, same `product_id` — throws `InvalidArgumentException` on duplicate/swapped tampering); computes per-detail return floor `max(detail.return_quantity, SUM(product_returns.quantity WHERE order_detail_id = detail.id))` without pooling/copying across sibling lines of the same SKU; handles legacy unlinked returns (`order_detail_id IS NULL AND product_id IS NOT NULL`) without stamping `return_quantity` onto brand-new lines; blocks removing any detail with `return_quantity > 0` or linked `product_returns` rows; preserves Batch 1 `NEW-16` historical COGS protection. | `RetailSalesService::updateFullInvoice()`, `BatterySalesService::updateFullInvoice()`, `RetailInvoiceList`, `BatteryInvoiceList` |
| **NEW-04** | P0 | Eliminated wholesale `PurchaseOrderDetail::where('purchase_id', ...)->delete()` in `PurchaseService::update()` (Retail & Battery). Reconciles `purchase_order_details` **in-place** (preserving PKs so `purchase_returns.purchase_order_detail_id` and `purchase_payment_details.purchase_order_details_id` are never orphaned/nulled); enforces per-detail return floors without pooling across sibling lines; blocks removing returned details; sums exact `Money::mul(cost, qty, 6)` per SKU across all lines so saving a duplicate-SKU purchase (`5 @ 100 + 5 @ 200`) untouched yields `deltaQty = 0`, `deltaValue = 0.00`, and zero WAC drift. Updated `RetailPurchaseList::openEdit()` and `BatteryPurchaseList::openEdit()` to emit `'id'` (`detail_id`) and `'return_quantity'` on every edit item. | `RetailPurchaseService::update()`, `BatteryPurchaseService::update()`, `RetailPurchaseList`, `BatteryPurchaseList` |
| **NEW-05** | P0 | Hardened `splitInvoice()` (Retail & Battery): computes authoritative `$historicalPaid` from locked `purchase_payment_details` and rejects with `InvalidArgumentException` whenever `Money::cmp($combinedPayable, $historicalPaid) < 0` before any mutation occurs, preventing settled cash rows from ever being zeroed out. | `RetailPurchaseService::splitInvoice()`, `BatteryPurchaseService::splitInvoice()` |
| **NEW-06** | P0 | Hardened `updateFullInvoice()` and `PurchaseService::update()` (Retail & Battery): rejects edits where `paid > netPayable` (both multi-payment `existingPaid > netPayable` and single/zero-payment `requestedPaid > netPayable`) instead of silently clamping or leaving overpayment; unconditionally recomputes and persists `payment_status` (`Paid` / `Partial Paid` / `Due` on sales payments; `Fully Paid` / `Partial Paid` / `Due` on purchase payments) whenever totals increase or decrease. | `RetailSalesService::updateFullInvoice()`, `BatterySalesService::updateFullInvoice()`, `RetailPurchaseService::update()`, `BatteryPurchaseService::update()` |
| **NEW-18** | P1 | Whenever a settlement discount (`> 0`) is added onto `purchases.discount_amount` / `battery_purchases.discount_amount` via `recordPayment()` or `paySupplierDue()`, if `$purchase->discount_type === 'percent'`, converts `discount_type = 'fixed'` and `discount_rate = null` so later `update()` or `splitInvoice()` calls never wipe out the accumulated settlement discount. | `RetailPurchaseService::recordPayment()`, `BatteryPurchaseService::recordPayment()`, `RetailDueCollectionService::paySupplierDue()`, `BatteryDueCollectionService::paySupplierDue()` |
| **NEW-19** | P1 | Hardened `createPurchaseReturn()` (Retail & Battery): cross-checks remaining returnable quantity using `max($detail->return_quantity, SUM(purchase_returns.quantity for detail))` under lock; computes proportional purchase discount reversal when `$purchase->discount_amount > 0` (capping at remaining unreversed discount and absorbing rounding dust on 100% full return), records `discount_amount` on each `purchase_returns` row, and deducts `netLineCredit = lineAmount - discToReduce` (capped at remaining due) from `due_amount` and `purchase_payable_amount`. | `RetailReturnService::createPurchaseReturn()`, `BatteryReturnService::createPurchaseReturn()` |
| **NEW-20** | P1 | Added `applyPurchaseValueDelta()` (keeping `applyPurchaseDelta()` backward-compatible) and hardened `reverseForPurchaseDelete()` in `RetailStockService` & `BatteryStockService`: routes complete line removal (`newQty === 0`) through `reverseForPurchaseDelete()` so `finalStock === 0` falls back to `fallbackLatestPurchaseCost()`; guards pre-existing negative stock (e.g. live products `#779`/`#802` at `-1`) against crashes or negative WAC; restricts partial-sale cost edits (`currentStock < oldQty`) to the remaining in-stock portion `min(currentStock, oldQty)` (preventing `100 -> 120` after 9/10 sold from blowing up to `300.00`); bounds `reverseForPurchaseDelete()` against remaining purchase min/max costs to prevent partial-sale deletion blowup (`400.00` → clean `200.00` fallback). | `RetailStockService`, `BatteryStockService`, `RetailPurchaseService::update()`, `BatteryPurchaseService::update()` |
| **NEW-21** | P1 | Protected legacy live orders (`#56`, `#42`, `#83`, `#100`) during invoice edit: `RetailInvoiceList::openEdit()` and `BatteryInvoiceList::openEdit()` now load `$editPaidAmount` from authoritative `payments->sum('paid_amount')` when payment rows exist; `RetailSalesService::updateFullInvoice()` and `BatterySalesService::updateFullInvoice()` detect legacy single-payment duplicate discount rows (`payments.count() === 1`, `payment.discount_amount == order.discount_amount > 0`, and `order.due_amount` matches single-discount math) and avoid double-subtracting the discount before Batch 5 normalization. | `RetailInvoiceList::openEdit()`, `BatteryInvoiceList::openEdit()`, `RetailSalesService::updateFullInvoice()`, `BatterySalesService::updateFullInvoice()` |
| **NEW-22** | P1 | Hardened `Purchase::delete()`, `splitInvoice()`, and party reassignment: `delete()` blocks when `payments.count() > 1`, when any payment date differs from `purchase.date`, or when a matching FIFO settlement exists in `supplier_due_collections` / `battery_supplier_due_collections`, and defers `attach_document` deletion into `DB::afterCommit()`; `splitInvoice()` inspects `purchase_returns` directly (not only `detail.return_quantity`), preserves original payment `purchase_due_collection_date` and `transaction_id`, and deletes `0.00` allocations instead of creating zombie `'0.00' / 'Fully Paid'` rows; party reassignment locks old & new party in `id ASC` order, validates target existence, and blocks reassignment whenever returns exist on the invoice/purchase. | `RetailPurchaseService`, `BatteryPurchaseService`, `RetailSalesService::updateFullInvoice()`, `BatterySalesService::updateFullInvoice()` |

---

## 3. Canonical InnoDB Lock-Acquisition Matrix (`NEW-01`)

Every write transaction across all 8 services strictly follows the monotonic lock DAG:

> **Step 0:** `document_sequences` (scope PK) → **Step 1:** Party (`customers`/`suppliers`, `id ASC`) → **Step 2:** Document Header (`orders`/`purchases`, `id ASC`) → **Step 3:** Details (`order_details`/`purchase_order_details`, `id ASC`) → **Step 4:** Returns & Payments (`id ASC`) → **Step 5:** Products (`products`/`battery_products`, `id ASC`)

| Service & Method | Step 0 (Seq) | Step 1 (Party) | Step 2 (Header) | Step 3 (Details) | Step 4 (Ret/Pay) | Step 5 (Products) |
|---|---|---|---|---|---|---|
| `Retail/BatterySalesService::createOrder` | `*_order` | `customers` | — | — | — | `products (id ASC)` |
| `Retail/BatterySalesService::recordDirectPayment` | — | `customers` | `orders` | — | — | — |
| `Retail/BatterySalesService::updateFullInvoice` | — | `customers (id ASC)` | `orders` | `order_details (id ASC)` | `product_returns`, `order_payment_details (id ASC)` | `products (id ASC)` |
| `Retail/BatteryPurchaseService::create` | `*_purchase` | `suppliers` | — | — | — | `products (id ASC)` |
| `Retail/BatteryPurchaseService::update` | — | `suppliers (id ASC)` | `purchases` | `purchase_order_details (id ASC)` | `purchase_returns`, `purchase_payment_details (id ASC)` | `products (id ASC)` |
| `Retail/BatteryPurchaseService::recordPayment` | — | `suppliers` | `purchases` | — | `purchase_payment_details (id ASC)` | — |
| `Retail/BatteryPurchaseService::delete` | — | `suppliers` | `purchases` | `purchase_order_details (id ASC)` | `purchase_returns`, `purchase_payment_details (id ASC)` | `products (id ASC)` |
| `Retail/BatteryPurchaseService::splitInvoice` | `*_purchase` | `suppliers (id ASC)` | `purchases` | `purchase_order_details (id ASC)` | `purchase_returns`, `purchase_payment_details (id ASC)` | — |
| `Retail/BatteryReturnService::createSalesReturn` | `*_sales_return` | `customers` | `orders` | `order_details (id ASC)` | `product_returns (id ASC)` | `products (id ASC)` |
| `Retail/BatteryReturnService::createPurchaseReturn` | `*_purchase_return` | `suppliers` | `purchases` | `purchase_order_details (id ASC)` | `purchase_returns (id ASC)` | `products (id ASC)` |
| `Retail/BatteryDueCollectionService::collectCustomerDue` | — | `customers` | `orders (id ASC)` | — | — | — |
| `Retail/BatteryDueCollectionService::paySupplierDue` | — | `suppliers` | `purchases (id ASC)` | — | — | — |

**Static Audit Proof (`Select-String` across `app/Services/`):** Zero occurrences of `lockForUpdate()->max(...)`, `orderByDesc('id')->lockForUpdate()`, or `lockForUpdate()->orderByDesc(...)` remain in executable code.

---

## 4. Migration Safety & Idempotency Evidence (`NEW-02`)

### 4.1 `php artisan migrate --pretend` Output (against `marsscorpdb`)

```text
INFO Running migrations.

2026_12_15_000001_create_document_sequences_table_and_unique_indexes ..
⇂ select exists (select 1 from information_schema.tables where table_schema = schema() and table_name = 'document_sequences' and table_type in ('BASE TABLE', 'SYSTEM VERSIONED')) as `exists`
⇂ create table `document_sequences` (`scope` varchar(64) not null, `last_number` bigint unsigned not null default '0', `updated_at` timestamp null, primary key (`scope`)) default character set utf8mb4 collate 'utf8mb4_unicode_ci'
⇂ select exists (select 1 from information_schema.tables where table_schema = schema() and table_name = 'orders' and table_type in ('BASE TABLE', 'SYSTEM VERSIONED')) as `exists`
⇂ select exists (select 1 from information_schema.tables where table_schema = schema() and table_name = 'battery_orders' and table_type in ('BASE TABLE', 'SYSTEM VERSIONED')) as `exists`
⇂ select exists (select 1 from information_schema.tables where table_schema = schema() and table_name = 'purchases' and table_type in ('BASE TABLE', 'SYSTEM VERSIONED')) as `exists`
⇂ select exists (select 1 from information_schema.tables where table_schema = schema() and table_name = 'battery_purchases' and table_type in ('BASE TABLE', 'SYSTEM VERSIONED')) as `exists`
```

### 4.2 Post-Migration Schema & Idempotency Verification (`marsscorp-temp-db`)

```text
document_sequences exists: YES
orders: orders_order_no_unique(order_no)
battery_orders: battery_orders_order_no_unique(order_no)
purchases: purchases_purchase_id_unique(purchase_id)
battery_purchases: battery_purchases_purchase_id_unique(purchase_id)
product_returns: NONE
battery_product_returns: NONE
purchase_returns: NONE
battery_purchase_returns: NONE
Idempotent re-run of migration->up() succeeded with 0 errors.
```

Pre-migration duplicate scan on local live dump `marsscorpdb` confirmed `0` duplicate non-null values on all 4 header document columns (`orders.order_no`, `battery_orders.order_no`, `purchases.purchase_id`, `battery_purchases.purchase_id`).

---

## 5. File Inventory (17 Files Total)

### Created (3 Files)
1. `database/migrations/2026_12_15_000001_create_document_sequences_table_and_unique_indexes.php`
2. `app/Services/Shared/DocumentSequenceService.php`
3. `tests/Feature/Financial/Batch3ConcurrencyAndMutationTest.php`

### Modified (14 Files)
4. `app/Services/Retail/RetailStockService.php`
5. `app/Services/Battery/BatteryStockService.php`
6. `app/Services/Retail/RetailReturnService.php`
7. `app/Services/Battery/BatteryReturnService.php`
8. `app/Services/Retail/RetailSalesService.php`
9. `app/Services/Battery/BatterySalesService.php`
10. `app/Services/Retail/RetailPurchaseService.php`
11. `app/Services/Battery/BatteryPurchaseService.php`
12. `app/Services/Retail/RetailDueCollectionService.php`
13. `app/Services/Battery/BatteryDueCollectionService.php`
14. `app/Livewire/Retail/Invoice/RetailInvoiceList.php`
15. `app/Livewire/Battery/Invoice/BatteryInvoiceList.php`
16. `app/Livewire/Retail/Purchase/RetailPurchaseList.php`
17. `app/Livewire/Battery/Purchase/BatteryPurchaseList.php`

*(Plus this technical report: `docs/BATCH_3_INVENTORY_CONCURRENCY_REPORT.md`.)*

---

## 6. Verification Gate Results

### 6.1 PHP Syntax Lint (`php -l`)
- **Result:** `Total lint errors: 0 (checked 17 files)` — every created and modified PHP file passed `php -l` cleanly.

### 6.2 Full Automated Test Suite (`php artisan test --testdox`)
- **Result:** **`OK (56 tests, 739 assertions)`** in `15.015s` (46 existing Batch 1 / Batch 2 / Core / Isolation / Livewire / Smoke tests + 10 new Batch 3 Retail & Battery tests).

```text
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
Batch3Concurrency And Mutation (Tests\Feature\Financial\Batch3ConcurrencyAndMutation)
 ✔ New02 document sequence service is monotonic post delete and preserves multi item returns
 ✔ New03 update full invoice per detail return integrity and detail id guards for retail and battery
 ✔ New04 purchase update preserves detail ids return qty and duplicate sku wac for retail and battery
 ✔ New05 and new22 split invoice blocks cash wipe preserves dates txids and no zombie rows
 ✔ New06 edits block overpayment and update payment status for retail and battery
 ✔ New18 settlement discount converts percent purchase to fixed for retail and battery
 ✔ New19 purchase return reverses proportional discount and crosschecks table for retail and battery
 ✔ New20 wac partial sales removed line fallback and negative stock guard for retail and battery
 ✔ New21 legacy drifted paid amount and duplicate single payment discount protection
 ✔ New22 purchase delete blocks fifo settled purchase and party change blocked with returns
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
```

---

## 7. Handoff Notes for Batch 4 & Batch 5

1. **Production Migration Rollout:** During staging/live cutover, `php artisan migrate` will safely create `document_sequences` and add the 4 header `UNIQUE` indexes idempotently (automatically logging a warning instead of failing if any unexpected live duplicate existed).
2. **Legacy Live Order Safety:** Even prior to Batch 5 data healing, legacy live Orders `#56`/`#42` (header `paid_amount` drift) and `#83`/`#100` (single-payment duplicate `discount_amount`) are now protected against data loss and discount double-subtraction during invoice edits.
3. **Ready for Architect Review:** Batch 3 is complete and verified; ready to proceed to **Batch 4** upon Architect sign-off.
