<?php

use App\Http\Controllers\Retail\RetailPrintController;
use App\Livewire\Retail\Catalog\RetailBarcodePrint;
use App\Livewire\Retail\Catalog\RetailBrandList;
use App\Livewire\Retail\Catalog\RetailCategoryList;
use App\Livewire\Retail\Catalog\RetailProductList;
use App\Livewire\Retail\Catalog\RetailStockOverview;
use App\Livewire\Retail\Catalog\RetailSubCategoryList;
use App\Livewire\Retail\Customer\RetailCustomerDueCollectionList;
use App\Livewire\Retail\Customer\RetailCustomerDueList;
use App\Livewire\Retail\Customer\RetailCustomerList;
use App\Livewire\Retail\Customer\RetailCustomerProfile;
use App\Livewire\Retail\Dashboard\RetailDashboard;
use App\Livewire\Retail\Expense\RetailExpenseList;
use App\Livewire\Retail\Expense\RetailExpenseTypeList;
use App\Livewire\Retail\Expense\RetailStaffProfile;
use App\Livewire\Retail\Finance\RetailOpeningBalanceList;
use App\Livewire\Retail\Investment\RetailInvestList;
use App\Livewire\Retail\Investment\RetailInvestorInfoList;
use App\Livewire\Retail\Invoice\RetailInvoiceList;
use App\Livewire\Retail\Pos\RetailPosTerminal;
use App\Livewire\Retail\Purchase\RetailPurchaseList;
use App\Livewire\Retail\Report\RetailBestSellingReport;
use App\Livewire\Retail\Report\RetailCustomerInvoiceReport;
use App\Livewire\Retail\Report\RetailDailyLedgerReport;
use App\Livewire\Retail\Report\RetailDailyReceiptPaymentReport;
use App\Livewire\Retail\Report\RetailDueInvoiceReport;
use App\Livewire\Retail\Report\RetailIncomeExpenseReport;
use App\Livewire\Retail\Report\RetailPersonalTransactionReport;
use App\Livewire\Retail\Report\RetailSalesReport;
use App\Livewire\Retail\Report\RetailStockOutReport;
use App\Livewire\Retail\Returns\RetailReturnManagement;
use App\Livewire\Retail\Supplier\RetailSupplierDueCollectionList;
use App\Livewire\Retail\Supplier\RetailSupplierDueList;
use App\Livewire\Retail\Supplier\RetailSupplierList;
use App\Livewire\Retail\Supplier\RetailSupplierProfile;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'approved'])->group(function () {
    // Dashboard
    Route::get('/admin-dashboard', RetailDashboard::class)
        ->middleware('perm:dashboard')
        ->name('retail.dashboard');

    // POS & Invoices
    Route::get('/admin-dashboard-pos', RetailPosTerminal::class)
        ->middleware('perm:pos_terminal')
        ->name('retail.pos');

    Route::get('/admin-dashboard-invoice', RetailInvoiceList::class)
        ->middleware('perm:invoice_list')
        ->name('retail.invoices');

    Route::middleware('perm:pos_terminal|invoice_list')->group(function () {
        Route::get('/invoice/{id}', [RetailPrintController::class, 'invoice'])->name('retail.invoice.show');
        Route::get('/due-invoice-print/{id}', [RetailPrintController::class, 'invoice'])->name('retail.invoice.due-print');
        Route::get('/invoice-print', [RetailPrintController::class, 'latestReceipt'])->name('retail.invoice.receipt');
    });

    // Product Catalog (enforcing granular child permissions)
    Route::get('/admin-dashboard-product', RetailProductList::class)->middleware('perm:product_list')->name('retail.products');
    Route::get('/admin-dashboard-brand', RetailBrandList::class)->middleware('perm:brand_list')->name('retail.brands');
    Route::get('/admin-dashboard-category', RetailCategoryList::class)->middleware('perm:category_list')->name('retail.categories');
    Route::get('/admin-dashboard-sub-category', RetailSubCategoryList::class)->middleware('perm:category_list')->name('retail.sub-categories');
    Route::get('/admin-dashboard-stock-overview', RetailStockOverview::class)->middleware('perm:stock_overview')->name('retail.stock-overview');
    Route::get('/admin-dashboard-barcode-genarate', RetailBarcodePrint::class)->middleware('perm:barcode_print')->name('retail.barcode');
    Route::get('/admin-dashboard-product-barcode', RetailBarcodePrint::class)->middleware('perm:barcode_print')->name('retail.product-barcode');

    // Suppliers & Purchases (preserving legacy URL casing /admin-dashboard-Purchase)
    Route::get('/admin-dashboard-supplier', RetailSupplierList::class)->middleware('perm:supplier_list')->name('retail.suppliers');
    Route::get('/supplier/profile/{id}', RetailSupplierProfile::class)->middleware('perm:supplier_list')->name('retail.supplier.profile');
    Route::get('/supplier-due-page', RetailSupplierDueList::class)->middleware('perm:supplier_due')->name('retail.supplier.due');
    Route::get('/supplier-due-collection-page', RetailSupplierDueCollectionList::class)->middleware('perm:due_payment')->name('retail.supplier.due-collection');
    Route::get('/admin-dashboard-Purchase', RetailPurchaseList::class)->middleware('perm:purchase_entry')->name('retail.purchases');
    Route::get('/purchase-invoice/{id}', [RetailPrintController::class, 'purchase'])->middleware('perm:purchase_entry')->name('retail.purchase.show');

    // Customers
    Route::get('/admin-dashboard-customer', RetailCustomerList::class)->middleware('perm:customer_list')->name('retail.customers');
    Route::get('/customer/profile/{id}', RetailCustomerProfile::class)->middleware('perm:customer_list')->name('retail.customer.profile');
    Route::get('/admin-dashboard-customer-due-list', RetailCustomerDueList::class)->middleware('perm:customer_due')->name('retail.customer.due');
    Route::get('/customer-due-collection-page', RetailCustomerDueCollectionList::class)->middleware('perm:customer_due_collection')->name('retail.customer.due-collection');

    // Expenses & Opening Balance (preserving legacy URL spelling expence)
    Route::get('/admin-dashboard-expence-list', RetailExpenseList::class)->middleware('perm:expense_list')->name('retail.expenses');
    Route::get('/admin-dashboard-expence-type', RetailExpenseTypeList::class)->middleware('perm:expense_category')->name('retail.expense-types');
    Route::get('/admin-dashboard-staff-profile', RetailStaffProfile::class)->middleware('perm:expense_list')->name('retail.staff-profile');
    Route::get('/admin-dashboard-opening-balance', RetailOpeningBalanceList::class)->middleware('perm:expense')->name('retail.opening-balance');

    // Returns
    Route::middleware('perm:return_list')->group(function () {
        Route::get('/admin-dashboard-return-list', RetailReturnManagement::class)->name('retail.returns');
        Route::get('/return/{id}', [RetailPrintController::class, 'salesReturn'])->name('retail.return.show');
        Route::get('/purchase-return/{id}', [RetailPrintController::class, 'purchaseReturn'])->name('retail.purchase-return.show');
    });

    // Reports
    Route::get('/admin-dashboard-daily-ledger-report', RetailDailyLedgerReport::class)->middleware('perm:daily_ledger')->name('retail.reports.daily-ledger');
    Route::get('/admin-dashboard-sales-report', RetailSalesReport::class)->middleware('perm:sales_report')->name('retail.reports.sales');
    Route::get('/admin-dashboard-income-expense-report', RetailIncomeExpenseReport::class)->middleware('perm:income_expense_report')->name('retail.reports.income-expense');
    Route::get('/admin-dashboard-daily-receipt-payment-report', RetailDailyReceiptPaymentReport::class)->middleware('perm:daily_receipt')->name('retail.reports.daily-receipt-payment');
    Route::get('/admin-dashboard-personal-transaction-report', RetailPersonalTransactionReport::class)->middleware('perm:personal_trans')->name('retail.reports.personal-transaction');
    Route::get('/admin-dashboard-stock-out', RetailStockOutReport::class)->middleware('perm:low_stock')->name('retail.reports.stock-out');
    Route::get('/admin-dashboard-due-invoice', RetailDueInvoiceReport::class)->middleware('perm:report')->name('retail.reports.due-invoice');
    Route::get('/admin-dashboard-customer-invoice-report', RetailCustomerInvoiceReport::class)->middleware('perm:report')->name('retail.reports.customer-invoice');
    Route::get('/admin-best-selling-report', RetailBestSellingReport::class)->middleware('perm:sales_report')->name('retail.reports.best-selling');

    // Investments (Admin & Developer ONLY — removed from read-only perm:report)
    Route::middleware('admin')->group(function () {
        Route::get('/admin-dashboard-investor-info', RetailInvestorInfoList::class)->name('retail.investors');
        Route::get('/admin-dashboard-invest-list', RetailInvestList::class)->name('retail.invests');
    });
});
