<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 首次登录或密码被重置后，改密码之前不能使用其他功能 */
class EnsurePasswordChanged
{
    /** 账号带「必须修改密码」标记时，除改密码、退出等少数接口外一律返回 403（reason = must_change_password），页面据此跳到改密码页。 */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password) {
            return response()->json(['message' => '请先修改初始密码', 'reason' => 'must_change_password'], 403);
        }

        return $next($request);
    }
}
