<?php

use App\Http\Controllers\Api\Admin\MasterDataController;
use App\Http\Controllers\Api\Admin\RoleController;
use App\Http\Controllers\Api\Admin\SettingController;
use App\Http\Controllers\Api\Admin\UserController;
use App\Http\Controllers\Api\AuditController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\FxController;
use App\Http\Controllers\Api\ImportController;
use App\Http\Controllers\Api\MetaController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\SalesController;
use App\Http\Controllers\Api\StockController;
use Illuminate\Support\Facades\Route;

Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:20,1');

Route::middleware(['auth', 'active'])->group(function () {
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::post('auth/password', [AuthController::class, 'changePassword']);

    Route::middleware('pwd.changed')->group(function () {
        Route::get('meta', [MetaController::class, 'index']);

        Route::get('dashboard', [DashboardController::class, 'index'])->middleware('permission:dashboard.view');

        Route::middleware('permission:sales.view')->group(function () {
            Route::get('sales/summary', [SalesController::class, 'summary']);
            Route::get('sales/replenishment', [SalesController::class, 'replenishment']);
        });

        Route::middleware('permission:inventory.view')->group(function () {
            Route::get('stock', [StockController::class, 'index']);
            Route::get('stock/snapshots', [StockController::class, 'snapshots']);
        });

        Route::get('orders', [OrderController::class, 'index'])->middleware('permission:orders.view');
        Route::get('orders/export', [OrderController::class, 'export'])->middleware('permission:orders.export');
        Route::get('orders/{line}', [OrderController::class, 'show'])->middleware('permission:orders.view')->whereNumber('line');
        Route::get('pending-amounts', [OrderController::class, 'pending'])->middleware('permission:orders.fill_amount');
        Route::put('ship-lines/{line}/amounts', [OrderController::class, 'fillAmounts'])->middleware('permission:orders.fill_amount');

        Route::get('imports', [ImportController::class, 'index']);
        Route::post('imports', [ImportController::class, 'store']);
        Route::get('imports/{batch}', [ImportController::class, 'show']);
        Route::get('imports/{batch}/rows', [ImportController::class, 'rows']);
        Route::get('imports/{batch}/missing-skus', [ImportController::class, 'missingSkus']);
        Route::post('imports/{batch}/preview', [ImportController::class, 'preview']);
        Route::post('imports/{batch}/commit', [ImportController::class, 'commit']);
        Route::post('imports/{batch}/revoke', [ImportController::class, 'revoke']);
        Route::delete('imports/{batch}', [ImportController::class, 'discard']);

        Route::get('products', [ProductController::class, 'index'])->middleware('permission:products.view');
        Route::get('products/template', [ProductController::class, 'template'])->middleware('permission:products.view');
        Route::post('products', [ProductController::class, 'store'])->middleware('permission:products.manage');
        Route::put('products/{product}', [ProductController::class, 'update'])->middleware('permission:products.manage');

        Route::get('fx-rates', [FxController::class, 'index'])->middleware('permission:admin.fx|orders.amount');
        Route::post('fx-rates', [FxController::class, 'store'])->middleware('permission:admin.fx');
        Route::delete('fx-rates/{rate}', [FxController::class, 'destroy'])->middleware('permission:admin.fx');

        Route::get('audit-logs', [AuditController::class, 'index'])->middleware('permission:audit.view');

        Route::prefix('admin')->group(function () {
            Route::middleware('permission:admin.users')->group(function () {
                Route::get('users', [UserController::class, 'index']);
                Route::get('users/options', [UserController::class, 'options']);
                Route::post('users', [UserController::class, 'store']);
                Route::put('users/{user}', [UserController::class, 'update']);
                Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword']);
            });
            // 角色与权限只有系统管理员能查看和修改（用户 2026-12-03 确认）
            Route::middleware('admin:角色与权限')->group(function () {
                Route::get('roles', [RoleController::class, 'index']);
                Route::post('roles', [RoleController::class, 'store']);
                Route::put('roles/{role}', [RoleController::class, 'update']);
                Route::delete('roles/{role}', [RoleController::class, 'destroy']);
            });
            Route::get('roles/options', [RoleController::class, 'options'])->middleware('permission:admin.users');
            Route::middleware('permission:admin.master')->group(function () {
                Route::get('stores', [MasterDataController::class, 'stores']);
                Route::post('stores', [MasterDataController::class, 'saveStore']);
                Route::put('stores/{store}', [MasterDataController::class, 'saveStore']);
                Route::post('stores/{store}/labels', [MasterDataController::class, 'addLabel']);
                Route::delete('store-labels/{label}', [MasterDataController::class, 'deleteLabel']);
                Route::get('warehouses', [MasterDataController::class, 'warehouses']);
                Route::post('warehouses', [MasterDataController::class, 'saveWarehouse']);
                Route::put('warehouses/{warehouse}', [MasterDataController::class, 'saveWarehouse']);
                Route::get('ship-warehouse-labels', [MasterDataController::class, 'shipWarehouses']);
                Route::post('ship-warehouse-labels', [MasterDataController::class, 'saveShipWarehouse']);
                Route::put('ship-warehouse-labels/{label}', [MasterDataController::class, 'saveShipWarehouse']);
                Route::delete('ship-warehouse-labels/{label}', [MasterDataController::class, 'deleteShipWarehouse']);
            });
            Route::middleware('permission:admin.settings')->group(function () {
                Route::get('settings', [SettingController::class, 'show']);
                Route::put('settings', [SettingController::class, 'update']);
            });
        });
    });
});
