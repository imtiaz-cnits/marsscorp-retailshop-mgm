# MARSS Corp — Batch 4 POS, Print, Linux Upload Paths, N+1/DoS Caps & Git/Schema Hygiene Report

**Date:** 2026-12-15  
**Active Git Branch:** `v2-fresh-rewrite` (`main` untouched at `bc34bd0`)  
**Git Commit / Push Status:** Not committed, not pushed (per Architect scope lock)  
**Runtime Stack:** PHP 8.3.30 | Laravel 13.43.0 | Livewire 4.4.8 | PHPUnit 12.5.44 | Vite 7.3.1 | MySQL (`marsscorpdb` / `marsscorp-temp-db`)  
**Scope:** Batch 4 — Final 5 P1 Tickets (`NEW-28`, `NEW-29`, `NEW-30`, `NEW-31`, `NEW-32`)  
**Verification Gate:** **61 / 61 PHPUnit Tests Passed (839 Assertions)** | **31 / 31 PHP Files Lint-Clean (`0` errors)** | **Vite Production Build Passed (`1.54s`)**

---

## 1. Branch & Scope Discipline Verification

| Guardrail | Verification Result |
|---|---|
| Active Git branch | `v2-fresh-rewrite` |
| `main` branch safety | Untouched at `bc34bd0` |
| Git commit / push | None executed |
| Batch 1 Security & RBAC (`NEW-12..17`, `NEW-23..25`) | 100% preserved (`AuthorizesActions`, `EnsureApproved`, `#[Locked]` image paths, `NEW-16` historical COGS protection, `NEW-23` profit/cost stripping — all 7 security tests green) |
| Batch 2 Financial Reports (`NEW-07..11`, `NEW-26..27`) | 100% preserved (`RetailReportService`, `BatteryReportService`, `DateFilter`, `FinancialReconciliationService` untouched — all 8 Batch 2 tests green) |
| Batch 3 Concurrency & Mutations (`NEW-01..06`, `NEW-18..22`) | 100% preserved (canonical InnoDB lock DAG, `document_sequences`, in-place reconciliation, WAC, legacy order protection — all 10 Batch 3 tests green) |
| Disk SQL dumps (`marsscorpdb.sql`, `marsscorp-temp-db.sql`) | Preserved untouched on disk (`365,380` bytes & `318,861` bytes) and cleanly ignored by `.gitignore` |
| Batch 5–6 Scope & God-Class Refactors (`NEW-39`) | Completely untouched |

---

## 2. Ticket Resolution Matrix (5 / 5 Completed)

| Ticket | Severity | Summary of Fix | Target Files |
|---|---|---|---|
| **NEW-28** | P1 | **POS Preview ↔ Server 1-to-1 Parity & Cashier Print Authorization:** Standardized POS `subTotal()` to pure `itemsTotal()` (excluding `delivery_charge`) and percentage discount calculation strictly on `itemsTotal()` (NOT `itemsTotal + delivery_charge`) across `RetailPosTerminal`, `BatteryPosTerminal`, `RetailSalesService::createOrder()`, and `BatterySalesService::createOrder()`. Added explicit `exchange_amount` support in `createOrder()` (clamped `0 <= exchange <= (subTotal - baseDiscount + deliveryCharge)`, folded into `discount_amount` and converting `percent` → `fixed` with `discount_rate = null` when `exchange_amount > 0`) so stored `sub_total`, `discount_amount`, `paid_amount`, `due_amount`, and `FinancialReconciliationService` match POS preview 1-to-1 with zero phantom due. Extended `CheckPermission` middleware to support `|`-delimited OR permissions (`perm:pos_terminal|invoice_list`) on invoice print & latest receipt routes (`routes/retail.php`, `routes/battery.php`) while keeping invoice list pages gated to `perm:invoice_list`. | `app/Http/Middleware/CheckPermission.php`, `routes/retail.php`, `routes/battery.php`, `app/Services/Retail/RetailSalesService.php`, `app/Services/Battery/BatterySalesService.php`, `app/Livewire/Retail/Pos/RetailPosTerminal.php`, `app/Livewire/Battery/Pos/BatteryPosTerminal.php` |
| **NEW-29** | P1 | **6 Print & Blade Defects Fixed:** (1) Guarded `return_number` grouping against `NULL`/empty strings (`trim((string) $ret->return_number) !== ''`) and scoped voucher grouping by `order_id` / `purchase_id` in `RetailPrintController`, `BatteryPrintController`, `RetailReturnManagement::openSummary()`, and `BatteryReturnManagement::openSummary()`, preventing unrelated legacy returns from merging; (2) Included `$deliveryCharge` in `$netBill` (`subTotal - discountAmount + deliveryCharge - returnedAmount`) and `In Words` in `resources/views/print/marss-invoice.blade.php` and switched `{!! $tagline !!}` → `{{ $tagline }}`; (3) Fixed hardcoded Battery tagline on Retail purchase & return printouts (`All Kinds of Hardware, Doors & Building Materials Supplier`) and added dynamic `{{ $tagline ?? ... }}` to `marss-return.blade.php`; (4) Scoped `latestReceipt()` strictly to `Auth::id()` (admin/developer fallback only when they have no personal orders) and added `BatteryPrintController::latestReceipt()`; (5) Fixed `$customer->image` → `SafeImageUploadService::publicUrl($customer->img_url)` in both customer profile Blade views; (6) Fixed `{{ $u->name }}` → `{{ $u->unit_name }}` in `battery-pos-terminal.blade.php` Quick Product modal. | `app/Http/Controllers/Retail/RetailPrintController.php`, `app/Http/Controllers/Battery/BatteryPrintController.php`, `app/Livewire/Retail/Returns/RetailReturnManagement.php`, `app/Livewire/Battery/Returns/BatteryReturnManagement.php`, `resources/views/print/marss-invoice.blade.php`, `resources/views/print/marss-return.blade.php`, `resources/views/livewire/retail/customer/retail-customer-profile.blade.php`, `resources/views/livewire/battery/customer/battery-customer-profile.blade.php`, `resources/views/livewire/battery/pos/battery-pos-terminal.blade.php` |
| **NEW-30** | P1 | **Real-Byte Upload Validation, Linux `ext4` Case Fallback & Orphan Cleanup:** Upgraded `SafeImageUploadService::store()` to inspect actual file bytes via `finfo::buffer()` + `@getimagesizefromstring()` (cross-platform safe across real HTTP uploads, Livewire `TemporaryUploadedFile`, and Windows `tmpfile()` handles), rejecting disguised PHP/SVG/text files renamed to `.jpg`/`.png` and mismatched extensions. Hardened `delete()` with leading-slash normalization and `public/uploads/` boundary containment. Added `resolvePublicPath()` & `publicUrl()` with Linux `ext4` case fallback (`uploads/product-img/` ↔ `uploads/Product-img/`) and wired product image views (`retail-product-list`, `retail-stock-overview`, `retail-stock-out-report`) to `publicUrl()`. Fixed `BatteryPosTerminal::createQuickCustomer()` folder leak (`'customers'` → `'battery_customers'`), standardized supplier & battery product folders, tightened purchase attachment validation to `mimes:jpg,jpeg,png,webp,pdf`, added upload cleanup on `savePurchase()` exception, persisted `attach_document` in `PurchaseService::update()` with `DB::afterCommit()` cleanup of replaced attachments, and cleaned up deleted entity images in Customer/Supplier/User delete handlers. | `app/Services/Shared/SafeImageUploadService.php`, `app/Livewire/Battery/Pos/BatteryPosTerminal.php`, `app/Livewire/Retail/Supplier/RetailSupplierList.php`, `app/Livewire/Battery/Supplier/BatterySupplierList.php`, `app/Livewire/Retail/Purchase/RetailPurchaseList.php`, `app/Livewire/Battery/Purchase/BatteryPurchaseList.php`, `app/Services/Retail/RetailPurchaseService.php`, `app/Services/Battery/BatteryPurchaseService.php`, `app/Livewire/Retail/Customer/RetailCustomerList.php`, `app/Livewire/Battery/Customer/BatteryCustomerList.php`, `app/Livewire/Shared/Settings/UserRoleManagementPage.php`, `resources/views/livewire/retail/catalog/retail-product-list.blade.php`, `resources/views/livewire/retail/reports/retail-stock-overview.blade.php`, `resources/views/livewire/retail/reports/retail-stock-out-report.blade.php` |
| **NEW-31** | P1 | **Git Hygiene, Base MySQL Schema & Battery POS Door Stub Removal:** Updated `.gitignore` to ignore `*.sql` (with `!database/schema/*.sql`), `*.zip`, and `/public/uploads/*` (with `!/public/uploads/.gitkeep`) and added `public/uploads/.gitkeep` without touching local SQL dumps on disk. Generated structure-only `database/schema/mysql-schema.sql` (`83,038` bytes, `55` `CREATE TABLE` statements, ONLY the `62` base `migrations` rows, **0** business data rows) and verified `php artisan migrate --pretend` cleanly previews only the 6 pending V2 migrations. Removed copy-pasted Retail "Door Handedness" (`door_side` modal, properties, and methods) from `BatteryPosTerminal.php` and `battery-pos-terminal.blade.php` while preserving `database/migrations/2026_11_29_000001_add_door_side_to_battery_products_table_if_missing.php` intact. | `.gitignore`, `public/uploads/.gitkeep`, `database/schema/mysql-schema.sql`, `app/Livewire/Battery/Pos/BatteryPosTerminal.php`, `resources/views/livewire/battery/pos/battery-pos-terminal.blade.php` |
| **NEW-32** | P1 | **DoS Caps, N+1 Elimination, POS Render Cache & Strict SQL Safety:** Added global Livewire `mount`/`hydrate`/`update` hooks in `AppServiceProvider` + `PaginatesCollections` clamping `$perPage` (`[1..200]`) and `$productLimit` (`[1..200]`) across all components. Capped `RetailBarcodePrint` & `BatteryBarcodePrint` `seqCount` and sequential start/end spans to `<= 1000` (and added column projection to `BatteryBarcodePrint::render()`). Replaced unbounded `pluck('id')`/`whereIn` in `RetailPurchaseList` & `BatteryPurchaseList` aggregates with `setEagerLoads([])` + SQL subquery (`whereIn('purchase_id', ...->select('id'))`) + `NULLIF(TRIM(...), '')` casts. Eliminated N+1 per-item return queries in `RetailInvoiceList::openReturn()` & `BatteryInvoiceList::openReturn()` via single-query `GROUP BY`. Replaced correlated `withSum('orders', 'due_amount')` on every POS render with a 15-second cached single `GROUP BY` due map plus a fresh authoritative query for `$selectedCustomer`. Cached `NotificationBell` low-stock count for 30s with safe `NULLIF(TRIM(quantity), '')` casts. Hardened `RetailStockService::summaryMetrics()` & `BatteryStockService::summaryMetrics()` with `NULLIF(TRIM(col), '')` casts and positive-only `CASE WHEN qty > 0 THEN qty ELSE 0 END` for `total_units` & stock valuations (protecting against legacy negative stock and empty strings in MySQL 8 strict mode). | `app/Providers/AppServiceProvider.php`, `app/Livewire/Concerns/PaginatesCollections.php`, `app/Livewire/Retail/Catalog/RetailBarcodePrint.php`, `app/Livewire/Battery/Catalog/BatteryBarcodePrint.php`, `app/Livewire/Retail/Purchase/RetailPurchaseList.php`, `app/Livewire/Battery/Purchase/BatteryPurchaseList.php`, `app/Livewire/Retail/Invoice/RetailInvoiceList.php`, `app/Livewire/Battery/Invoice/BatteryInvoiceList.php`, `app/Livewire/Retail/Pos/RetailPosTerminal.php`, `app/Livewire/Battery/Pos/BatteryPosTerminal.php`, `app/Livewire/Shared/Layout/NotificationBell.php`, `app/Services/Retail/RetailStockService.php`, `app/Services/Battery/BatteryStockService.php` |

---

## 3. Upload Folder Standardization & Linux `ext4` Case-Sensitivity Safety (`NEW-30`)

| Entity / Caller | Standardized Folder (`public/uploads/{folder}`) | Notes |
|---|---|---|
| Retail Products | `product-img` (lowercase) | `SafeImageUploadService::resolvePublicPath()` / `publicUrl()` automatically falls back to legacy `uploads/Product-img/...` on case-sensitive Linux `ext4` filesystems (and vice versa) so existing production product photos never 404 without destructive renaming. |
| Battery Products (`BatteryProductList`, `BatteryPurchaseList`, `BatteryPosTerminal`) | `battery-products` | Fixed inconsistency where `BatteryPurchaseList` wrote to `battery_products` while other Battery callers wrote to `battery-products`. |
| Retail Customers | `customers` | Cleaned up on delete via `SafeImageUploadService::delete()`. |
| Battery Customers (`BatteryCustomerList`, `BatteryPosTerminal`) | `battery_customers` | Fixed cross-module leak where `BatteryPosTerminal::createQuickCustomer()` wrote into Retail `customers/`. |
| Retail Suppliers (`RetailSupplierList`, `RetailPurchaseList`) | `suppliers` | Standardized from legacy `'supplier-img'`. |
| Battery Suppliers (`BatterySupplierList`, `BatteryPurchaseList`) | `battery_suppliers` | Standardized from legacy `'battery-supplier-img'`. |
| Purchase Attachments (`RetailPurchaseList`, `BatteryPurchaseList`) | `purchase-docs` / `battery-purchase-docs` | Validated with `mimes:jpg,jpeg,png,webp,pdf` + real byte `finfo` verification; persisted on `update()`; replaced attachments deleted inside `DB::afterCommit()`; new uploads deleted immediately on transaction exception. |
| Users (`UserRoleManagementPage`) | `users` | Cleaned up on delete via `SafeImageUploadService::delete()`. |

---

## 4. Git Hygiene & Base Schema Dump Verification (`NEW-31`)

### 4.1 `.gitignore` & Disk Safety Proof

```text
=== BRANCH ===
v2-fresh-rewrite
=== MAIN HEAD ===
bc34bd0
=== GIT CHECK-IGNORE ===
.gitignore:31:*.sql	marsscorpdb.sql
.gitignore:31:*.sql	marsscorp-temp-db.sql
.gitignore:33:*.zip	project.zip
bootstrap/cache/.gitignore:1:*	bootstrap/cache/packages.php
bootstrap/cache/.gitignore:1:*	bootstrap/cache/services.php
.gitignore:34:/public/uploads/*	public/uploads/product-img/test.jpg
.gitignore:32:!database/schema/*.sql	database/schema/mysql-schema.sql
=== DISK SQL FILES ===
marsscorp-temp-db.sql  318861 bytes (untouched)
marsscorpdb.sql        365380 bytes (untouched)
Tracked SQL files in Git index: 0
Tracked bootstrap/cache/*.php in Git index: 0
```

> **Cutover Note for Batch 6:** Git `HEAD` (`bc34bd0`) historically tracked `147` legacy image files under `public/uploads/`. Adding `/public/uploads/*` to `.gitignore` prevents any *new* runtime uploads from entering Git. Before committing `v2-fresh-rewrite` in Batch 6, the team may optionally run `git rm -r --cached public/uploads/` (keeping local files intact and preserving `public/uploads/.gitkeep`) and must ensure the live `public/uploads/` directory is preserved/symlinked on `marss.codenextit.com.bd`.

### 4.2 `database/schema/mysql-schema.sql` Integrity & `migrate --pretend`

```text
Schema file bytes: 83038
Total CREATE TABLE statements: 55
Total INSERT lines: 62
  -> migrations: 62  (ZERO business/customer/order/product/user data rows)
```

Verbatim `php artisan migrate --pretend` output against `marsscorpdb` (with `DEVELOPER_INITIAL_PASSWORD` set):

```text
 INFO Running migrations. 

 2026_11_19_000001_create_user_activity_logs_table_if_missing .. (CREATE TABLE user_activity_logs + 3 indexes)
 2026_11_19_000002_create_investor_tables_if_missing .. (CREATE TABLE investor_infos + invests + FKs)
 2026_11_21_000001_add_remember_token_to_users_table_if_missing .. (schema check only)
 2026_11_21_000002_create_hidden_developer_user .. (schema check only)
 2026_11_29_000001_add_door_side_to_battery_products_table_if_missing .. (schema check only)
 2026_12_15_000001_create_document_sequences_table_and_unique_indexes .. (CREATE TABLE document_sequences + 4 table checks)
```

---

## 5. Complete File Inventory (42 Code/Config/Schema Files + Report)

### Created (3 Files)
1. `database/schema/mysql-schema.sql`
2. `public/uploads/.gitkeep`
3. `tests/Feature/Livewire/Batch4DeploymentAndUxTest.php`

### Modified (39 Files)
4. `.gitignore`
5. `app/Http/Middleware/CheckPermission.php`
6. `app/Http/Controllers/Retail/RetailPrintController.php`
7. `app/Http/Controllers/Battery/BatteryPrintController.php`
8. `app/Providers/AppServiceProvider.php`
9. `app/Livewire/Concerns/PaginatesCollections.php`
10. `app/Livewire/Shared/Layout/NotificationBell.php`
11. `app/Livewire/Shared/Settings/UserRoleManagementPage.php`
12. `app/Livewire/Retail/Pos/RetailPosTerminal.php`
13. `app/Livewire/Battery/Pos/BatteryPosTerminal.php`
14. `app/Livewire/Retail/Invoice/RetailInvoiceList.php`
15. `app/Livewire/Battery/Invoice/BatteryInvoiceList.php`
16. `app/Livewire/Retail/Purchase/RetailPurchaseList.php`
17. `app/Livewire/Battery/Purchase/BatteryPurchaseList.php`
18. `app/Livewire/Retail/Returns/RetailReturnManagement.php`
19. `app/Livewire/Battery/Returns/BatteryReturnManagement.php`
20. `app/Livewire/Retail/Catalog/RetailBarcodePrint.php`
21. `app/Livewire/Battery/Catalog/BatteryBarcodePrint.php`
22. `app/Livewire/Retail/Customer/RetailCustomerList.php`
23. `app/Livewire/Battery/Customer/BatteryCustomerList.php`
24. `app/Livewire/Retail/Supplier/RetailSupplierList.php`
25. `app/Livewire/Battery/Supplier/BatterySupplierList.php`
26. `app/Services/Shared/SafeImageUploadService.php`
27. `app/Services/Retail/RetailSalesService.php`
28. `app/Services/Battery/BatterySalesService.php`
29. `app/Services/Retail/RetailPurchaseService.php`
30. `app/Services/Battery/BatteryPurchaseService.php`
31. `app/Services/Retail/RetailStockService.php`
32. `app/Services/Battery/BatteryStockService.php`
33. `routes/retail.php`
34. `routes/battery.php`
35. `resources/views/print/marss-invoice.blade.php`
36. `resources/views/print/marss-return.blade.php`
37. `resources/views/livewire/retail/customer/retail-customer-profile.blade.php`
38. `resources/views/livewire/battery/customer/battery-customer-profile.blade.php`
39. `resources/views/livewire/battery/pos/battery-pos-terminal.blade.php`
40. `resources/views/livewire/retail/catalog/retail-product-list.blade.php`
41. `resources/views/livewire/retail/reports/retail-stock-overview.blade.php`
42. `resources/views/livewire/retail/reports/retail-stock-out-report.blade.php`

*(3 created + 39 modified = 42 touched files total; `docs/BATCH_4_DEPLOYMENT_AND_UX_REPORT.md` brings documentation inventory to 43.)*

---

## 6. Verification Gate Evidence

### 6.1 PHP Syntax Lint (`php -l`)
- **Result:** **31 / 31 modified & created PHP files passed `php -l` with `0` syntax errors** (including final re-lint of `app/Services/Shared/SafeImageUploadService.php`).

### 6.2 Vite Production Asset Build (`npm run build`)
- **Result:** **PASSED** (`vite build` transformed 293 modules cleanly in `1.54s`, 0 warnings/errors).

### 6.3 Full PHPUnit Suite (`php artisan test --testdox`)

```text
PHPUnit 12.5.44 by Sebastian Bergmann and contributors.
Runtime: PHP 8.3.30
Time: 00:19.195, Memory: 82.00 MB

Batch4Deployment And Ux (Tests\Feature\Livewire\Batch4DeploymentAndUx)
 ✔ New28 pos percent discount delivery and exchange match and pos cashier can print
 ✔ New29 print controllers return isolation delivery tagline receipt scope and views
 ✔ New30 upload mime validation linux case fallback battery folder and purchase attachment
 ✔ New31 gitignore base schema and battery pos door stub removed
 ✔ New32 dos pagination barcode caps and summary metrics negative and empty string safety

OK (61 tests, 839 assertions)
```

All prior suites remain 100% green:
- `AllModulesRender`: 1/1
- `AuthenticationAndRbac`: 7/7
- `Batch2FinancialAccuracy`: 8/8
- `Batch3ConcurrencyAndMutation`: 10/10
- `Batch4DeploymentAndUx`: 5/5 *(NEW)*
- `BatteryFinancial`: 6/6
- `CrossModuleIsolation`: 1/1
- `Example` (Feature & Unit): 2/2
- `LivewireEndToEndWorkflows`: 4/4
- `MoneyAndPermissions`: 3/3
- `RetailFinancial`: 7/7
- `SecurityHardening`: 7/7

---

## 7. Next-Phase Handoff Notes (Batch 5 & Batch 6)

With Batch 4 complete, **all 17 P0 (Critical) and all 15 P1 (High) audit tickets (`NEW-01` through `NEW-32`) are now resolved and covered by automated regression tests**.

Ready for Architect review and **Batch 5** authorization:
1. Build idempotent live-DB data healing Artisan command (with mandatory `--dry-run` mode) targeting the legacy live anomalies documented in `AGENT_FORENSIC_AUDIT_V1_VS_V2.md` (orphan `battery_purchase_payment_details`, drifted `orders.paid_amount` on `#40`/`#42`/`#56`, duplicate single-payment discounts on `#83`/`#100`, `DD-MM-YYYY` sales returns, and negative stock anomalies `#779`/`#802`).
2. Proceed to **Batch 6** final re-audit, clean Git commit/push on `v2-fresh-rewrite`, and staged Linux aaPanel cutover to `marss.codenextit.com.bd` (remembering `DEVELOPER_INITIAL_PASSWORD` in `.env`, PHP 8.3 selection, and preserving `public/uploads/`).
