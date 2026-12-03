<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ImportBatch;
use App\Services\Import\ImportService;
use App\Services\Import\ProductImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** 导入中心：发货情况表、可用库存表、商品清单 */
class ImportController extends Controller
{
    public function __construct(private readonly ImportService $imports) {}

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

    public function show(Request $request, ImportBatch $batch): JsonResponse
    {
        $this->authorizeView($request, $batch);

        return response()->json($this->present($batch, $request->user(), true));
    }

    public function rows(Request $request, ImportBatch $batch): JsonResponse
    {
        $this->authorizeView($request, $batch);
        $q = $batch->rows()->orderBy('id');
        if ($status = $request->input('status')) {
            $q->whereIn('status', (array) $status);
        }
        if ($kw = trim((string) $request->input('q'))) {
            $q->where(fn ($w) => $w->where('ref', 'like', "%{$kw}%")->orWhere('message', 'like', "%{$kw}%"));
        }
        $page = $q->paginate(min(200, max(10, (int) $request->input('per_page', 50))));

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => $r->only(['id', 'sheet', 'row_no', 'status', 'field', 'message', 'ref'])),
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
            $w->addRow(Row::fromValues(ProductImporter::TEMPLATE_HEADERS));
            foreach ($skus as $sku) {
                $w->addRow(Row::fromValues([$sku]));
            }
            $w->close();
        }, '待建档SKU_导入记录'.$batch->id.'.xlsx');
    }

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

    public function commit(Request $request, ImportBatch $batch): JsonResponse
    {
        $this->authorizeOwnerAction($request, $batch);

        return response()->json($this->present($this->imports->commit($batch), $request->user(), true));
    }

    public function revoke(Request $request, ImportBatch $batch): JsonResponse
    {
        $result = $this->imports->revoke($batch, $request->user());

        return response()->json(['result' => $result] + $this->present($batch->refresh(), $request->user(), true));
    }

    public function discard(Request $request, ImportBatch $batch): JsonResponse
    {
        $this->authorizeOwnerAction($request, $batch);
        $this->imports->discard($batch);

        return response()->json(['ok' => true]);
    }

    private function authorizeView(Request $request, ImportBatch $batch): void
    {
        abort_unless($this->imports->canView($request->user(), $batch), 403, '只能查看自己的导入记录');
    }

    private function authorizeOwnerAction(Request $request, ImportBatch $batch): void
    {
        abort_unless($batch->user_id === $request->user()->id && $this->imports->canImport($request->user(), $batch->kind),
            403, '只能操作自己上传的文件');
    }

    /** @return array<string, mixed> */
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
