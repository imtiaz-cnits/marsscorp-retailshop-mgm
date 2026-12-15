# MARSS Corp — Batch 5 Legacy Data Healing & Forensic Reconciliation Report

**Date:** 2026-12-15  
**Active Git Branch:** `v2-fresh-rewrite` (`main` untouched at `bc34bd0`)  
**Git Commit / Push Status:** Not committed, not pushed (per Architect scope lock)  
**Local `marsscorpdb` Safety:** **100% READ-ONLY** (`--dry-run` only; zero write queries executed against `marsscorpdb`)  
**Runtime Stack:** PHP 8.3.30 | Laravel 13.43.0 | Livewire 4.4.8 | PHPUnit 12.5.44 | MySQL (`marsscorpdb` dry-run / `marsscorp-temp-db` PHPUnit `DatabaseTransactions`)  
**Verification Gate:** **64 / 64 PHPUnit Tests Passed (898 Assertions)** | **10 / 10 PHP Files Lint-Clean (`0` errors)**

---

## 1. Branch, Scope & Safety Discipline Verification

| Guardrail | Verification Result |
|---|---|
| Active Git branch | `v2-fresh-rewrite` |
| `main` branch safety | Untouched at `bc34bd0` |
| Git commit / push | None executed |
| Local `marsscorpdb` mutation check | **ZERO mutations** (`battery_purchase_payment_details` count = `1`, `product_returns` `#10`–`#13` still `DD-MM-YYYY`, `order_payment_details` `#158`/`#171` still `195.00`/`30.00`, `purchases` `#34` still `due=193635` / `payable=65808`) |
| `--apply` & idempotency testing | Executed exclusively inside PHPUnit `DatabaseTransactions` on `marsscorp-temp-db` (automatically rolled back) |
| Batch 1–4 regression check | All 61 prior tests + 3 new Batch 5 tests = **64 / 64 PASSED** |

---

## 2. Artisan Command Architecture (`marss:heal-legacy-data`)

**File:** `app/Console/Commands/HealLegacyLiveData.php`  
**Signature:**
```bash
php artisan marss:heal-legacy-data [--apply] [--json=/path/to/report.json]
```

### Design Guarantees
1. **Default Read-Only Dry-Run:** Without `--apply`, the command executes strictly `SELECT` queries and prints Bucket A planned repairs, Bucket B forensic tables, and pre-flight `FinancialReconciliationService` summaries.
2. **Atomic Transactional Write + Re-Verification Under Lock (`--apply`):** All Bucket A repairs run inside a single `DB::transaction()` using `lockForUpdate()`, re-validating every precondition inside the lock before mutating.
3. **Structured Audit Trail:** `--apply` logs the exact pre-change row snapshots and mutation summary via `Log::info('marss:heal-legacy-data', ...)` AND persists an audit row (`action = 'Data Heal'`, `module = 'System / Legacy Migration'`) into `user_activity_logs` when `Schema::hasTable('user_activity_logs')` and mutations > `0`.
4. **100% Idempotent:** Running `--apply` a second time detects `0` planned repairs and performs `0` writes.
5. **Two-Bucket Accounting Boundary:**
   - **Bucket A (Deterministic Auto-Heal under `--apply`):**
     - **A1:** Orphan `purchase_payment_details` / `battery_purchase_payment_details` rows where parent purchase is missing **AND** both `paid_amount == 0.00` and `discount_amount == 0.00` (any non-zero orphan is routed to Bucket B and never auto-deleted).
     - **A2:** Non-ISO date strings across `product_returns.date`, `battery_product_returns.date`, `purchase_returns.date`, `battery_purchase_returns.date`, `expenses.date`, `battery_expenses.date` parsed strictly via `DateFilter::parseDateString()` → `YYYY-MM-DD` (unparseable strings routed to Bucket B).
     - **A3:** Duplicate single-payment invoice discounts on `orders` / `battery_orders` ONLY when `payments.count() === 1`, `payment.discount_amount == order.discount_amount > 0`, AND both `due_amount == singleDiscountExpectedDue` and `paid_amount + due_amount == singleDiscountNet` within `0.01` (protects legitimate settlement discounts from accidental zeroing) → clears `order_payment_details.discount_amount = '0.00'`.
     - **A4:** `purchases.purchase_payable_amount` / `battery_purchases.purchase_payable_amount` sync ONLY when `purchase_payable_amount != due_amount` AND `lines_sum == grand_subtotal`, `paid_header == payments_sum`, and `due_amount == max(0, grand_subtotal - discount + delivery - payments_sum - returns)` all strictly reconcile within `0.01` → syncs `purchase_payable_amount = due_amount` (non-reconciling purchases go to Bucket B).
   - **Bucket B (Report-Only — NEVER Auto-Mutated):**
     - **B1:** Orphan `order_details` / `battery_order_details` (missing product or order).
     - **B2:** Drifted order headers (`paid_amount`, `return_adjustment_amount`, `due_amount`, `sub_total`, or `return_quantity` mismatches) with complete line-by-line payment & return tables.
     - **B3:** Negative-stock products (`quantity < 0`).
     - **B4:** Non-reconciling purchases, non-zero orphan payments, and unparseable date strings.
     - **B5:** Full Retail & Battery `FinancialReconciliationService::reconcile()` summary (BEFORE/AFTER) + computed roll-forward cash balance as of today (`openingBalanceForDate(today)` & `dailyLedger(today, today)['closing_balance']`).

---

## 3. Null-Product Safety Hardening (Orphan `order_details`)

Auditing all print, Livewire, and transactional paths for the 7 live invoices containing 10 orphan `order_details` rows (`product_id` deleted in V1) uncovered **2 confirmed runtime `TypeError` crash vectors** plus generic fallback labels:

| Area / File | Issue Found | Hardening Applied |
|---|---|---|
| `RetailSalesService::updateFullInvoice()` & `BatterySalesService::updateFullInvoice()` | **Confirmed `TypeError` crash:** Removing an orphan `order_detail` line during invoice edit caused `$stockDelta > 0` to call `$this->stockService->restore($products->get($pid), ...)` with `null`! Resizing threw a generic error. | Preserves unchanged historical orphan lines (`matchedDetail !== null && qty === oldQty`, preserving historical COGS without dereferencing `$product`), and throws a clear `\InvalidArgumentException` before any stock mutation if an edit attempts to add, resize, or remove a deleted product line. |
| `RetailReturnService::createSalesReturn()` & `BatteryReturnService::createSalesReturn()` | **Confirmed `TypeError` crash:** Submitting a sales return on an orphan `order_detail` called `$this->stockService->restore(null, $returnQty)`. | Guards `! $products->has((int) $detail->product_id)` upfront and throws a clear `\InvalidArgumentException` before writing any return row or mutating stock. |
| `RetailPrintController` & `BatteryPrintController` | Fallback showed generic `'Product'` / `'Battery Product'` without indicating missing catalog ID. | Updated all invoice, purchase, sales return, and purchase return print fallbacks to `"Deleted Product (#ID)"` / `"Deleted Battery Product (#ID)"`. |
| `RetailInvoiceList`, `BatteryInvoiceList`, `retail-invoice-list.blade.php`, `battery-invoice-list.blade.php` | Quick View modal showed raw `#ID`; return/edit modals showed generic `"Product #ID"`. | Standardized all Quick View, Return, and Edit modals to `"Deleted Product (#ID)"` / `"Deleted Battery Product (#ID)"` with 100% null-safe operators. |
| `resources/views/print/marss-invoice.blade.php` | Verified null-safe (consumes controller-prepared `$lines` arrays and guards `!empty($line['door_side'])`). | Confirmed HTTP `200` render via automated test. |

---

## 4. Full Read-Only `--dry-run` Forensic Output on Local `marsscorpdb`

Command executed (STRICTLY READ-ONLY, NO `--apply`):
```text
php artisan marss:heal-legacy-data --no-ansi
```

```text
 INFO MARSS Corp Legacy Data Healing & Forensic Reconciliation [DRY-RUN (READ-ONLY)]. 

Database : marsscorpdb | Business Date : 2026-12-15 | Timezone : Asia/Dhaka

=== BUCKET A — DETERMINISTIC SAFE AUTO-HEAL (PLANNED (DRY-RUN)) ===
A1. Zero-Value Orphan Purchase Payment Rows:
+---------+----------------------------------+----+---------------------+------+----------+--------+------------+
| Module  | Table                            | ID | Missing Purchase ID | Paid | Discount | Method | Date       |
+---------+----------------------------------+----+---------------------+------+----------+--------+------------+
| battery | battery_purchase_payment_details | 1  | 1                   | 0.00 | 0.00     | Cash   | 2026-10-06 |
+---------+----------------------------------+----+---------------------+------+----------+--------+------------+
A2. Non-ISO Date Normalization (YYYY-MM-DD):
+--------+-----------------+--------+------------+-----------------+
| Module | Table           | Row ID | Old Date   | Normalized Date |
+--------+-----------------+--------+------------+-----------------+
| retail | product_returns | 10     | 06-10-2026 | 2026-10-06      |
| retail | product_returns | 11     | 24-10-2026 | 2026-10-24      |
| retail | product_returns | 12     | 30-09-2026 | 2026-09-30      |
| retail | product_returns | 13     | 18-11-2026 | 2026-11-18      |
+--------+-----------------+--------+------------+-----------------+
A3. Duplicate Single-Payment Invoice Discounts (set payment.discount_amount = 0.00):
+--------+----------+-------------+------------+------------+-----------------------+----------+----------------+
| Module | Order ID | Order No    | Payment ID | Order Disc | Pay Disc (Old -> New) | Paid     | Due (Verified) |
+--------+----------+-------------+------------+------------+-----------------------+----------+----------------+
| retail | 83       | #InvID00081 | 171        | 30.00      | 30.00 -> 0.00         | 1300.00  | 0.00           |
| retail | 100      | #InvID00098 | 158        | 195.00     | 195.00 -> 0.00        | 27300.00 | 0.00           |
+--------+----------+-------------+------------+------------+-----------------------+----------+----------------+
A4. Verified Purchase purchase_payable_amount Sync (= due_amount):
+--------+----+-------------+------------------+-----------+---------+----------+---------+-----------------------+
| Module | ID | Purchase No | Supplier         | Grand     | Disc    | Paid     | Returns | Payable (Old -> New)  |
+--------+----+-------------+------------------+-----------+---------+----------+---------+-----------------------+
| retail | 7  | #PurID00002 | Nur Nobi         | 15629.40  | 0.00    | 15629.00 | 0.00    | 0.00 -> 0.40          |
| retail | 17 | #PurID00017 | Md.Saidul Vai ZM | 48489.52  | 0.00    | 48489.52 | 0.00    | 208822.00 -> 0.00     |
| retail | 18 | #PurID00018 | Md.Saidul Vai ZM | 55604.28  | 0.00    | 55604.28 | 0.00    | 208822.00 -> 0.00     |
| retail | 21 | #PurID00021 | Rizvi            | 22800.00  | 0.00    | 22680.00 | 0.00    | 0.00 -> 120.00        |
| retail | 25 | #PurID00025 | Md.Saidul Vai ZM | 102900.00 | 9878.40 | 93021.60 | 0.00    | 208822.00 -> 0.00     |
| retail | 34 | #PurID00026 | Md.Chishty       | 202827.00 | 0.00    | 9192.00  | 0.00    | 65808.00 -> 193635.00 |
| retail | 53 | #PurID00053 | Md.Chishty       | 94578.78  | 0.00    | 0.00     | 0.00    | 0.00 -> 94578.78      |
| retail | 54 | #PurID00054 | Md.Saidul Vai ZM | 35756.42  | 0.00    | 0.00     | 0.00    | 0.00 -> 35756.42      |
+--------+----+-------------+------------------+-----------+---------+----------+---------+-----------------------+

=== BUCKET B — REPORT-ONLY MANUAL REVIEW (NEVER AUTO-MUTATED) ===
B1. Orphan Order Details (missing product or order — preserved for historical sales integrity):
+--------+----------+-------------+------------+-----------+-----------------+-----+------------+------------+
| Module | Order ID | Order No    | Date       | Detail ID | Missing Prod ID | Qty | Sell Price | Line Total |
+--------+----------+-------------+------------+-----------+-----------------+-----+------------+------------+
| retail | 22       | #InvID00020 | 2026-09-12 | 28        | 359             | 4   | 4650.00    | 18600.00   |
| retail | 22       | #InvID00020 | 2026-09-12 | 29        | 361             | 2   | 1265.00    | 2530.00    |
| retail | 24       | #InvID00022 | 2026-09-12 | 31        | 362             | 1   | 3000.00    | 3000.00    |
| retail | 27       | #InvID00025 | 2026-09-14 | 35        | 566             | 1   | 7945.00    | 7945.00    |
| retail | 27       | #InvID00025 | 2026-09-14 | 36        | 359             | 2   | 5430.00    | 10860.00   |
| retail | 30       | #InvID00028 | 2026-09-19 | 77        | 363             | 1   | 7750.00    | 7750.00    |
| retail | 30       | #InvID00028 | 2026-09-19 | 78        | 358             | 1   | 7250.00    | 7250.00    |
| retail | 32       | #InvID00030 | 2026-09-20 | 80        | 361             | 4   | 1550.00    | 6200.00    |
| retail | 33       | #InvID00031 | 2026-09-22 | 81        | 362             | 1   | 3600.00    | 3600.00    |
| retail | 34       | #InvID00032 | 2026-09-20 | 82        | 359             | 2   | 5300.00    | 10600.00   |
+--------+----------+-------------+------------+-----------+-----------------+-----+------------+------------+
B2. Drifted Order Headers (Forensic Payment & Return Breakdown):
 [retail] Order #40 (#InvID00038) — Ridoy Hossian — Date: 2026-09-24
 Reasons  : orders.paid_amount(39063.95) != SUM(payments.paid_amount)(40000.00) | orders.return_adjustment_amount(3840.31) != SUM(product_returns.due_amount)(1982.70) | orders.due_amount(0.00) != expected_due_from_header_paid(1036.05)
 Header   : sub_total=43840.31 (lines=43840.31), disc=0.00, deliv=100.00, ret_adj=3840.31, paid=39063.95, due=0.00
 Computed : payments_sum=40000.00, pay_disc_sum=0.00, returns_amt=8302.00, returns_due=1982.70, exp_due(hdr_paid)=1036.05, exp_due(pay_sum)=100.00
+--------+----------+----------+--------+--------------+------------+--------------+
| Pay ID | Paid     | Discount | Method | Status       | Date       | Trx ID       |
+--------+----------+----------+--------+--------------+------------+--------------+
| 43     | 15000.00 | 0.00     | cash   | Due          | 2026-09-24 |              |
| 115    | 25000.00 | 0.00     | cash   | Partial Paid | 2026-10-07 | Cash in hand |
+--------+----------+----------+--------+--------------+------------+--------------+
+--------+-----------+-----------+---------+-----+------------+---------+----------+---------+------------+
| Ret ID | Ret No    | Detail ID | Prod ID | Qty | Unit Price | Amount  | Discount | Due Adj | Date       |
+--------+-----------+-----------+---------+-----+------------+---------+----------+---------+------------+
| 2      | #RET00001 | 104       | 498     | 20  | 78.00      | 1560.00 | 0.00     | 501.95  | 2026-10-14 |
| 3      | #RET00001 | 105       | 687     | 10  | 93.00      | 930.00  | 0.00     | 250.98  | 2026-10-14 |
| 4      | #RET00001 | 106       | 506     | 10  | 56.00      | 560.00  | 0.00     | 250.98  | 2026-10-14 |
| 5      | #RET00001 | 107       | 504     | 20  | 59.00      | 1180.00 | 0.00     | 501.95  | 2026-10-14 |
| 6      | #RET00001 | 108       | 502     | 11  | 92.00      | 1012.00 | 0.00     | 276.07  | 2026-10-14 |
| 7      | #RET00001 | 112       | 516     | 6   | 450.00     | 2700.00 | 0.00     | 150.59  | 2026-10-14 |
| 8      | #RET00001 | 113       | 682     | 2   | 180.00     | 360.00  | 0.00     | 50.20   | 2026-10-14 |
+--------+-----------+-----------+---------+-----+------------+---------+----------+---------+------------+
 [retail] Order #42 (#InvID00040) — Runa Tradres — Date: 2026-09-27
 Reasons  : orders.paid_amount(45600.00) != SUM(payments.paid_amount)(51300.00) | details.return_quantity_sum(0) != product_returns.quantity_sum(1)
 Header   : sub_total=45600.00 (lines=45600.00), disc=0.00, deliv=0.00, ret_adj=0.00, paid=45600.00, due=0.00
 Computed : payments_sum=51300.00, pay_disc_sum=0.00, returns_amt=5700.00, returns_due=0.00, exp_due(hdr_paid)=0.00, exp_due(pay_sum)=0.00
+--------+----------+----------+--------+--------+------------+--------------+
| Pay ID | Paid     | Discount | Method | Status | Date       | Trx ID       |
+--------+----------+----------+--------+--------+------------+--------------+
| 45     | 0.00     | 0.00     | cash   | Due    | 2026-09-27 |              |
| 90     | 51300.00 | 0.00     | Cash   | Paid   | 2026-09-27 | Cash in hand |
+--------+----------+----------+--------+--------+------------+--------------+
+--------+--------+-----------+---------+-----+------------+---------+----------+---------+------------+
| Ret ID | Ret No | Detail ID | Prod ID | Qty | Unit Price | Amount  | Discount | Due Adj | Date       |
+--------+--------+-----------+---------+-----+------------+---------+----------+---------+------------+
| 1      |        | NULL      | 662     | 1   | 0.00       | 5700.00 | 0.00     | 0.00    | 2026-09-28 |
+--------+--------+-----------+---------+-----+------------+---------+----------+---------+------------+
 [retail] Order #56 (#InvID00054) — Sobuj Vai — Date: 2026-10-01
 Reasons  : orders.paid_amount(1480.00) != SUM(payments.paid_amount)(1740.00) | details.return_quantity_sum(0) != product_returns.quantity_sum(1)
 Header   : sub_total=1480.00 (lines=1480.00), disc=0.00, deliv=0.00, ret_adj=0.00, paid=1480.00, due=0.00
 Computed : payments_sum=1740.00, pay_disc_sum=0.00, returns_amt=260.00, returns_due=0.00, exp_due(hdr_paid)=0.00, exp_due(pay_sum)=0.00
+--------+---------+----------+--------+--------+------------+--------+
| Pay ID | Paid    | Discount | Method | Status | Date       | Trx ID |
+--------+---------+----------+--------+--------+------------+--------+
| 106    | 1740.00 | 0.00     | cash   | Paid   | 2026-10-01 |        |
+--------+---------+----------+--------+--------+------------+--------+
+--------+--------+-----------+---------+-----+------------+--------+----------+---------+------------+
| Ret ID | Ret No | Detail ID | Prod ID | Qty | Unit Price | Amount | Discount | Due Adj | Date       |
+--------+--------+-----------+---------+-----+------------+--------+----------+---------+------------+
| 10     |        | NULL      | 538     | 1   | 0.00       | 260.00 | 0.00     | 0.00    | 06-10-2026 |
+--------+--------+-----------+---------+-----+------------+--------+----------+---------+------------+
B3. Negative-Stock Products (requires physical inventory recount):
+--------+------------+----------------+-------------+------------+------------+
| Module | Product ID | Product Name   | Current Qty | Cost Price | Sell Price |
+--------+------------+----------------+-------------+------------+------------+
| retail | 779        | SWD- Lacquared | -1          | 12988.26   | 0.00       |
| retail | 802        | China Ban(R)   | -1          | 0.00       | 0.00       |
+--------+------------+----------------+-------------+------------+------------+

=== RECONCILIATION SUMMARY & TODAY ROLL-FORWARD CASH BALANCE ===
+---------+--------------+-----------+------------+------------------+-----------------+----------------------+----------------------+
| Module  | Purchases OK | Orders OK | Orphans    | Stock            | Ledger Check    | Opening (2026-12-15) | Closing (2026-12-15) |
+---------+--------------+-----------+------------+------------------+-----------------+----------------------+----------------------+
| RETAIL  | 31/39        | 152/155   | OD:10 PP:0 | Neg:2 Units:2091 | BALANCED / CONT | 318195.85            | 318195.85            |
| BATTERY | 0/0          | 0/0       | OD:0 PP:1  | Neg:0 Units:0    | BALANCED / CONT | 0.00                 | 0.00                 |
+---------+--------------+-----------+------------+------------------+-----------------+----------------------+----------------------+

 WARN DRY-RUN COMPLETE: 15 deterministic Bucket A repair(s) identified; ZERO database rows were modified. Re-run with --apply when authorized.
```

---

## 5. Architect Decision Brief on Live `marsscorpdb` Findings

### 5.1 Purchase `#34` (`#PurID00026`) & All 8 Mismatched Purchases — 100% Deterministic (Bucket A4)
- **Finding:** ALL **8** purchases (`#7`, `#17`, `#18`, `#21`, `#25`, `#34`, `#53`, `#54`) have **exact mathematical reconciliation** on `due_amount`:
  - Specifically for **Purchase `#34` (`#PurID00026`, Md.Chishty)**: `grand_subtotal = 202,827.00` (exact match to `lines_sum`), `discount = 0.00`, `delivery = 0.00`, `returns = 0.00`, `payments_sum = 9,192.00` → exact `due_amount = 193,635.00`. Legacy V1 had written the supplier's prior cumulative balance (`65,808.00`, just as `#17`/`#18`/`#25` wrote `208,822.00` for `Md.Saidul Vai ZM`) into `purchases.purchase_payable_amount`.
- **Impact under `--apply`:** Syncing all 8 rows brings Retail Purchase Reconciliation from **`31/39` → `39/39` (100%)** with zero change to any supplier payable total (V2 computes payables from `purchases.due_amount`).

### 5.2 Bucket B2 — Forensic Root Cause of Orders `#40`, `#42`, `#56` (Owner Confirmation Required)
1. **Order `#42` (`#InvID00040`, Runa Tradres):** Paid `৳51,300.00` on `2026-09-27` (`Pay #90`). On `2026-09-28`, returned 1 unit worth `৳5,700.00` (`Ret #1`). Legacy V1 directly reduced `orders.sub_total` and `orders.paid_amount` by `৳5,700.00` (`51,300 -> 45,600`) without adjusting `order_payment_details` (`51,300`) or `order_details.return_quantity`.
2. **Order `#56` (`#InvID00054`, Sobuj Vai):** Paid `৳1,740.00` on `2026-10-01` (`Pay #106`). On `06-10-2026`, returned 1 unit worth `৳260.00` (`Ret #10`). Exact same legacy V1 pattern (`1,740 - 260 = 1,480`).
3. **Order `#40` (`#InvID00038`, Ridoy Hossian):** `sub_total = 43,840.31`, `delivery = 100.00`, total payments = `15,000 + 25,000 = 40,000.00`. On `2026-10-14`, `#RET00001` returned 7 lines totaling `৳8,302.00` (raw DB `product_returns.due_amount` floats sum to `1,982.7037... -> ৳1,982.70`). Legacy V1 stamped `orders.return_adjustment_amount = 3,840.31` (clearing `due_amount = 0.00`) AND lowered `orders.paid_amount` from `40,000.00` to `39,063.95` (`-৳936.05`).
- **Recommendation:** Do NOT auto-overwrite `#40`, `#42`, `#56`. Keep them read-only unless the shop owner explicitly confirms whether physical cash refunds (`৳5,700`, `৳260`, `৳936.05`) were paid out vs credited. V2's Batch 3 (`NEW-21`) safeguards already prevent corrupting these orders if opened in the UI.

### 5.3 Bucket B1 & B3
- **10 Orphan `order_details` (7 invoices `#InvID00020`–`#InvID00032`, total historical sales value `৳78,185.00`):** Preserved intact; now 100% crash-proof across Quick View, Print, Return, and Edit modals.
- **2 Negative-Stock Products (`#779 SWD- Lacquared = -1`, `#802 China Ban(R) = -1`):** Flagged for physical warehouse recount prior to or right after cutover.
- **Computed Roll-Forward Cash Balance as of `2026-12-15`:** Retail **`৳318,195.85`** (Ledger & Daily Receipt/Payment `BALANCED / CONT`), Battery **`৳0.00`** (`BALANCED / CONT`).

---

## 6. File Inventory (12 Code/View/Test Files + Report)

### Created (2 Files)
1. `app/Console/Commands/HealLegacyLiveData.php`
2. `tests/Feature/Console/HealLegacyLiveDataCommandTest.php`

### Modified (10 Files — Null-Product Safety Hardening Only)
3. `app/Http/Controllers/Retail/RetailPrintController.php`
4. `app/Http/Controllers/Battery/BatteryPrintController.php`
5. `app/Livewire/Retail/Invoice/RetailInvoiceList.php`
6. `app/Livewire/Battery/Invoice/BatteryInvoiceList.php`
7. `resources/views/livewire/retail/invoice/retail-invoice-list.blade.php`
8. `resources/views/livewire/battery/invoice/battery-invoice-list.blade.php`
9. `app/Services/Retail/RetailSalesService.php`
10. `app/Services/Battery/BatterySalesService.php`
11. `app/Services/Retail/RetailReturnService.php`
12. `app/Services/Battery/BatteryReturnService.php`

---

## 7. Verification Gate Evidence

### 7.1 PHP Syntax Lint (`php -l`)
- **Result:** **10 / 10 Batch 5 PHP files passed with `0` syntax errors.**

### 7.2 Full PHPUnit Test Suite (`php artisan test --testdox`)
```text
PHPUnit 12.5.44 by Sebastian Bergmann and contributors.
Runtime: PHP 8.3.30
Time: 00:38.312, Memory: 86.00 MB

Heal Legacy Live Data Command (Tests\Feature\Console\HealLegacyLiveDataCommand)
 ✔ Dry run detects all bucket a and bucket b anomalies without mutating database
 ✔ Apply heals bucket a atomically preserves bucket b and is idempotent
 ✔ Orphan order details render and print safely and block stock mutation on edit or return

OK (64 tests, 898 assertions)
```

---

## 8. Ready for Batch 6

With **Batch 1–5 complete (`64 / 64` tests, `898` assertions)** and the live `marsscorpdb` forensic breakdown documented above, the project is ready for Architect sign-off on Bucket B decisions and authorization to proceed to **Batch 6 (Final Pre-Cutover Re-Audit, Clean Git Commit/Push on `v2-fresh-rewrite`, and Staging/Live aaPanel Cutover Runbook for `marss.codenextit.com.bd`)**.
