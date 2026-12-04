<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** 被停用的账号立即退出登录 */
class EnsureActiveUser
{
    /** 每个请求都检查：登录中的账号如果已被停用，立刻退出登录并返回 401，页面会回到登录页。 */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && ! $user->is_active) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();

            return response()->json(['message' => '账号已停用，请联系管理员'], 401);
        }

        return $next($request);
    }
}
