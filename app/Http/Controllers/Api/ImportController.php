<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ImportBatch;
use App\Services\Import\ImportService;
use App\Services\Product\ProductTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** 导入中心：发货情况表、可用库存表、商品清单 */
class ImportController extends Controller
{
    /** 注入导入服务（上传、预览、入库、撤销都在 ImportService 里）。 */
    public function __construct(private readonly ImportService $imports) {}

    /**
     * 导入记录列表：不含已放弃的；没有 batches.view_all 的人只看自己上传的。
     * 同时返回本人能导入哪几种文件（can），页面据此显示上传按钮。
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $q = ImportBatch::query()->with('user:id,name,username')->whereNotIn('status', ['discarded']);
        if (! $user->can('batches.view_all')) {
            $q->where('user_id', $user->id);
        }
        if ($kind = $request->input('kind')) {
            $q->where('kind', $kind);
        }
        if ($status = $request->input('status')) {
            $q->where('status', $status);
        }
        $page = $q->orderByDesc('id')->paginate(min(100, max(10, (int) $request->input('per_page', 20))));

        return response()->json([
            'data' => collect($page->items())->map(fn (ImportBatch $b) => $this->present($b, $user, false)),
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'can' => collect(ImportService::KIND_PERMISSION)->map(fn ($p, $kind) => $this->imports->canImport($user, $kind)),
        ]);
    }

    /** 上传文件并立刻解析出预览（发货表默认选全部业务页）。文件大小上限取配置 meridian.upload_max_kb。 */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'kind' => ['required', Rule::in(ImportBatch::KINDS)],
            'file' => 'required|file|max:'.config('meridian.upload_max_kb'),
        ], [], ['file' => '文件']);
        $batch = $this->imports->upload($request->user(), $request->input('kind'), $request->file('file'));
        // 上传后直接做一次预览（发货表默认选全部业务页）
        $batch = $this->imports->preview($batch);

        return response()->json($this->present($batch, $request->user(), true), 201);
    }

    /** 一个导入批次的详情（含预览统计和各页情况）。只能看自己的，或有 batches.view_all。 */
    public function show(Request $request, ImportBatch $batch): JsonResponse
    {
        $this->authorizeView($request, $batch);

        return response()->json($this->present($batch, $request->user(), true));
    }

    /** 批次里的逐行结果（商品清单每行都有，发货表、库存表是问题行），可按状态和关键字筛选、分页；counts 是各状态的行数。 */
    public function rows(Request $request, ImportBatch $batch): JsonResponse
    {
        $this->authorizeView($request, $batch);
        $q = $batch->rows();
        // problems_first：失败、冲突、无权限的行排在前面（预览默认先显示问题行，需求说明 2.4「导入流程」）
        if ($request->boolean('problems_first')) {
            $q->orderByRaw("status IN ('fail', 'conflict', 'denied') DESC");
        }
        $q->orderBy('id');
        if ($status = $request->input('status')) {
            $q->whereIn('status', (array) $status);
        }
        if ($kw = trim((string) $request->input('q'))) {
            $q->where(fn ($w) => $w->where('ref', 'like', "%{$kw}%")->orWhere('message', 'like', "%{$kw}%"));
        }
        $page = $q->paginate(min(200, max(10, (int) $request->input('per_page', 50))));

        return response()->json([
            // data 里是每行的补充信息（商品清单：所属主 SKU）
            'data' => collect($page->items())->map(fn ($r) => $r->only(['id', 'sheet', 'row_no', 'status', 'field', 'message', 'ref', 'data'])),
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'counts' => $batch->rows()->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    /** 把预览里「不在商品清单」的 SKU 导出成商品清单模板，补好资料后在商品页导入 */
    public function missingSkus(Request $request, ImportBatch $batch): StreamedResponse
    {
        $this->authorizeView($request, $batch);
        $skus = array_map(fn ($x) => $x['value'], $batch->summary['missing_skus'] ?? []);

        return response()->streamDownload(function () use ($skus) {
            $w = new Writer;
            $w->openToFile('php://output');
            $w->addRow(Row::fromValues(ProductTemplate::headers()));
            foreach ($skus as $sku) {
                $w->addRow(Row::fromValues([$sku]));
            }
            $w->close();
        }, '待建档SKU_导入记录'.$batch->id.'.xlsx');
    }

    /**
     * 下载失败文件（D-失败文件）：原表格式，只含失败行，最后加「失败原因」列。能看这个批次的人就能下载
     * （目前只有商品清单，没有客户资料；发货表的失败文件含客户资料，第一批 ② 按 3.2 另加权限判断）。
     */
    public function failures(Request $request, ImportBatch $batch): BinaryFileResponse
    {
        $this->authorizeView($request, $batch);
        abort_unless(in_array($batch->status, ['previewed', 'committed'], true) && ($batch->summary['counts']['fail'] ?? 0) > 0, 404, '这个批次没有失败行');
        $path = tempnam(sys_get_temp_dir(), 'fail');
        $this->imports->writeFailureFile($batch, $path);
        $base = pathinfo($batch->original_name, PATHINFO_FILENAME);

        return response()->download($path, "失败行_{$base}_导入记录{$batch->id}.xlsx")->deleteFileAfterSend();
    }

    /** 重新预览：换选业务页（发货表）、工作表或库存日期（库存表）后再解析一次。只有上传人能操作。 */
    public function preview(Request $request, ImportBatch $batch): JsonResponse
    {
        $this->authorizeOwnerAction($request, $batch);
        $data = $request->validate([
            'sheets' => 'nullable|array', 'sheets.*' => 'string|max:100',
            'sheet' => 'nullable|string|max:100',
            'as_of_date' => 'nullable|date',
        ]);

        return response()->json($this->present($this->imports->preview($batch, $data), $request->user(), true));
    }

    /** 确认入库：把预览通过的行写进库里（大文件交给后台任务）。只有上传人能操作。 */
    public function commit(Request $request, ImportBatch $batch): JsonResponse
    {
        $this->authorizeOwnerAction($request, $batch);

        return response()->json($this->present($this->imports->commit($batch), $request->user(), true));
    }

    /** 撤销已入库的批次（v0.1.0 的功能；v1 起不做撤销，恢复导入时去掉）。权限判断在 ImportService::canRevoke。 */
    public function revoke(Request $request, ImportBatch $batch): JsonResponse
    {
        $result = $this->imports->revoke($batch, $request->user());

        return response()->json(['result' => $result] + $this->present($batch->refresh(), $request->user(), true));
    }

    /** 放弃一个还没入库的批次，删掉上传的文件和预览结果。只有上传人能操作。 */
    public function discard(Request $request, ImportBatch $batch): JsonResponse
    {
        $this->authorizeOwnerAction($request, $batch);
        $this->imports->discard($batch, $request->user());

        return response()->json(['ok' => true]);
    }

    /** 能不能看这个批次：自己上传的，或有 batches.view_all。不能看就 403。 */
    private function authorizeView(Request $request, ImportBatch $batch): void
    {
        abort_unless($this->imports->canView($request->user(), $batch), 403, '只能查看自己的导入记录');
    }

    /** 预览、入库、放弃只能由上传人自己做，且本人仍有这种文件的导入权限；否则 403。 */
    private function authorizeOwnerAction(Request $request, ImportBatch $batch): void
    {
        abort_unless($batch->user_id === $request->user()->id && $this->imports->canImport($request->user(), $batch->kind),
            403, '只能操作自己上传的文件');
    }

    /**
     * 批次在接口里的返回格式；full = true 时再带上导入选项、各页信息和预览统计。
     *
     * @return array<string, mixed>
     */
    private function present(ImportBatch $b, $user, bool $full): array
    {
        $out = [
            'id' => $b->id,
            'kind' => $b->kind,
            'kind_name' => $b->kindName(),
            'status' => $b->status,
            'original_name' => $b->original_name,
            'file_size' => $b->file_size,
            'progress' => $b->progress,
            'error' => $b->error,
            'user' => $b->user ? ['id' => $b->user->id, 'name' => $b->user->name] : null,
            'created_at' => $b->created_at?->format('Y-m-d H:i'),
            'committed_at' => $b->committed_at?->format('Y-m-d H:i'),
            'revoked_at' => $b->revoked_at?->format('Y-m-d H:i'),
            'counts' => $b->summary['counts'] ?? null,
            'can_revoke' => $b->status === 'committed' && $this->imports->canRevoke($user, $b),
            'is_owner' => $b->user_id === $user->id,
        ];
        if ($full) {
            $out += ['options' => $b->options, 'sheets' => $b->sheets, 'summary' => $b->summary];
        }

        return $out;
    }
}
