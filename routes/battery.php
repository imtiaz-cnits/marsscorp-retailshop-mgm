<?php

use App\Http\Controllers\Battery\BatteryPrintController;
use App\Livewire\Battery\Catalog\BatteryBarcodePrint;
use App\Livewire\Battery\Catalog\BatteryBrandList;
use App\Livewire\Battery\Catalog\BatteryCategoryList;
use App\Livewire\Battery\Catalog\BatteryProductList;
use App\Livewire\Battery\Catalog\BatteryStockOverview;
use App\Livewire\Battery\Catalog\BatterySubCategoryList;
use App\Livewire\Battery\Catalog\BatteryUnitList;
use App\Livewire\Battery\Customer\BatteryCustomerDueCollectionList;
use App\Livewire\Battery\Customer\BatteryCustomerDueList;
use App\Livewire\Battery\Customer\BatteryCustomerList;
use App\Livewire\Battery\Customer\BatteryCustomerProfile;
use App\Livewire\Battery\Dashboard\BatteryDashboard;
use App\Livewire\Battery\Expense\BatteryExpenseList;
use App\Livewire\Battery\Expense\BatteryExpenseTypeList;
use App\Livewire\Battery\Finance\BatteryOpeningBalanceList;
use App\Livewire\Battery\Invoice\BatteryInvoiceList;
use App\Livewire\Battery\Pos\BatteryPosTerminal;
use App\Livewire\Battery\Purchase\BatteryPurchaseList;
use App\Livewire\Battery\Purchase\BatteryPurchasePaymentList;
use App\Livewire\Battery\Report\BatteryDailyLedgerReport;
use App\Livewire\Battery\Report\BatteryDailyReceiptPaymentReport;
use App\Livewire\Battery\Report\BatteryIncomeExpenseReport;
use App\Livewire\Battery\Report\BatteryPersonalTransactionReport;
use App\Livewire\Battery\Report\BatterySalesReport;
use App\Livewire\Battery\Report\BatteryStockOutReport;
use App\Livewire\Battery\Returns\BatteryReturnManagement;
use App\Livewire\Battery\Supplier\BatterySupplierDueCollectionList;
use App\Livewire\Battery\Supplier\BatterySupplierDueList;
use App\Livewire\Battery\Supplier\BatterySupplierList;
use App\Livewire\Battery\Supplier\BatterySupplierProfile;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'approved'])->prefix('battery')->name('battery.')->group(function () {
    Route::get('/dashboard', BatteryDashboard::class)
        ->middleware('perm:dashboard')
        ->name('dashboard');

    Route::get('/pos', BatteryPosTerminal::class)
        ->middleware('perm:pos_terminal')
        ->name('pos');

    Route::get('/invoices', BatteryInvoiceList::class)
        ->middleware('perm:invoice_list')
        ->name('invoices');

    Route::middleware('perm:pos_terminal|invoice_list')->group(function () {
        Route::get('/invoice/{id}', [BatteryPrintController::class, 'invoice'])->name('invoice.show');
        Route::get('/due-invoice-print/{id}', [BatteryPrintController::class, 'invoice'])->name('invoice.due.print');
        Route::get('/invoice-print', [BatteryPrintController::class, 'latestReceipt'])->name('invoice.receipt');
    });

    // Product Catalog (enforcing granular child permissions)
    Route::get('/products', BatteryProductList::class)->middleware('perm:product_list')->name('products');
    Route::get('/stock-overview', BatteryStockOverview::class)->middleware('perm:stock_overview')->name('stock-overview');
    Route::get('/brands', BatteryBrandList::class)->middleware('perm:brand_list')->name('brands');
    Route::get('/categories', BatteryCategoryList::class)->middleware('perm:category_list')->name('categories');
    Route::get('/sub-categories', BatterySubCategoryList::class)->middleware('perm:category_list')->name('sub-categories');
    Route::get('/units', BatteryUnitList::class)->middleware('perm:product_list')->name('units');
    Route::get('/barcode-generate', BatteryBarcodePrint::class)->middleware('perm:barcode_print')->name('barcode.generate');

    // Suppliers & Purchases
    Route::get('/suppliers', BatterySupplierList::class)->middleware('perm:supplier_list')->name('suppliers');
    Route::get('/supplier/profile/{id}', BatterySupplierProfile::class)->middleware('perm:supplier_list')->name('supplier.profile');
    Route::get('/purchases', BatteryPurchaseList::class)->middleware('perm:purchase_entry')->name('purchases');
    Route::get('/purchase-invoice/{id}', [BatteryPrintController::class, 'purchase'])->middleware('perm:purchase_entry')->name('purchase.invoice.show');
    Route::get('/purchase-payments', BatteryPurchasePaymentList::class)->middleware('perm:due_payment')->name('purchase.payments');
    Route::get('/supplier-due', BatterySupplierDueList::class)->middleware('perm:supplier_due')->name('supplier.due');
    Route::get('/supplier-due-collection', BatterySupplierDueCollectionList::class)->middleware('perm:due_payment')->name('supplier.due.collection');

    // Customers
    Route::get('/customers', BatteryCustomerList::class)->middleware('perm:customer_list')->name('customers');
    Route::get('/customer/profile/{id}', BatteryCustomerProfile::class)->middleware('perm:customer_list')->name('customer.profile');
    Route::get('/customer-due', BatteryCustomerDueList::class)->middleware('perm:customer_due')->name('customer.due');
    Route::get('/customer-due-collection', BatteryCustomerDueCollectionList::class)->middleware('perm:customer_due_collection')->name('customer.due.collection');

    // Expenses & Opening Balance
    Route::get('/expenses', BatteryExpenseList::class)->middleware('perm:expense_list')->name('expenses');
    Route::get('/expense-types', BatteryExpenseTypeList::class)->middleware('perm:expense_category')->name('expense.types');
    Route::get('/opening-balance', BatteryOpeningBalanceList::class)->middleware('perm:expense')->name('opening.balance');

    // Returns
    Route::middleware('perm:return_list')->group(function () {
        Route::get('/sales-returns', BatteryReturnManagement::class)->name('sales.returns');
        Route::get('/purchase-returns', BatteryReturnManagement::class)->name('purchase.returns');
        Route::get('/return/{id}', [BatteryPrintController::class, 'salesReturn'])->name('return.show');
        Route::get('/purchase-return/{id}', [BatteryPrintController::class, 'purchaseReturn'])->name('purchase-return.show');
    });

    // Reports
    Route::get('/reports/daily-ledger', BatteryDailyLedgerReport::class)->middleware('perm:daily_ledger')->name('reports.daily-ledger');
    Route::get('/reports/sales', BatterySalesReport::class)->middleware('perm:sales_report')->name('reports.sales');
    Route::get('/reports/income-expense', BatteryIncomeExpenseReport::class)->middleware('perm:income_expense_report')->name('reports.income-expense');
    Route::get('/reports/daily-receipt-payment', BatteryDailyReceiptPaymentReport::class)->middleware('perm:daily_receipt')->name('reports.daily-receipt-payment');
    Route::get('/reports/personal-transaction', BatteryPersonalTransactionReport::class)->middleware('perm:personal_trans')->name('reports.personal-transaction');
    Route::get('/reports/stock-out', BatteryStockOutReport::class)->middleware('perm:low_stock')->name('reports.stock-out');
});
