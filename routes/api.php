<?php

declare(strict_types=1);

use App\Http\Middleware\BroadcastApiChange;
use App\Modules\Audit\Http\Controllers\BackupController;
use App\Modules\Audit\Http\Controllers\BackupSettingController;
use App\Modules\Catalog\Http\Controllers\AttributeController;
use App\Modules\Catalog\Http\Controllers\AttributeTypeController;
use App\Modules\Catalog\Http\Controllers\BulkPriceUpdateController;
use App\Modules\Catalog\Http\Controllers\CategoryController;
use App\Modules\Catalog\Http\Controllers\MaterialController;
use App\Modules\Catalog\Http\Controllers\ProductController;
use App\Modules\Catalog\Http\Controllers\ProductQuantityDiscountController;
use App\Modules\Catalog\Http\Controllers\StockLedgerController;
use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\BranchController;
use App\Modules\Identity\Http\Controllers\BranchSettingsController;
use App\Modules\Identity\Http\Controllers\UserController;
use App\Modules\Inventory\Http\Controllers\InventoryValuationController;
use App\Modules\Inventory\Http\Controllers\PurchaseController;
use App\Modules\Inventory\Http\Controllers\StockOpnameController;
use App\Modules\Inventory\Http\Controllers\StockTransferController;
use App\Modules\Inventory\Http\Controllers\SupplierController;
use App\Modules\Production\Http\Controllers\ProductionController;
use App\Modules\Production\Http\Controllers\WasteController;
use App\Modules\Reporting\Http\Controllers\AuditController;
use App\Modules\Reporting\Http\Controllers\DashboardController;
use App\Modules\Reporting\Http\Controllers\ReportController;
use App\Modules\Sales\Http\Controllers\CashierShiftController;
use App\Modules\Sales\Http\Controllers\CustomerController;
use App\Modules\Sales\Http\Controllers\DesignController;
use App\Modules\Sales\Http\Controllers\ExpenseController;
use App\Modules\Sales\Http\Controllers\InvoiceController;
use App\Modules\Sales\Http\Controllers\OrderController;
use App\Modules\Sales\Http\Controllers\OutsourceController;
use App\Modules\Sales\Http\Controllers\PaymentController;
use App\Modules\Sales\Http\Controllers\QuoteController;
use App\Modules\Sales\Http\Controllers\QuoteOptionsController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware('throttle:api')->group(function (): void {
    Route::post('/auth/login', [AuthController::class, 'login']);

    Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::put('/auth/profile', [AuthController::class, 'updateProfile']);
        Route::delete('/auth/profile', [AuthController::class, 'destroy']);
        Route::put('/auth/password', [AuthController::class, 'updatePassword'])
            ->middleware('throttle:sensitive');
        Route::post('/auth/confirm-password', [AuthController::class, 'confirmPassword'])
            ->middleware('throttle:sensitive');

        Route::get('/branches', [BranchController::class, 'index']);
        Route::post('/branches', [BranchController::class, 'store']);
        Route::get('/branches/{branch}', [BranchController::class, 'show']);
        Route::put('/branches/{branch}', [BranchController::class, 'update']);
        Route::patch('/branches/{branch}/status', [BranchController::class, 'status']);
        Route::delete('/branches/{branch}', [BranchController::class, 'destroy']);

        Route::get('/branch-settings', [BranchSettingsController::class, 'show']);
        Route::put('/branch-settings', [BranchSettingsController::class, 'update']);

        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::get('/users/{user}', [UserController::class, 'show']);
        Route::put('/users/{user}', [UserController::class, 'update']);
        Route::patch('/users/{user}/status', [UserController::class, 'status']);
        Route::delete('/users/{user}', [UserController::class, 'destroy']);
        Route::post('/users/{user}/restore', [UserController::class, 'restore']);
        Route::post('/users/{user}/reset-password', [UserController::class, 'resetPassword'])
            ->middleware('throttle:sensitive');
        Route::post('/users/{user}/revoke-sessions', [UserController::class, 'revokeSessions'])
            ->middleware('throttle:sensitive');

        Route::get('/categories', [CategoryController::class, 'index']);
        Route::get('/attribute-types', [AttributeTypeController::class, 'index']);
        Route::get('/attributes', [AttributeController::class, 'index']);
        Route::get('/products', [ProductController::class, 'index']);
        Route::post('/products', [ProductController::class, 'store']);
        Route::put('/products/{product}', [ProductController::class, 'update']);
        Route::delete('/products/{product}', [ProductController::class, 'destroy']);
        Route::post('/products/{product}/restore', [ProductController::class, 'restore']);
        Route::post('/products/{product}/copy', [ProductController::class, 'copy']);
        Route::post('/products/{product}/copy-multi', [ProductController::class, 'copyMulti'])
            ->withoutMiddleware([BroadcastApiChange::class]);
        Route::post('/products/{product}/simulate', [ProductController::class, 'simulate']);
        Route::post('/catalog/bulk-price', [BulkPriceUpdateController::class, 'store'])
            ->withoutMiddleware([BroadcastApiChange::class]);
        Route::get('/materials', [MaterialController::class, 'index']);
        Route::get('/product-quantity-discounts', [ProductQuantityDiscountController::class, 'index']);
        Route::get('/stock-ledgers', [StockLedgerController::class, 'index']);
        Route::get('/stock-ledgers/export', [StockLedgerController::class, 'export']);

        Route::get('/materials/similar', [MaterialController::class, 'similar']);
        Route::post('/materials', [MaterialController::class, 'store']);
        Route::put('/materials/{material}', [MaterialController::class, 'update']);
        Route::delete('/materials/{material}', [MaterialController::class, 'destroy']);
        Route::post('/materials/{material}/restore', [MaterialController::class, 'restore']);
        Route::post('/materials/{material}/copy', [MaterialController::class, 'copy']);
        Route::post('/materials/{material}/stock', [MaterialController::class, 'stock']);
        Route::post('/materials/{material}/adjustments', [MaterialController::class, 'adjust']);
        Route::post('/materials/{material}/activate', [MaterialController::class, 'activate']);
        Route::patch('/materials/{material}/min-stock', [MaterialController::class, 'minStock']);
        Route::patch('/materials/{material}/active', [MaterialController::class, 'active']);
        Route::patch('/materials/{material}/branch-availability', [MaterialController::class, 'branchAvailability']);
        Route::patch('/materials/{material}/branch-price', [MaterialController::class, 'branchPrice']);

        Route::get('/purchases', [PurchaseController::class, 'index']);
        Route::get('/purchases/export', [PurchaseController::class, 'export']);
        Route::post('/purchases', [PurchaseController::class, 'store']);
        Route::post('/purchases/{purchase}/payments', [PurchaseController::class, 'pay'])
            ->whereUuid('purchase');
        Route::post('/purchases/{purchase}/void', [PurchaseController::class, 'void'])
            ->whereUuid('purchase');
        Route::post('/purchases/{purchase}/returns', [PurchaseController::class, 'returnItems'])
            ->whereUuid('purchase');

        Route::get('/suppliers', [SupplierController::class, 'index']);
        Route::post('/suppliers', [SupplierController::class, 'store']);
        Route::get('/suppliers/{supplier}', [SupplierController::class, 'show'])->whereUuid('supplier');
        Route::put('/suppliers/{supplier}', [SupplierController::class, 'update'])->whereUuid('supplier');
        Route::patch('/suppliers/{supplier}/status', [SupplierController::class, 'status'])->whereUuid('supplier');
        Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy'])->whereUuid('supplier');
        Route::post('/suppliers/{supplier}/restore', [SupplierController::class, 'restore'])->whereUuid('supplier');

        Route::get('/inventory/valuation', [InventoryValuationController::class, 'index']);
        Route::get('/inventory/valuation/export', [InventoryValuationController::class, 'export']);

        Route::get('/stock-transfers/branch-options', [StockTransferController::class, 'branchOptions']);
        Route::get('/stock-transfers', [StockTransferController::class, 'index']);
        Route::post('/stock-transfers', [StockTransferController::class, 'store']);
        Route::get('/stock-transfers/{transfer}', [StockTransferController::class, 'show'])->whereUuid('transfer');
        Route::post('/stock-transfers/{transfer}/receive', [StockTransferController::class, 'receive'])->whereUuid('transfer');
        Route::post('/stock-transfers/{transfer}/cancel', [StockTransferController::class, 'cancel'])->whereUuid('transfer');

        Route::get('/stock-opnames', [StockOpnameController::class, 'index']);
        Route::post('/stock-opnames', [StockOpnameController::class, 'store']);
        Route::get('/stock-opnames/{opname}', [StockOpnameController::class, 'show'])->whereUuid('opname');
        Route::put('/stock-opnames/{opname}', [StockOpnameController::class, 'update'])->whereUuid('opname');
        Route::post('/stock-opnames/{opname}/finalize', [StockOpnameController::class, 'finalize'])->whereUuid('opname');
        Route::post('/stock-opnames/{opname}/cancel', [StockOpnameController::class, 'cancel'])->whereUuid('opname');

        Route::post('/categories', [CategoryController::class, 'store']);
        Route::put('/categories/{category}', [CategoryController::class, 'update']);

        Route::post('/attributes', [AttributeController::class, 'store']);
        Route::put('/attributes/{attribute}', [AttributeController::class, 'update']);
        Route::post('/attributes/{attribute}/copy', [AttributeController::class, 'copy']);
        Route::post('/attributes/{attribute}/copy-multi', [AttributeController::class, 'copyMulti'])
            ->withoutMiddleware([BroadcastApiChange::class]);

        Route::post('/attribute-types', [AttributeTypeController::class, 'store']);
        Route::put('/attribute-types/{type}', [AttributeTypeController::class, 'update']);

        Route::post('/product-quantity-discounts', [ProductQuantityDiscountController::class, 'store']);
        Route::put('/product-quantity-discounts/{tier}', [ProductQuantityDiscountController::class, 'update']);
        Route::delete('/product-quantity-discounts/{tier}', [ProductQuantityDiscountController::class, 'destroy']);

        Route::get('/customers', [CustomerController::class, 'index']);
        Route::get('/customers/{customer}/summary', [CustomerController::class, 'summary'])->whereUuid('customer');
        Route::post('/customers', [CustomerController::class, 'store']);
        Route::put('/customers/{customer}', [CustomerController::class, 'update'])->whereUuid('customer');
        Route::delete('/customers/{customer}', [CustomerController::class, 'destroy'])->whereUuid('customer');
        Route::post('/customers/{customer}/restore', [CustomerController::class, 'restore'])->whereUuid('customer');
        Route::get('/quotes/options', [QuoteOptionsController::class, 'index']);
        Route::post('/quotes', [QuoteController::class, 'store']);
        Route::get('/invoices', [InvoiceController::class, 'index']);
        Route::post('/invoices', [InvoiceController::class, 'store']);
        Route::put('/invoices/{invoice}/items', [InvoiceController::class, 'updateItems']);
        Route::get('/invoices/{invoice}', [InvoiceController::class, 'show']);
        Route::get('/invoices/{invoice}/ticket', [InvoiceController::class, 'ticket']);
        Route::get('/invoices/{invoice}/receipt', [InvoiceController::class, 'receipt']);
        Route::post('/invoices/{invoice}/down-payments', [PaymentController::class, 'downPayment']);
        Route::post('/invoices/{invoice}/settlements', [PaymentController::class, 'settle']);
        Route::post('/invoices/{invoice}/pickup', [PaymentController::class, 'pickup']);
        Route::post('/invoices/{invoice}/cancel', [InvoiceController::class, 'cancel']);
        Route::patch('/invoices/{invoice}/follow-up', [InvoiceController::class, 'followUp']);
        Route::patch('/invoices/{invoice}/dp-override', [InvoiceController::class, 'overrideDp']);
        Route::patch('/invoices/{invoice}/discount', [InvoiceController::class, 'applyDiscount']);
        Route::patch('/invoices/{invoice}/delivery', [InvoiceController::class, 'updateDelivery']);
        Route::patch('/orders/{order}/design-status', [DesignController::class, 'updateStatus']);
        Route::post('/orders/{order}/design-claim', [DesignController::class, 'claim']);
        Route::delete('/orders/{order}/design-claim', [DesignController::class, 'release']);
        Route::patch('/orders/{order}/priority', [OrderController::class, 'updatePriority']);
        Route::get('/outsource/queue', [OutsourceController::class, 'queue']);
        Route::post('/orders/{order}/outsource', [OutsourceController::class, 'assign'])
            ->whereUuid('order');
        Route::post('/orders/{order}/outsource-receive', [OutsourceController::class, 'receive'])
            ->whereUuid('order');
        Route::delete('/orders/{order}/outsource', [OutsourceController::class, 'cancel'])
            ->whereUuid('order');
        Route::get('/design/queue', [DesignController::class, 'queue']);
        Route::get('/expenses', [ExpenseController::class, 'index']);
        Route::post('/expenses', [ExpenseController::class, 'store']);
        Route::post('/expenses/{expense}/void', [ExpenseController::class, 'void']);
        Route::get('/cashier-shifts', [CashierShiftController::class, 'index']);
        Route::get('/cashier-shifts/current', [CashierShiftController::class, 'current']);
        Route::post('/cashier-shifts/open', [CashierShiftController::class, 'open']);
        Route::post('/cashier-shifts/{shift}/close', [CashierShiftController::class, 'close'])
            ->whereUuid('shift');

        Route::get('/production/queue', [ProductionController::class, 'queue']);
        Route::get('/production/summary', [ProductionController::class, 'summary']);
        Route::post('/orders/{order}/start', [ProductionController::class, 'start']);
        Route::post('/orders/{order}/complete', [ProductionController::class, 'complete']);
        Route::post('/orders/{order}/fail', [ProductionController::class, 'fail']);
        Route::post('/orders/{order}/reopen', [ProductionController::class, 'reopen']);
        Route::get('/waste/options', [WasteController::class, 'options']);
        Route::get('/waste', [WasteController::class, 'index']);
        Route::post('/waste', [WasteController::class, 'store']);

        Route::get('/dashboard', [DashboardController::class, 'index']);
        Route::get('/reports/gross-revenue', [ReportController::class, 'grossRevenue']);
        Route::get('/reports/base-cost', [ReportController::class, 'baseCost']);
        Route::get('/reports/net-profit', [ReportController::class, 'netProfit']);
        Route::get('/reports/expenses', [ReportController::class, 'expenses']);
        Route::get('/reports/cashflow', [ReportController::class, 'cashflow']);
        Route::get('/reports/receivables-aging', [ReportController::class, 'receivablesAging']);
        Route::get('/reports/waste', [ReportController::class, 'waste']);
        Route::get('/reports/{type}/export', [ReportController::class, 'export']);
        Route::get('/reports/sparkline', [ReportController::class, 'sparkline']);
        Route::get('/reports/designer-leaderboard', [ReportController::class, 'leaderboard']);
        Route::get('/audit-logs', [AuditController::class, 'index']);
        Route::get('/audit-logs/export', [AuditController::class, 'export']);
        Route::get('/audit-logs/{activityLog}', [AuditController::class, 'show']);

        Route::get('/backups', [BackupController::class, 'index']);
        Route::post('/backups', [BackupController::class, 'store']);
        Route::post('/backups/prune', [BackupController::class, 'prune'])
            ->middleware('throttle:sensitive');
        Route::get('/backups/{backup}/download', [BackupController::class, 'download']);
        Route::patch('/backups/{backup}/pin', [BackupController::class, 'pin']);
        Route::delete('/backups/{backup}', [BackupController::class, 'destroy']);

        Route::get('/backup-settings', [BackupSettingController::class, 'show']);
        Route::put('/backup-settings', [BackupSettingController::class, 'update']);
        Route::post('/backup-settings/test-r2', [BackupSettingController::class, 'testR2'])
            ->middleware('throttle:sensitive');
    });

    // Tombstone: category deletion is removed, but DELETE must stay detectable as 404, not 405.
    Route::delete('/categories/{category}', static function (): void {
        abort(404);
    });

    // Tombstone: attribute deletion is removed, but DELETE must stay detectable as 404, not 405.
    Route::delete('/attributes/{attribute}', static function (): void {
        abort(404);
    });

    // Tombstone: attribute type deletion is removed, but DELETE must stay detectable as 404, not 405.
    Route::delete('/attribute-types/{type}', static function (): void {
        abort(404);
    });
});
