<?php

namespace App\Services\Import;

use App\Jobs\ProcessImport;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\Audit;
use App\Services\DataScope;
use App\Support\ExcelDate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * 导入流程：上传 → 预览 → 确认入库。
 * 小文件当场处理；超过 IMPORT_SYNC_MAX_BYTES 的文件交给后台队列（ProcessImport）。
 * 确认入库时按当时的库重新校验（v1.10，需求说明 3.2 流程第 4 步）：目前商品清单已按此实现——
 * 结果和预览不同就不入库，批次留在「已预览」（待确认），summary.changed_on_commit 标记提示用户核对后再确认。
 * 发货表、库存表的重新校验和撤销功能的去掉，在第一批 ②③ 按需求说明当前确认版本调整（D-无撤销）。
 */
class ImportService
{
    /** 每种导入需要的权限 */
    public const KIND_PERMISSION = [
        ImportBatch::KIND_SHIPPING => 'import.shipping',
        ImportBatch::KIND_INVENTORY => 'import.inventory',
        ImportBatch::KIND_PRODUCTS => 'products.manage',
    ];

    /** 能不能导入这种文件：发货表要 import.shipping，库存表要 import.inventory，商品清单要 products.manage。 */
    public function canImport(User $user, string $kind): bool
    {
        $perm = self::KIND_PERMISSION[$kind] ?? null;

        return $perm !== null && $user->can($perm);
    }

    /** 能不能看这个批次：自己上传的，或有 batches.view_all。 */
    public function canView(User $user, ImportBatch $batch): bool
    {
        return $batch->user_id === $user->id || $user->can('batches.view_all');
    }

    /**
     * 能不能撤销这个批次（v0.1.0）：自己上传且仍有导入权限，或有 batches.revoke_all。
     * v1 起 batches.revoke_all 已从权限点清单去掉，只有系统管理员通过 Gate::before 能撤销别人的；恢复导入时整个撤销功能去掉。
     */
    public function canRevoke(User $user, ImportBatch $batch): bool
    {
        return $user->can('batches.revoke_all')
            || ($batch->user_id === $user->id && $this->canImport($user, $batch->kind));
    }

    /**
     * 保存上传的文件，生成一条导入记录。
     * 发货表、库存表：同一个文件已经完整入库过（没有失败行）时拒绝；上次有失败行则允许重传（v0.1.0 的做法，第一批 ② 按 K-同文件改）。
     * 商品清单不做同文件拦截（v1.11，知识库 03 #54、#59）：一模一样的文件可以再传，没变化的行显示「无变化」。
     */
    public function upload(User $user, string $kind, UploadedFile $file): ImportBatch
    {
        if (! $this->canImport($user, $kind)) {
            throw new AuthorizationException('没有这类导入的权限');
        }
        $ext = strtolower($file->getClientOriginalExtension());
        if ($ext !== 'xlsx') {
            throw new ImportProblem($ext === 'xls' ? '这是旧版 .xls 文件，请在 Excel 或 WPS 里另存为 .xlsx 后再上传' : '只支持 .xlsx 文件');
        }
        $sha = hash_file('sha256', $file->getRealPath());
        $previous = $kind === ImportBatch::KIND_PRODUCTS ? null : ImportBatch::query()->where('kind', $kind)->where('file_sha256', $sha)
            ->where('status', 'committed')->latest('id')->first();
        if ($previous) {
            $c = $previous->summary['counts'] ?? [];
            $hadFailures = ($c['fail'] ?? 0) + ($c['denied'] ?? 0) + ($c['conflict'] ?? 0) > 0;
            if (! $hadFailures) {
                throw new ImportProblem(sprintf('这个文件已于 %s 完整导入（导入记录 #%d），不需要重复上传',
                    $previous->committed_at?->format('Y-m-d H:i'), $previous->id), 'duplicate_file', ['batch_id' => $previous->id]);
            }
        }
        $path = $file->storeAs('imports/'.now()->format('Y/m'), Str::uuid().'.xlsx', 'local');
        $options = [];
        if ($kind === ImportBatch::KIND_INVENTORY) {
            $guess = ExcelDate::guessFromFilename($file->getClientOriginalName());
            $options['as_of_date'] = ($guess ?? now())->format('Y-m-d');
        }

        $batch = ImportBatch::query()->create([
            'kind' => $kind,
            'status' => 'uploaded',
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 250),
            'stored_path' => $path,
            'file_sha256' => $sha,
            'file_size' => $file->getSize(),
            'options' => $options,
            'user_id' => $user->id,
            'summary' => $previous ? ['reupload_of' => $previous->id] : null,
        ]);
        Audit::log('上传导入文件', $batch->kindName().' #'.$batch->id, $batch->original_name, $user->id);

        return $batch;
    }

    /**
     * 预览：解析文件、逐行比对，不写业务数据。
     *
     * @param  array<string, mixed>  $options  sheets（发货表业务页）、sheet、as_of_date（库存日期）
     */
    public function preview(ImportBatch $batch, array $options = []): ImportBatch
    {
        $this->assertStatus($batch, ['uploaded', 'previewed', 'failed']);
        $merged = array_merge($batch->options ?? [], array_filter($options, fn ($v) => $v !== null));
        $batch->forceFill(['options' => $merged, 'status' => 'previewing', 'progress' => 0, 'error' => null])->save();

        return $this->dispatch($batch, 'preview');
    }

    /** 确认入库：只有「已预览」的批次能入库，状态改成「入库中」后执行（小文件当场、大文件交给后台任务）。 */
    public function commit(ImportBatch $batch): ImportBatch
    {
        $this->assertStatus($batch, ['previewed']);
        $batch->forceFill(['status' => 'committing', 'progress' => 0, 'error' => null])->save();

        return $this->dispatch($batch, 'commit');
    }

    /** 实际执行（同步调用或在队列里调用） */
    public function execute(ImportBatch $batch, string $phase): void
    {
        $write = $phase === 'commit';
        $user = $batch->user;
        try {
            $run = function () use ($batch, $user, $write) {
                return match ($batch->kind) {
                    ImportBatch::KIND_SHIPPING => app(ShippingImporter::class)->run($batch, DataScope::for($user), $write,
                        function (int $rows) use ($batch) {
                            $batch->forceFill(['progress' => min(99, (int) ($rows / 1000))])->saveQuietly();
                        }),
                    ImportBatch::KIND_INVENTORY => app(InventoryImporter::class)->run($batch, $write),
                    ImportBatch::KIND_PRODUCTS => app(ProductImporter::class)->run($batch, $write),
                    default => throw new ImportProblem('未知的导入类型：'.$batch->kind),
                };
            };
            // 同一类导入的入库串行执行，避免两个人同时导入相同订单
            $lock = $write ? Cache::lock('import-commit:'.$batch->kind, 1800) : null;
            $lock?->block(120);
            try {
                $summary = $run();
            } finally {
                $lock?->release();
            }
            if ($batch->summary['reupload_of'] ?? null) {
                $summary['reupload_of'] = $batch->summary['reupload_of'];
            }
            if ($write && ($summary['changed'] ?? false)) {
                // 预览后库里的数据变了：这次不入库，按最新结果刷新预览，回到「已预览」等用户核对后再确认
                unset($summary['changed']);
                $batch->forceFill(['summary' => $summary + ['changed_on_commit' => true], 'status' => 'previewed', 'progress' => 100])->save();

                return;
            }
            $batch->forceFill([
                'summary' => $summary,
                'status' => $write ? 'committed' : 'previewed',
                'progress' => 100,
                'committed_at' => $write ? now() : null,
            ])->save();
            if ($write) {
                Audit::log('导入入库', $batch->kindName().' #'.$batch->id, $this->describe($batch), $batch->user_id);
            }
        } catch (ImportProblem $e) {
            // 入库失败时回到「已预览」，保留预览结果并显示原因
            $batch->forceFill(['status' => $write ? 'previewed' : 'failed', 'error' => $e->getMessage(), 'progress' => 0])->save();
        } catch (Throwable $e) {
            report($e);
            $batch->forceFill(['status' => $write ? 'previewed' : 'failed',
                'error' => '处理出错：'.Str::limit($e->getMessage(), 500), 'progress' => 0])->save();
        }
    }

    /**
     * 撤销已入库的批次（v0.1.0；v1 起不做撤销）：按导入时记下的修改前的值恢复，状态改成「已撤销」并记操作日志。
     * 和入库共用同一把锁，避免撤销和别的入库同时进行。
     */
    public function revoke(ImportBatch $batch, User $user): array
    {
        if (! $this->canRevoke($user, $batch)) {
            throw new AuthorizationException('只能撤销自己的导入，或需要「撤销任何人的导入」权限');
        }
        $this->assertStatus($batch, ['committed']);
        if ($batch->kind === ImportBatch::KIND_PRODUCTS) {
            throw new ImportProblem('商品清单导入不能撤销：要改回原值请到商品清单页面编辑', 'revoke_blocked');
        }
        $result = Cache::lock('import-commit:'.$batch->kind, 600)->block(60, fn () => match ($batch->kind) {
            ImportBatch::KIND_SHIPPING => app(ShippingImporter::class)->revoke($batch),
            ImportBatch::KIND_INVENTORY => app(InventoryImporter::class)->revoke($batch),
            default => throw new ImportProblem('未知的导入类型：'.$batch->kind),
        });
        $batch->forceFill(['status' => 'revoked', 'revoked_at' => now(), 'revoked_by' => $user->id])->save();
        Audit::log('撤销导入', $batch->kindName().' #'.$batch->id, json_encode($result, JSON_UNESCAPED_UNICODE), $user->id);

        return $result;
    }

    /**
     * 放弃未入库的上传：删除上传的文件和预览结果，批次状态改成「已放弃」，记操作日志（谁放弃的、批次号、文件名、上传人；需求说明 v1.11 3.5）。
     */
    public function discard(ImportBatch $batch, ?User $by = null): void
    {
        $this->assertStatus($batch, ['uploaded', 'previewed', 'failed']);
        Storage::disk('local')->delete($batch->stored_path);
        $batch->rows()->delete();
        $batch->forceFill(['status' => 'discarded'])->save();
        Audit::log('放弃导入', $batch->kindName().' #'.$batch->id,
            $batch->original_name.'（上传人：'.($batch->user->name ?? $batch->user_id).'）', $by?->id);
    }

    /**
     * 生成失败文件（D-失败文件）写到 path：原表格式，只含失败行，最后加「失败原因」列。目前商品清单支持；
     * 发货表、库存表的失败文件在第一批 ②③ 做。
     */
    public function writeFailureFile(ImportBatch $batch, string $path): void
    {
        match ($batch->kind) {
            ImportBatch::KIND_PRODUCTS => app(ProductImporter::class)->writeFailureFile($batch, $path),
            default => throw new ImportProblem('这类导入还不能下载失败文件'),
        };
    }

    /** 后台任务是否在运行：最近 2 分钟内有心跳（AppServiceProvider 里每轮循环更新）就算在运行。 */
    public function queueAlive(): bool
    {
        $beat = Cache::get('queue:heartbeat');

        return $beat !== null && now()->diffInSeconds($beat, true) < 120;
    }

    /** 执行预览或入库：文件不超过 meridian.import_sync_max_bytes（默认 3 MB），或队列是同步模式时当场执行；否则交给后台任务 ProcessImport。 */
    private function dispatch(ImportBatch $batch, string $phase): ImportBatch
    {
        $max = (int) config('meridian.import_sync_max_bytes', 3 * 1024 * 1024);
        if ($batch->file_size <= $max || config('queue.default') === 'sync') {
            $this->execute($batch, $phase);
        } else {
            ProcessImport::dispatch($batch->id, $phase);
        }

        return $batch->refresh();
    }

    /**
     * 批次当前状态不在允许的范围内时报错（多半是页面没刷新，比如别的窗口已经入库了）。
     *
     * @param  array<int, string>  $allowed
     */
    private function assertStatus(ImportBatch $batch, array $allowed): void
    {
        if (! in_array($batch->status, $allowed, true)) {
            throw new ImportProblem('当前状态（'.$batch->status.'）不能执行这个操作，请刷新页面', 'bad_status');
        }
    }

    /** 入库统计拼成一行文字（文件名：各状态行数），写进操作日志。 */
    private function describe(ImportBatch $batch): string
    {
        $s = $batch->summary ?? [];
        $c = $s['counts'] ?? [];

        return $batch->original_name.'：'.collect($c)->map(fn ($v, $k) => "$k=$v")->implode('，');
    }
}
