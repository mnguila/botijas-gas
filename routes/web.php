<?php

use App\Http\Controllers\AccessController;
use App\Http\Controllers\AllocationController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DailyStandClosureController;
use App\Http\Controllers\OperationalExpenseController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\StockDamageController;
use App\Http\Controllers\SalesPointAssignmentController;
use App\Http\Controllers\SupplierOrderController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1')->name('login.store');
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/profile', [ProfileController::class, 'show'])->name('profile.show');
    Route::redirect('/modules', '/dashboard');
    Route::patch('/profile/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:5,1')->name('profile.password.update');
    Route::view('/no-access', 'access.none')->name('access.none');
    Route::redirect('/', '/dashboard')->name('home');

    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard.index');

    Route::middleware('permission:products.manage')->group(function () {
        Route::get('/products', [CatalogController::class, 'products'])->name('products.index');
        Route::get('/products/create', [CatalogController::class, 'createProduct'])->name('products.create');
        Route::get('/products/stock-report.pdf', [CatalogController::class, 'stockReport'])->middleware('permission:documents.print')->name('products.stock.report');
        Route::post('/products', [CatalogController::class, 'storeProduct'])->name('products.store');
        Route::get('/products/{product}/edit', [CatalogController::class, 'editProduct'])->name('products.edit');
        Route::get('/products/{product}/history', [CatalogController::class, 'productHistory'])->name('products.history');
        Route::get('/products/{product}/history/print', [CatalogController::class, 'productHistory'])->middleware('permission:documents.print')->name('products.history.print');
        Route::patch('/products/{product}', [CatalogController::class, 'updateProduct'])->name('products.update');
        Route::post('/products/{product}/stock', [CatalogController::class, 'addProductStock'])->name('products.stock.add');
        Route::post('/products/{product}/stock/corrections', [CatalogController::class, 'correctProductStock'])->name('products.stock.correct');
        Route::delete('/products/{product}', [CatalogController::class, 'destroyProduct'])->name('products.destroy');
        Route::patch('/products/{product}/restore', [CatalogController::class, 'restoreProduct'])->name('products.restore');
    });
    Route::middleware('permission:locations.manage')->group(function () {
        Route::get('/locations', [CatalogController::class, 'locations'])->name('locations.index');
        Route::post('/locations', [CatalogController::class, 'storeLocation'])->name('locations.store');
        Route::patch('/locations/{location}', [CatalogController::class, 'updateLocation'])->name('locations.update');
        Route::patch('/locations/{location}/status', [CatalogController::class, 'updateLocationStatus'])->name('locations.status');
    });
    Route::middleware('permission:allocations.manage')->group(function () {
        Route::get('/allocations', [AllocationController::class, 'index'])->name('allocations.index');
        Route::post('/allocations', [AllocationController::class, 'store'])->name('allocations.store');
        Route::patch('/allocations/{allocation}', [AllocationController::class, 'update'])->name('allocations.update');
        Route::post('/allocations/{allocation}/cancel', [AllocationController::class, 'cancel'])->name('allocations.cancel');
        Route::post('/allocations/stands/{location}/cancel', [AllocationController::class, 'cancelStand'])->name('allocations.stands.cancel');
    });
    Route::middleware('permission:supplier-orders.request,supplier-orders.warehouse')->group(function () {
        Route::get('/supplier-orders', [SupplierOrderController::class, 'index'])->name('supplier-orders.index');
        Route::get('/supplier-orders/history', [SupplierOrderController::class, 'history'])->name('supplier-orders.history');
        Route::get('/supplier-orders/{order}', [SupplierOrderController::class, 'show'])->name('supplier-orders.show');
        Route::get('/supplier-orders/{order}/print', [SupplierOrderController::class, 'print'])->middleware('permission:documents.print')->name('supplier-orders.print');
    });
    Route::post('/supplier-orders', [SupplierOrderController::class, 'store'])->middleware('permission:supplier-orders.request')->name('supplier-orders.store');
    Route::post('/supplier-orders/{order}/cancel', [SupplierOrderController::class, 'cancel'])->middleware('permission:supplier-orders.request')->name('supplier-orders.cancel');
    Route::post('/supplier-orders/{order}/items/{item}/receipts', [SupplierOrderController::class, 'receive'])->middleware('permission:supplier-orders.warehouse')->name('supplier-orders.receive');
    Route::get('/damages', [StockDamageController::class, 'index'])->middleware('permission:damages.central.manage')->name('damages.index');
    Route::post('/damages', [StockDamageController::class, 'store'])->middleware('permission:damages.central.manage')->name('damages.store');
    Route::post('/damages/{damage}/replacements', [StockDamageController::class, 'replace'])->whereNumber('damage')->middleware('permission:damages.central.manage')->name('damages.replace');
    Route::post('/damages/{damage}/cancel', [StockDamageController::class, 'cancel'])->whereNumber('damage')->middleware('permission:damages.central.manage')->name('damages.cancel');
    Route::get('/expenses', [OperationalExpenseController::class, 'index'])->name('expenses.index');
    Route::post('/expenses', [OperationalExpenseController::class, 'store'])->middleware('permission:expenses.create')->name('expenses.store');
    Route::post('/expenses/{expense}/cancel', [OperationalExpenseController::class, 'cancel'])->middleware('permission:expenses.approve')->name('expenses.cancel');
    Route::get('/expenses/{expense}/receipt', [OperationalExpenseController::class, 'receipt'])->name('expenses.receipt');
    Route::middleware('permission:sales.wholesale.create,sales.unit.create')->group(function () {
        Route::get('/sales', [SalesController::class, 'index'])->name('sales.index');
        Route::get('/sales/unit', [SalesController::class, 'index'])->middleware('permission:sales.unit.create')->name('sales.unit.index');
        Route::get('/sales/wholesale', [SalesController::class, 'index'])->middleware('permission:sales.wholesale.create')->name('sales.wholesale.index');
        Route::post('/sales/wholesale', [SalesController::class, 'wholesale'])->middleware('permission:sales.wholesale.create')->name('sales.wholesale');
        Route::post('/sales/unit', [SalesController::class, 'unit'])->middleware('permission:sales.unit.create')->name('sales.unit');
        Route::post('/sales/{sale}/return', [SalesController::class, 'returnDamaged'])->name('sales.return');
        Route::get('/sales/{sale}/cancel', [SalesController::class, 'confirmCancel'])->name('sales.cancel.confirm');
        Route::post('/sales/{sale}/cancel', [SalesController::class, 'cancel'])->name('sales.cancel');
        Route::get('/sales/{sale}/delivery-guide', [SalesController::class, 'deliveryGuide'])->middleware('permission:sales.wholesale.create', 'permission:documents.print')->name('sales.delivery-guide');
    });
    Route::middleware('permission:sales.closings.manage')->group(function () {
        Route::get('/daily-closings', [DailyStandClosureController::class, 'index'])->name('daily-closings.index');
        Route::get('/daily-closings/print', [DailyStandClosureController::class, 'printReport'])->middleware('permission:documents.print')->name('daily-closings.print');
        Route::post('/daily-closings', [DailyStandClosureController::class, 'store'])->name('daily-closings.store');
        Route::post('/daily-closings/{closure}/cancel', [DailyStandClosureController::class, 'cancel'])->name('daily-closings.cancel');
    });
    Route::get('/sales/history', [SalesController::class, 'history'])->middleware('permission:sales.history.view')->name('sales.history');
    Route::get('/sales/history/pdf', [SalesController::class, 'historyPdf'])->middleware('permission:sales.history.view', 'permission:documents.print')->name('sales.history.pdf');
    Route::middleware('permission:sales.points.assign')->group(function () {
        Route::get('/sales/points', [SalesPointAssignmentController::class, 'index'])->name('sales.points.index');
        Route::patch('/sales/points/{user}', [SalesPointAssignmentController::class, 'update'])->name('sales.points.update');
    });
    Route::middleware('permission:access.manage')->group(function () {
        Route::get('/access/users', [AccessController::class, 'users'])->name('access.users');
        Route::post('/access/users', [AccessController::class, 'storeUser'])->name('access.users.store');
        Route::get('/access/users/{user}/edit', [AccessController::class, 'editUser'])->name('access.users.edit');
        Route::patch('/access/users/{user}', [AccessController::class, 'updateUser'])->name('access.users.update');
        Route::get('/access/groups', [AccessController::class, 'groups'])->name('access.groups');
        Route::post('/access/groups', [AccessController::class, 'storeGroup'])->name('access.groups.store');
        Route::get('/access/groups/{group}/edit', [AccessController::class, 'editGroup'])->name('access.groups.edit');
        Route::patch('/access/groups/{group}', [AccessController::class, 'updateGroup'])->name('access.groups.update');
    });
    Route::middleware('permission:customers.manage')->group(function () {
        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
        Route::get('/customers/{customer}/edit', [CustomerController::class, 'edit'])->name('customers.edit');
        Route::patch('/customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');
        Route::patch('/customers/{customer}/status', [CustomerController::class, 'toggleActive'])->name('customers.status');
    });
});
