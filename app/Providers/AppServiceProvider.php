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

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SettingsService::class);
        $this->app->bind(StockProvider::class, ManualUploadProvider::class);
    }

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
