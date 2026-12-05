<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\Import\ImportProgress;
use App\Services\Import\ImportService;
use App\Services\Import\ShippingImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * 导入中心（需求说明 v1.13 3.2～3.5）：发货情况表、可用库存表、商品清单的上传、预览、确认入库、放弃，
 * 以及「导入记录」列表、批次详情、问题行、失败文件和原文件下载。不做撤销（D-无撤销）。
 */
class ImportController extends Controller
{
    /** 注入导入服务（上传、预览、入库、放弃、权限判断都在 ImportService 里）。 */
    public function __construct(private readonly ImportService $imports) {}

    /**
     * 导入记录列表（3.5）：不含已放弃的；没有 batches.view_all 的人只看自己上传的。
     * 入口权限（任一导入权限或 batches.view_all）在路由上判断，和菜单一致（测试 9f319e1 轻微 2）。
     * 筛选：类型、上传人（有 batches.view_all 才有）、上传日期范围、只看有问题的批次（有失败、无权限或冲突的行）。
     * 同时返回本人能导入哪几种文件（can）和上传人选项（users）。
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->validate([
            'kind' => ['nullable', Rule::in(ImportBatch::KINDS)], 'user_id' => 'nullable|integer',
            'from' => 'nullable|date', 'to' => 'nullable|date', 'status' => 'nullable|string|max:20',
        ]);
        $base = ImportBatch::query()->whereNotIn('status', ['discarded']);
        if (! $user->can('batches.view_all')) {
            $base->where('user_id', $user->id);
        }
        $q = (clone $base)->with('user:id,name');
        if ($kind = $request->input('kind')) {
            $q->where('kind', $kind);
        }
        if ($status = $request->input('status')) {
            $q->where('status', $status);
        }
        if ($uid = $request->input('user_id')) {
            $q->where('user_id', $uid);
        }
        if ($from = $request->input('from')) {
            $q->whereDate('created_at', '>=', $from);
        }
        if ($to = $request->input('to')) {
            $q->whereDate('created_at', '<=', $to);
        }
        if ($request->boolean('problems')) {
            $q->whereRaw("COALESCE(JSON_EXTRACT(summary, '$.counts.fail'), 0) + COALESCE(JSON_EXTRACT(summary, '$.counts.denied'), 0)"
                ." + COALESCE(JSON_EXTRACT(summary, '$.counts.conflict'), 0) > 0");
        }
        $page = $q->orderByDesc('id')->paginate(min(100, max(10, (int) $request->input('per_page', 20))));
        $users = $user->can('batches.view_all')
            ? User::query()->whereIn('id', (clone $base)->select('user_id')->distinct())->orderBy('name')->get(['id', 'name'])
            : collect([['id' => $user->id, 'name' => $user->name]]);

        return response()->json([
            'data' => collect($page->items())->map(fn (ImportBatch $b) => $this->present($b, $user, false)),
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'users' => $users,
            'can' => collect(ImportService::KIND_PERMISSION)->map(fn ($p, $kind) => $this->imports->canImport($user, $kind)),
        ]);
    }

    /**
     * 上传文件并立刻解析出预览（发货表默认选全部业务页）。文件大小上限取配置 meridian.upload_max_kb（默认 50MB，需求说明 3.2），
     * 超过时提示「单个文件不超过 50MB」。同一个文件已入库或还没入库时，返回 422 和提示（K-同文件）。
     */
    public function store(Request $request): JsonResponse
    {
        $maxKb = (int) config('meridian.upload_max_kb');
        $request->validate([
            'kind' => ['required', Rule::in(ImportBatch::KINDS)],
            'file' => 'required|file|max:'.$maxKb,
        ], ['file.max' => '单个文件不超过 '.round($maxKb / 1024).'MB'], ['file' => '文件']);
        $batch = $this->imports->upload($request->user(), $request->input('kind'), $request->file('file'));
        $batch = $this->imports->preview($batch);

        return response()->json($this->present($batch, $request->user(), true), 201);
    }

    /** 一个导入批次的详情（含预览统计和各页情况）。只能看自己的，或有 batches.view_all。 */
    public function show(Request $request, ImportBatch $batch): JsonResponse
    {
        $this->authorizeView($request, $batch);

        return response()->json($this->present($batch, $request->user(), true));
    }

    /**
     * 批次里的逐行结果，可按状态、所在页、店铺、关键字筛选，分页；counts 是各状态的行数。
     * 发货表预览：每行都有（3.2「预览页面」）；入库后只留失败、无权限、冲突的行（3.5「问题行」）。
     * problems_first 时失败、冲突、无权限的行排在前面。没有 orders.amount 的人不返回成本、单价（K-权限）。
     */
    public function rows(Request $request, ImportBatch $batch): JsonResponse
    {
        $this->authorizeView($request, $batch);
        $q = $batch->rows();
        if ($request->boolean('problems_first')) {
            if ($batch->kind === ImportBatch::KIND_PRODUCTS) {
                $q->orderByRaw("status IN ('fail', 'conflict', 'denied') DESC");
            } else {
                $q->orderBy('sort_key');
            }
        }
        $q->orderBy('id');
        if ($status = $request->input('status')) {
            $q->whereIn('status', (array) $status);
        }
        if ($sheet = $request->input('sheet')) {
            $q->where('sheet', $sheet);
        }
        if ($store = $request->input('store')) {
            $q->where('store', $store);
        }
        if ($kw = trim((string) $request->input('q'))) {
            $q->where(fn ($w) => $w->where('ref', 'like', "%{$kw}%")->orWhere('message', 'like', "%{$kw}%"));
        }
        $page = $q->paginate(min(200, max(10, (int) $request->input('per_page', 50))));
        $amount = $request->user()->can('orders.amount');

        return response()->json([
            'data' => collect($page->items())->map(function ($r) use ($amount) {
                $out = $r->only(['id', 'sheet', 'row_no', 'status', 'store', 'field', 'message', 'ref', 'data']);
                if (! $amount && is_array($out['data'])) {
                    unset($out['data']['cost'], $out['data']['price']);
                }

                return $out;
            }),
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'counts' => $batch->rows()->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    /**
     * 下载失败文件（D-失败文件）：原表格式，只含问题行，最后加「失败原因」列。
     * 发货表的失败文件含客户资料，只有上传人本人和有 orders.customer 的人能下载（3.2）。
     */
    public function failures(Request $request, ImportBatch $batch): BinaryFileResponse
    {
        $this->authorizeView($request, $batch);
        abort_unless($this->imports->canDownloadFailures($request->user(), $batch), 403, '失败文件含客户资料，只有上传人本人和有「查看客户资料」权限的人能下载');
        abort_unless(in_array($batch->status, ['previewed', 'committed'], true) && $this->problemCount($batch) > 0, 404, '这个批次没有失败行');
        $path = tempnam(sys_get_temp_dir(), 'fail');
        $this->imports->writeFailureFile($batch, $path);
        $base = pathinfo($batch->original_name, PATHINFO_FILENAME);

        return response()->download($path, "失败行_{$base}_{$batch->batch_no}.xlsx")->deleteFileAfterSend();
    }

    /** 下载原文件（3.5 批次详情）：发货表原文件含客户资料，要 orders.customer；放弃的批次文件已删除。 */
    public function file(Request $request, ImportBatch $batch): BinaryFileResponse
    {
        $this->authorizeView($request, $batch);
        abort_unless($this->imports->canDownloadFile($request->user(), $batch), 403, '原文件含客户资料，要有「查看客户资料」权限才能下载');
        $disk = Storage::disk('local');
        abort_unless($batch->status !== 'discarded' && $disk->exists($batch->stored_path), 404, '原文件已删除');

        return response()->download($disk->path($batch->stored_path), $batch->original_name);
    }

    /** 重新预览：换选业务页（发货表）、工作表或库存日期（库存表）后再解析一次。只有上传人本人能操作。 */
    public function preview(Request $request, ImportBatch $batch): JsonResponse
    {
        $this->authorizeConfirm($request, $batch);
        $data = $request->validate([
            'sheets' => 'nullable|array', 'sheets.*' => 'string|max:100',
            'sheet' => 'nullable|string|max:100',
            'as_of_date' => 'nullable|date',
        ]);

        return response()->json($this->present($this->imports->preview($batch, $data), $request->user(), true));
    }

    /** 确认入库：按当时的库重新校验，和预览一致才入库（大文件交给后台任务）。只有上传人本人能操作（3.5）。 */
    public function commit(Request $request, ImportBatch $batch): JsonResponse
    {
        $this->authorizeConfirm($request, $batch);

        return response()->json($this->present($this->imports->commit($batch), $request->user(), true));
    }

    /** 放弃一个待确认或解析失败的批次，删掉上传的文件和预览结果。上传人本人和系统管理员能操作（3.5）。 */
    public function discard(Request $request, ImportBatch $batch): JsonResponse
    {
        $this->authorizeView($request, $batch);
        $user = $request->user();
        if (! $this->imports->canDiscard($user, $batch)) {
            abort_if(in_array($batch->status, ImportService::PROCESSING, true), 422, '这个批次还在处理中，等它变成「待确认」再放弃');
            abort(403, '只有上传人本人和系统管理员能放弃这次上传');
        }
        $this->imports->discard($batch, $user);

        return response()->json(['ok' => true]);
    }

    /** 能不能看这个批次：自己上传的，或有 batches.view_all。不能看就 403。 */
    private function authorizeView(Request $request, ImportBatch $batch): void
    {
        abort_unless($this->imports->canView($request->user(), $batch), 403, '只能查看自己的导入记录');
    }

    /** 重新预览、确认入库只能由上传人本人做，且本人仍有这种文件的导入权限；否则 403。 */
    private function authorizeConfirm(Request $request, ImportBatch $batch): void
    {
        abort_unless($this->imports->canConfirm($request->user(), $batch), 403, '只有上传人本人能继续确认这次上传');
    }

    /** 问题行数：发货表、库存表是失败 + 无权限 + 冲突，商品清单是失败。 */
    private function problemCount(ImportBatch $b): int
    {
        $c = $b->summary['counts'] ?? [];

        return (int) ($c['fail'] ?? 0) + (int) ($c['denied'] ?? 0) + (int) ($c['conflict'] ?? 0);
    }

    /**
     * 批次在接口里的返回格式；full = true 时再带上导入选项、各页信息和预览统计（不含内部用的指纹）。
     * can_* 是本人能做的操作（页面据此显示按钮）；处理中的进度取后台任务记的进度。
     *
     * @return array<string, mixed>
     */
    private function present(ImportBatch $b, User $user, bool $full): array
    {
        $processing = in_array($b->status, ImportService::PROCESSING, true);
        $hasFile = in_array($b->status, ['previewed', 'committed'], true);
        $out = [
            'id' => $b->id,
            'batch_no' => $b->batch_no,
            'kind' => $b->kind,
            'kind_name' => $b->kindName(),
            'status' => $b->status,
            'original_name' => $b->original_name,
            'sheets_selected' => $b->summary['sheets_selected'] ?? (isset($b->summary['sheet']) ? [$b->summary['sheet']] : []),
            'file_size' => $b->file_size,
            'progress' => $processing ? (ImportProgress::get($b->id) ?? $b->progress) : $b->progress,
            'error' => $b->error,
            'user' => $b->user ? ['id' => $b->user->id, 'name' => $b->user->name] : null,
            'created_at' => $b->created_at?->format('Y-m-d H:i'),
            'committed_at' => $b->committed_at?->format('Y-m-d H:i'),
            'rows' => $b->summary['rows'] ?? null,
            'counts' => $b->summary['counts'] ?? null,
            'problems' => $this->problemCount($b),
            'is_owner' => $b->user_id === $user->id,
            'can_confirm' => $b->status === 'previewed' && $this->imports->canConfirm($user, $b),
            'can_discard' => $this->imports->canDiscard($user, $b),
            'can_download_failures' => $hasFile && $this->problemCount($b) > 0 && $this->imports->canDownloadFailures($user, $b),
            'can_download_file' => $hasFile && $this->imports->canDownloadFile($user, $b),
        ];
        if ($full) {
            $summary = $b->summary;
            unset($summary['fingerprint']);
            $out += ['options' => $b->options, 'sheets' => $b->sheets, 'summary' => $summary,
                'problem_statuses' => $b->kind === ImportBatch::KIND_PRODUCTS ? ['fail'] : ShippingImporter::PROBLEM_STATUSES];
        }

        return $out;
    }
}
