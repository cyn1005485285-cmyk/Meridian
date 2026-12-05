<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 操作日志查询（权限点 audit.view）：按动作、操作人、关键字筛选，每页 50 条，最新的在前。 */
class AuditController extends Controller
{
    /** 操作日志列表。q 同时匹配「对象」和「详情」；返回的 actions 是库里出现过的全部动作，给页面做筛选下拉。 */
    public function index(Request $request): JsonResponse
    {
        $q = AuditLog::query()->with('user:id,name,username')->orderByDesc('id');
        if ($a = $request->input('action')) {
            $q->where('action', $a);
        }
        if ($u = $request->input('user_id')) {
            $q->where('user_id', $u);
        }
        if ($kw = trim((string) $request->input('q'))) {
            $q->where(fn ($w) => $w->where('target', 'like', "%{$kw}%")->orWhere('detail', 'like', "%{$kw}%"));
        }
        $page = $q->paginate(50);

        return response()->json([
            'data' => collect($page->items())->map(fn ($l) => [
                'id' => $l->id, 'at' => $l->created_at?->format('Y-m-d H:i:s'), 'user' => $l->user?->name,
                'action' => $l->action, 'target' => $l->target, 'detail' => $l->detail, 'ip' => $l->ip,
            ]),
            'total' => $page->total(), 'page' => $page->currentPage(),
            'actions' => AuditLog::query()->distinct()->orderBy('action')->pluck('action'),
        ]);
    }
}
