<?php

namespace App\Http\Middleware;

use App\Support\Permissions;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 只有系统管理员能用的功能（如角色与权限）。按是否持有「系统管理员」角色判断，不看权限点，
 * 所以这类功能不会因为给别的角色勾了某个权限而放开。
 */
class EnsureSystemAdmin
{
    /** 不是系统管理员就抛 403，提示里带上功能名（路由上写作 admin:角色与权限）。 */
    public function handle(Request $request, Closure $next, string $feature = '这个功能'): Response
    {
        if (! $request->user()?->hasRole(Permissions::ROLE_ADMIN)) {
            throw new AuthorizationException("只有系统管理员才能查看和修改{$feature}");
        }

        return $next($request);
    }
}
