<?php

use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsureSystemAdmin;
use App\Services\Import\ImportProblem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;

/*
 * 应用启动配置：路由文件、中间件别名、异常怎么返回给前端。
 */
return Application::configure(basePath: dirname(__DIR__))
    // 路由：页面和接口都在 web.php（接口在里面挂 /api 前缀），命令在 console.php，/up 是健康检查
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // 路由上用的中间件简称（含义见 routes/api.php 开头的说明）
        $middleware->alias([
            'permission' => PermissionMiddleware::class,
            'active' => EnsureActiveUser::class,
            'pwd.changed' => EnsurePasswordChanged::class,
            'admin' => EnsureSystemAdmin::class,
        ]);
        // 接口和页面同域，用 Session + CSRF（XSRF-TOKEN Cookie，前端 axios 自动带上）
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/login');
    })
    // 接口出错一律返回 JSON：导入的文件级问题 422 带原因；没有权限点 403 统一中文提示
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(fn (ImportProblem $e) => response()->json(
            ['message' => $e->getMessage(), 'reason' => $e->reason, 'details' => $e->details], 422));
        $exceptions->render(fn (UnauthorizedException $e) => response()->json(
            ['message' => '没有这个功能的权限，请联系管理员'], 403));
    })->create();
