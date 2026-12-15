# MARSS Corp V2 — Final Pre-Cutover Sign-Off & Release Audit

**Date:** 2026-12-15  
**Audit Mode:** STRICTLY READ-ONLY (zero code, migration, route, config, database, or Git state modifications)  
**Target Branch:** `v2-fresh-rewrite` (`main` untouched at `bc34bd0`)  
**Target Production Stack:** Linux VPS (aaPanel) | PHP `8.3` | Laravel `13.43.0` | Livewire `4.4.8` | MySQL `8.0` (`marss.codenextit.com.bd`)  
**Release Verdict:** **GO — APPROVED FOR CLEAN GIT COMMIT, PUSH & STAGING CUTOVER** *(subject to the 2 pre-commit index untrack commands and 1 Phase 2 CLI syntax correction noted in Section 5)*

---

## 1. Executive Summary Matrix

| Audit Gate | Status | Verified Evidence |
|---|---|---|
| Git Branch & `main` Isolation | **PASS** | Active: `v2-fresh-rewrite`; `main` HEAD untouched at `bc34bd0` |
| Sensitive File Ignore Rules (`.gitignore`) | **PASS** | `marsscorpdb.sql`, `marsscorp-temp-db.sql`, `project.zip`, `.env`, `bootstrap/cache/*.php`, `/public/build`, `/public/uploads/*` all ignored |
| Legacy Tracked Artifacts in Git Index | **ACTION REQUIRED BEFORE COMMIT** | `147` files in `public/uploads/` + `3` legacy files in `public/build/` must be untracked with `git rm -r --cached` prior to `git add -A` (`app/Models.zip` & `scratch/...log` already deleted on disk) |
| Livewire Persistent Security Middleware | **PASS** | All 4 middlewares (`EnsureApproved`, `CheckPermission`, `EnsureAdmin`, `EnsureDeveloper`) registered in `AppServiceProvider::boot()` |
| Hardcoded Secret Scan (`Developer@2027`) | **PASS** | `0` occurrences across `app/`, `database/`, `config/`, `routes/` |
| InnoDB Deadlock Anti-Pattern Scan | **PASS** | `0` executable occurrences of `lockForUpdate()->max(` or `orderByDesc('id')->lockForUpdate()` in `app/Services/` |
| Timezone Default (`Asia/Dhaka`) | **PASS** | `config/app.php:68` (`env('APP_TIMEZONE', 'Asia/Dhaka')`) and `.env.example:5` |
| PHP 8.3 & Extension Requirements | **PASS** | `composer.json` requires `php: ^8.3`; required extensions verified (`bcmath`, `fileinfo`, `pdo_mysql`, `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `json`, `curl`, `dom`) |
| Full PHPUnit Regression Suite | **PASS** | **64 / 64 tests PASSED, 898 assertions, 0 failures, 0 errors** (`23.54s`) |
| `php artisan migrate --pretend` (`marsscorpdb`) | **PASS** | Only 6 strictly additive V2 migrations previewed; zero destructive DDL |
| Route Compilation & `route:cache` Safety | **PASS** | 90 app routes (102 total); **102 / 102** pass `prepareForSerialization()` cleanly via Laravel 13 `SerializableClosure`; **0** duplicate route names |

---

## 2. Detailed Verification Evidence

### 2.1 Git Branch, Ignore Rules & Tracked-Index Hygiene

```text
=== BRANCH & MAIN ===
Active branch : v2-fresh-rewrite
main HEAD     : bc34bd0

=== GIT CHECK-IGNORE ===
.gitignore:31:*.sql                marsscorpdb.sql
.gitignore:31:*.sql                marsscorp-temp-db.sql
.gitignore:33:*.zip                project.zip
.gitignore:3:.env                  .env
bootstrap/cache/.gitignore:1:*     bootstrap/cache/packages.php
bootstrap/cache/.gitignore:1:*     bootstrap/cache/services.php
.gitignore:17:/public/build        public/build/assets/app.js
.gitignore:34:/public/uploads/*    public/uploads/test.jpg
.gitignore:32:!database/schema/*.sql  database/schema/mysql-schema.sql

=== LOCAL SQL DUMPS ON DISK (UNTOUCHED) ===
marsscorpdb.sql        365,380 bytes
marsscorp-temp-db.sql  318,861 bytes
```

#### Legacy Tracked-But-Ignored Index Inventory (`git ls-files -c -i --exclude-standard`: 152 files from `bc34bd0`)

| Path / Pattern | Count | Working-Tree State | Required Pre-Commit Action |
|---|---|---|---|
| `public/uploads/*` | `147` | Legacy V1 images tracked in `bc34bd0` | Run `git rm -r --cached public/uploads/` then `git add -f public/uploads/.gitkeep` (preserves all files on disk; prevents future `git pull` conflicts with live server uploads). |
| `public/build/*` | `3` | `D app-8xct-5q0.css`, `D app-efGqr9EN.js`, `M manifest.json` | **CRITICAL:** Run `git rm -r --cached public/build/` BEFORE `git add -A`. Without this, Git would delete the 2 V1 bundles while committing ONLY `manifest.json` (because `/public/build` ignores the new V2 bundles). Since `/public/build` is gitignored, **Vite build (`npm ci && npm run build`) IS REQUIRED on the VPS** during deployment. |
| `app/Models.zip` | `1` | `D app/Models.zip` (deleted on disk) | Automatically removed from `v2-fresh-rewrite` by `git add -A`. |
| `scratch/phase_3p/staging_migration_migrator.log` | `1` | `D scratch/...` (deleted on disk) | Automatically removed from `v2-fresh-rewrite` by `git add -A`. |
| `*.sql` / `.env` / `bootstrap/cache/*.php` | `0` | Not tracked in index | `database/schema/mysql-schema.sql` (structure-only, 0 business rows) is intentionally un-ignored by `!database/schema/*.sql`. |

---

### 2.2 Cross-Batch Security & Runtime Spot-Checks (Batches 1–5)

1. **Livewire Persistent Middleware (`app/Providers/AppServiceProvider.php:27-32`):**
   ```php
   Livewire::addPersistentMiddleware([
       EnsureApproved::class,
       CheckPermission::class,
       EnsureAdmin::class,
       EnsureDeveloper::class,
   ]);
   ```
   All 4 security middlewares are registered and verified by `SecurityHardeningTest`.

2. **Hardcoded Developer Password Scan (`Developer@2027`):**
   - Scanned all files under `app/`, `database/`, `config/`, `routes/`.
   - **Result:** `0` matches. `.env.example:69` documents `DEVELOPER_INITIAL_PASSWORD=` for fresh/live migration.

3. **Canonical Lock Order / Deadlock Anti-Pattern Scan (`app/Services/`):**
   - Scanned for `lockForUpdate()->max(`, `orderByDesc('id')->lockForUpdate()`, and `lockForUpdate()->orderByDesc(`.
   - **Result:** `0` executable occurrences (only 1 explanatory docblock comment at `app/Services/Shared/DocumentSequenceService.php:11`).

4. **Application Timezone Default:**
   - `config/app.php:68`: `'timezone' => env('APP_TIMEZONE', 'Asia/Dhaka')`
   - `.env.example:5`: `APP_TIMEZONE=Asia/Dhaka`

5. **PHP 8.3 & Linux aaPanel Extension Requirements (`composer.json` + static scan):**
   - `composer.json`: `"php": "^8.3"`, `"laravel/framework": "^13.17"`, `"livewire/livewire": "^4.4"`, `"laravel/tinker": "^3.0"`.
   - **Mandatory PHP 8.3 extensions on Linux aaPanel VPS:**
     - `bcmath` — **MANDATORY** (`18` `bc*()` calls in `App\Support\Money`)
     - `fileinfo` — **MANDATORY** (`\finfo` byte-level MIME verification in `SafeImageUploadService`)
     - `pdo_mysql` — **MANDATORY** (MySQL 8 driver)
     - Standard Laravel 13 extensions: `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `json`, `curl`, `dom`, `pcre`, `filter`, `hash`, `session`
     - `gd` — Recommended if running PHPUnit `UploadedFile::fake()->image()` on staging; runtime image header inspection uses core PHP `getimagesizefromstring()`.
   - **Frontend Build Requirement on VPS:** Because `/public/build` is gitignored, Node.js + npm (`npm ci && npm run build`) must be run on the VPS (or built artifacts deployed to `public/build/`).

---

### 2.3 Clean-Slate Test, Migration & Route Verification

#### A. Full PHPUnit Test Suite (`php artisan test --testdox`)
```text
PHPUnit 12.5.44 by Sebastian Bergmann and contributors.
Runtime: PHP 8.3.30
Time: 00:23.541, Memory: 86.00 MB

  AllModulesRender                 :  1 /  1 PASS
  AuthenticationAndRbac            :  7 /  7 PASS
  Batch2FinancialAccuracy          :  8 /  8 PASS
  Batch3ConcurrencyAndMutation     : 10 / 10 PASS
  Batch4DeploymentAndUx            :  5 /  5 PASS
  BatteryFinancial                 :  6 /  6 PASS
  CrossModuleIsolation             :  1 /  1 PASS
  Example (Feature + Unit)         :  2 /  2 PASS
  HealLegacyLiveDataCommand        :  3 /  3 PASS
  LivewireEndToEndWorkflows        :  4 /  4 PASS
  MoneyAndPermissions              :  3 /  3 PASS
  RetailFinancial                  :  7 /  7 PASS
  SecurityHardening                :  7 /  7 PASS

OK (64 tests, 898 assertions)
```

#### B. Migration Preview Against `marsscorpdb` (`php artisan migrate --pretend`, strictly read-only)
With `DEVELOPER_INITIAL_PASSWORD` provided in environment:
1. `2026_11_19_000001_create_user_activity_logs_table_if_missing` — creates `user_activity_logs` + 3 indexes (additive)
2. `2026_11_19_000002_create_investor_tables_if_missing` — creates `investor_infos` & `invests` + FKs (additive)
3. `2026_11_21_000001_add_remember_token_to_users_table_if_missing` — conditional `users` column check (additive)
4. `2026_11_21_000002_create_hidden_developer_user` — conditional seed using `DEVELOPER_INITIAL_PASSWORD` (additive)
5. `2026_11_29_000001_add_door_side_to_battery_products_table_if_missing` — conditional `battery_products` column check (additive)
6. `2026_12_15_000001_create_document_sequences_table_and_unique_indexes` — creates `document_sequences` + conditional `UNIQUE` indexes on the 4 header document columns (additive)

Zero destructive `DROP`/`ALTER COLUMN`/`TRUNCATE` statements.

#### C. Route Compilation & `php artisan route:cache` Serialization Verification
- `php artisan route:list --except-vendor` compiled cleanly: **90 application routes** (102 total routes including Laravel & Livewire endpoints).
- In-memory serialization check (`$route->prepareForSerialization()` across all 102 routes):
  ```text
  Serialized routes OK: 102
  Named routes: 94
  Duplicate names: 0
  Closure routes serialized cleanly: livewire-ca623efe/js/{component}.js,
    livewire-ca623efe/css/{component}.css, livewire-ca623efe/css/{component}.global.css,
    /, storage/{path}, storage/{path}
  ```
- Laravel 13 serializes the root `/` closure in `routes/web.php:14` cleanly via `SerializableClosure::unsigned()` (`vendor/laravel/framework/src/Illuminate/Routing/Route.php:1554-1558`). `php artisan route:cache` and `php artisan optimize` will succeed with zero errors.

---

## 3. Exact Corrected Pre-Commit Checklist (PowerShell)

Run these exact commands before committing & pushing `v2-fresh-rewrite`:

```powershell
cd "D:\Running Works\04. Clients Back-end Projects - 2025\PHP - Laravel\MARSS Corp\marsscorp-retailshop-mgm"

# 1. Confirm branch is v2-fresh-rewrite (main stays untouched at bc34bd0)
git branch --show-current

# 2. Untrack legacy public/uploads/ (147 files) AND legacy public/build/ (3 files) from Git index ONLY (disk untouched)
git rm -r --cached public/uploads/
git rm -r --cached public/build/
git add -f public/uploads/.gitkeep

# 3. Stage all V2 changes
git add -A

# 4. Verify NO secrets, DB dumps, or new zip archives are staged:
git status --short | Select-String -Pattern "\.sql$|\.zip$|\.env$"
# EXPECTED SAFE OUTPUT ONLY:
#   D  app/Models.zip                         (legacy V1 zip being removed)
#   A  database/schema/mysql-schema.sql       (structure-only base schema, 0 business rows)
# MUST NOT INCLUDE: marsscorpdb.sql, marsscorp-temp-db.sql, .env, or any added .zip

# 5. Commit & push v2-fresh-rewrite
git commit -m "feat(v2): Laravel 13 + Livewire 4 rewrite with Batch 1-5 security, financial, concurrency, UX & legacy healing"
git push -u origin v2-fresh-rewrite
```

---

## 4. Operator Runbook Corrections Caught During Audit

Before running Phase 1 & Phase 2 on `marss.codenextit.com.bd`, note these two important operator details:

1. **VPS Frontend Build (`public/build/`):** Because `/public/build` is gitignored and untracked cleanly in step 2 above, **uncomment and run `npm ci && npm run build`** during Phase 1 step 4 on the VPS (ensure Node 20+ / npm is installed via aaPanel Node Version Manager, or upload the compiled `public/build/` directory).
2. **Phase 2 Step 4 Command Syntax:** In the cutover runbook, change:
   - ❌ `$PHP83 artisan marss:heal-legacy-data --dry-run` *(command defaults to dry-run and does not define a `--dry-run` option flag)*
   - ✅ `$PHP83 artisan marss:heal-legacy-data` *(runs read-only dry-run by default; then run `$PHP83 artisan marss:heal-legacy-data --apply`)*

---

## 5. Final Sign-Off Verdict

**VERDICT: GO**

All 17 P0 and 15 P1 audit tickets (`NEW-01`–`NEW-32`), the Two-Bucket legacy data healing command (`marss:heal-legacy-data`), and null-product orphan safety hardening are verified end-to-end with **64 / 64 passing PHPUnit tests (898 assertions)**, clean route serialization (**102 / 102**), strictly additive migrations, and clean branch isolation (`v2-fresh-rewrite`; `main` untouched at `bc34bd0`). Proceed with the corrected PowerShell commit/push sequence in Section 3 and Phase 1 staging deployment on `marss.codenextit.com.bd`.
