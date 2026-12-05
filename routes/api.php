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

/*
 * 接口路由，前缀 /api（在 routes/web.php 里挂到 web 中间件组下：同域 Session + CSRF）。
 * 中间件说明：
 * - auth：必须登录；active：账号被停用就立即退出（EnsureActiveUser）；
 * - pwd.changed：还没改初始密码时只能用登录、退出、改密码几个接口（EnsurePasswordChanged）；
 * - permission:xxx：要有这个权限点（spatie；系统管理员通过 Gate::before 全部通过）；
 * - admin:功能名：只有持有「系统管理员」角色的人能用，不看权限点（EnsureSystemAdmin）。
 * 店铺、仓库的数据范围不在路由上控制，由各控制器经 DataScope 过滤。
 */

// 登录：每个 IP 每分钟最多 20 次
Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:20,1');

Route::middleware(['auth', 'active'])->group(function () {
    // 改密码之前也能用：当前用户信息、退出、改密码
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::post('auth/password', [AuthController::class, 'changePassword']);

    // 以下接口都要先改过初始密码
    Route::middleware('pwd.changed')->group(function () {
        // 页面下拉选项（可见店铺、仓库等）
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

        // 订单与出库明细、待补录（第二批页面）
        Route::get('orders', [OrderController::class, 'index'])->middleware('permission:orders.view');
        Route::get('orders/export', [OrderController::class, 'export'])->middleware('permission:orders.export');
        Route::get('orders/{line}', [OrderController::class, 'show'])->middleware('permission:orders.view')->whereNumber('line');
        Route::get('pending-amounts', [OrderController::class, 'pending'])->middleware('permission:orders.fill_amount');
        Route::put('ship-lines/{line}/amounts', [OrderController::class, 'fillAmounts'])->middleware('permission:orders.fill_amount');

        // 导入中心：权限按文件种类在 ImportService 里判断（import.shipping / import.inventory / products.manage）
        Route::get('imports', [ImportController::class, 'index'])
            ->middleware('permission:import.shipping|import.inventory|products.manage|batches.view_all');
        Route::post('imports', [ImportController::class, 'store']);
        Route::get('imports/{batch}', [ImportController::class, 'show']);
        Route::get('imports/{batch}/rows', [ImportController::class, 'rows']);
        Route::get('imports/{batch}/failures', [ImportController::class, 'failures']);
        Route::get('imports/{batch}/file', [ImportController::class, 'file']);
        Route::post('imports/{batch}/preview', [ImportController::class, 'preview']);
        Route::post('imports/{batch}/commit', [ImportController::class, 'commit']);
        Route::delete('imports/{batch}', [ImportController::class, 'discard']);

        // 商品清单（需求说明 v1.12 3.1）：查看要 products.view；新增、编辑、传图、下载导入模板要 products.manage；
        // 只改上架日期要 products.launch_date 或 products.manage（D-上架日期）
        Route::get('products', [ProductController::class, 'index'])->middleware('permission:products.view');
        Route::get('products/template', [ProductController::class, 'template'])->middleware('permission:products.manage');
        Route::get('products/{product}', [ProductController::class, 'show'])->middleware('permission:products.view');
        Route::get('products/{product}/image', [ProductController::class, 'image'])->middleware('permission:products.view');
        Route::post('products', [ProductController::class, 'store'])->middleware('permission:products.manage');
        Route::put('products/{product}', [ProductController::class, 'update'])->middleware('permission:products.manage');
        Route::post('products/{product}/image', [ProductController::class, 'uploadImage'])->middleware('permission:products.manage');
        Route::put('products/{product}/launch-date', [ProductController::class, 'launchDate'])
            ->middleware('permission:products.launch_date|products.manage');

        // 汇率：维护要 admin.fx；有 orders.amount 的人也能查看
        Route::get('fx-rates', [FxController::class, 'index'])->middleware('permission:admin.fx|orders.amount');
        Route::post('fx-rates', [FxController::class, 'store'])->middleware('permission:admin.fx');
        Route::delete('fx-rates/{rate}', [FxController::class, 'destroy'])->middleware('permission:admin.fx');

        // 操作日志
        Route::get('audit-logs', [AuditController::class, 'index'])->middleware('permission:audit.view');

        // 系统管理：用户、角色、主数据、系统参数
        Route::prefix('admin')->group(function () {
            // 用户与数据授权（保护规则见 UserController）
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
            // 店铺与平台写法、仓库、发货表仓库写法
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
            // 系统参数（第三批页面）
            Route::middleware('permission:admin.settings')->group(function () {
                Route::get('settings', [SettingController::class, 'show']);
                Route::put('settings', [SettingController::class, 'update']);
            });
        });
    });
});
