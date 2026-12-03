<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 首次登录或密码被重置后，改密码之前不能使用其他功能 */
class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password) {
            return response()->json(['message' => '请先修改初始密码', 'reason' => 'must_change_password'], 403);
        }

        return $next($request);
    }
}
