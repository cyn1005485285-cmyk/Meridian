<?php

namespace App\Providers;

use App\Services\SettingsService;
use App\Services\Stock\ManualUploadProvider;
use App\Services\Stock\StockProvider;
use App\Support\Permissions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

/** 应用启动时的注册：系统参数服务、库存来源接口的实现、系统管理员全权限、后台任务心跳。 */
class AppServiceProvider extends ServiceProvider
{
    /** 注册服务：系统参数服务整个请求只建一个；库存来源接口 StockProvider 目前用手动上传的实现（以后对接三方海外仓时换成别的实现）。 */
    public function register(): void
    {
        $this->app->singleton(SettingsService::class);
        $this->app->bind(StockProvider::class, ManualUploadProvider::class);
    }

    /** 启动时设置：系统管理员通过 Gate::before 拥有全部权限；后台任务每轮循环更新一次心跳，页面据此判断后台任务是否在运行。 */
    public function boot(): void
    {
        // 系统管理员拥有全部权限（包括以后新增的权限点）
        Gate::before(fn ($user) => $user->hasRole(Permissions::ROLE_ADMIN) ? true : null);

        // 后台任务心跳：页面据此提示「后台任务没有运行」
        Queue::looping(function () {
            Cache::put('queue:heartbeat', now(), 300);
        });
    }
}
