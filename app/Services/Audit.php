<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;

/** 操作日志：登录、导入、撤销、授权变更、补录等 */
class Audit
{
    /**
     * 记一条操作日志。操作人默认取当前登录用户（命令行里执行时为空，可以传 userId 指定）；
     * 对象最多 200 字；命令行里执行时不记 IP。
     */
    public static function log(string $action, ?string $target = null, ?string $detail = null, ?int $userId = null): void
    {
        AuditLog::query()->create([
            'user_id' => $userId ?? Auth::id(),
            'action' => $action,
            'target' => $target !== null ? mb_substr($target, 0, 200) : null,
            'detail' => $detail,
            'ip' => app()->runningInConsole() ? null : Request::ip(),
        ]);
    }
}
