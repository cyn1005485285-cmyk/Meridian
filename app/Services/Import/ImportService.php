<?php

namespace App\Services\Import;

use App\Jobs\ProcessImport;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\Audit;
use App\Services\DataScope;
use App\Support\ExcelDate;
use App\Support\Permissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * 导入流程（需求说明 v1.13 3.2、3.5）：上传 → 预览（待确认）→ 确认入库。
 * - 小文件当场处理；超过 meridian.import_sync_max_bytes 的文件交给后台队列（ProcessImport），按顺序排队，页面显示进度；
 * - 发货表、库存表：一模一样的文件已入库，或已上传还没入库（处理中、待确认）的，直接拦截（K-同文件，v1.10）；
 *   两份几乎同时传进来都没被拦住时，确认入库时再查一次，后来的一份自动放弃。商品清单不拦（v1.11）；
 * - 确认入库时按当时的库重新校验，结果和预览不同就不入库、刷新预览，summary.changed_on_commit 标记黄色提示；
 * - 继续确认只有上传人本人能做；放弃（待确认、解析失败的批次）上传人本人和系统管理员能做，记操作日志；
 * - 不做撤销（D-无撤销）。
 */
class ImportService
{
    /** 每种导入需要的权限 */
    public const KIND_PERMISSION = [
        ImportBatch::KIND_SHIPPING => 'import.shipping',
        ImportBatch::KIND_INVENTORY => 'import.inventory',
        ImportBatch::KIND_PRODUCTS => 'products.manage',
    ];

    /** 处理中（含排队）的状态：导入记录显示「处理中」，不能放弃。 */
    public const PROCESSING = ['uploaded', 'previewing', 'committing'];

    /** 能不能导入这种文件：发货表要 import.shipping，库存表要 import.inventory，商品清单要 products.manage。 */
    public function canImport(User $user, string $kind): bool
    {
        $perm = self::KIND_PERMISSION[$kind] ?? null;

        return $perm !== null && $user->can($perm);
    }

    /** 能不能看这个批次：自己上传的，或有 batches.view_all（3.5「数据范围」）。 */
    public function canView(User $user, ImportBatch $batch): bool
    {
        return $batch->user_id === $user->id || $user->can('batches.view_all');
    }

    /**
     * 能不能继续确认（重新选业务页、确认入库）：只有上传人本人，且仍有这种文件的导入权限
     * （行的状态和「无权限」都按上传人的店铺、仓库授权算，别人确认结果会变，3.5「待确认的批次」）。
     */
    public function canConfirm(User $user, ImportBatch $batch): bool
    {
        return $batch->user_id === $user->id && $this->canImport($user, $batch->kind);
    }

    /** 能不能放弃：上传人本人或系统管理员；只有待确认、解析失败的批次能放弃，处理中（含排队）的要等它变成待确认（3.5）。 */
    public function canDiscard(User $user, ImportBatch $batch): bool
    {
        return in_array($batch->status, ['previewed', 'failed'], true)
            && ($batch->user_id === $user->id || $user->hasRole(Permissions::ROLE_ADMIN));
    }

    /** 能不能下载失败文件：发货表的失败文件含客户资料，只有上传人本人和有 orders.customer 的人能下载（3.2）；其他种类能看批次就能下载。 */
    public function canDownloadFailures(User $user, ImportBatch $batch): bool
    {
        if (! $this->canView($user, $batch)) {
            return false;
        }

        return $batch->kind !== ImportBatch::KIND_SHIPPING || $batch->user_id === $user->id || $user->can('orders.customer');
    }

    /** 能不能下载原文件：发货表原文件含客户资料，要 orders.customer（3.5）；其他种类能看批次就能下载。 */
    public function canDownloadFile(User $user, ImportBatch $batch): bool
    {
        if (! $this->canView($user, $batch)) {
            return false;
        }

        return $batch->kind !== ImportBatch::KIND_SHIPPING || $user->can('orders.customer');
    }

    /**
     * 保存上传的文件，生成一条导入记录（带批次号）。发货表、库存表先查同一个文件（K-同文件），见 assertNotDuplicate。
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
        if ($kind !== ImportBatch::KIND_PRODUCTS) {
            $this->assertNotDuplicate($user, $kind, $sha);
        }
        $path = $file->storeAs('imports/'.now()->format('Y/m'), Str::uuid().'.xlsx', 'local');
        $options = [];
        if ($kind === ImportBatch::KIND_INVENTORY) {
            $guess = ExcelDate::guessFromFilename($file->getClientOriginalName());
            $options['as_of_date'] = ($guess ?? now())->format('Y-m-d');
        }
        $attrs = [
            'kind' => $kind,
            'status' => 'uploaded',
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 250),
            'stored_path' => $path,
            'file_sha256' => $sha,
            'file_size' => $file->getSize(),
            'options' => $options,
            'user_id' => $user->id,
        ];
        // 批次号当天顺序编号；两个人同一刻上传撞了号就重新取（batch_no 唯一）
        for ($try = 1; ; $try++) {
            try {
                $batch = ImportBatch::query()->create($attrs + ['batch_no' => $this->nextBatchNo()]);
                break;
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= 5) {
                    throw $e;
                }
            }
        }
        Audit::log('上传导入文件', $batch->kindName().' '.$batch->batch_no, $batch->original_name, $user->id);

        return $batch;
    }

    /**
     * 同一个文件（内容完全相同，按 SHA-256）的拦截（K-同文件，需求说明 3.2 流程第 1 步）：
     * - 已入库过 → 「这个文件已在 YYYY-MM-DD 由 某某 导入（批次号），一模一样的文件不能重复上传」；
     * - 已上传、还没入库（处理中或待确认）→ 自己传的让他回导入记录继续确认或先放弃；别人传的让他联系上传人。
     * 解析失败、已放弃的批次不拦。
     */
    private function assertNotDuplicate(User $user, string $kind, string $sha): void
    {
        $same = ImportBatch::query()->with('user:id,name')->where('kind', $kind)->where('file_sha256', $sha)
            ->whereIn('status', ['committed', 'previewed', ...self::PROCESSING])->orderByDesc('id')->get();
        $done = $same->firstWhere('status', 'committed');
        if ($done) {
            throw new ImportProblem(self::duplicateMessage($done), 'duplicate_file', ['batch_id' => $done->id, 'batch_no' => $done->batch_no]);
        }
        $pending = $same->first();
        if ($pending) {
            $at = $pending->created_at?->format('m-d H:i');
            $name = $pending->user->name ?? '其他人';
            $msg = $pending->user_id === $user->id
                ? "这个文件已在 {$at} 上传过（{$pending->batch_no}），还没入库。请到导入记录里打开这个批次继续确认；不要了先放弃再传"
                : "这个文件已在 {$at} 由 {$name} 上传（{$pending->batch_no}），还没入库，请联系 {$name} 处理";
            throw new ImportProblem($msg, 'pending_file', ['batch_id' => $pending->id, 'batch_no' => $pending->batch_no]);
        }
    }

    /** 已入库的同一个文件的提示（K-同文件）。 */
    public static function duplicateMessage(ImportBatch $done): string
    {
        return sprintf('这个文件已在 %s 由 %s 导入（%s），一模一样的文件不能重复上传',
            $done->committed_at?->format('Y-m-d'), $done->user->name ?? '其他人', $done->batch_no);
    }

    /** 下一个批次号：B + 今天（北京时间）+ 当天序号三位，如 B20261203-001（原型「导入记录」的写法）；超过 999 时位数自动变多。 */
    private function nextBatchNo(): string
    {
        $prefix = 'B'.now()->format('Ymd').'-';
        $max = (int) ImportBatch::query()->where('batch_no', 'like', $prefix.'%')
            ->selectRaw('MAX(CAST(SUBSTRING(batch_no, ?) AS UNSIGNED)) AS n', [strlen($prefix) + 1])->value('n');

        return sprintf('%s%03d', $prefix, $max + 1);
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

    /**
     * 确认入库：只有「待确认」的批次能入库，状态改成「入库中」后执行（小文件当场、大文件交给后台任务）。
     * 当场执行时发现同一个文件已被别人先入库（这一份已自动放弃），直接报 K-同文件 的提示。
     */
    public function commit(ImportBatch $batch): ImportBatch
    {
        $this->assertStatus($batch, ['previewed']);
        $batch->forceFill(['status' => 'committing', 'progress' => 0, 'error' => null])->save();
        $batch = $this->dispatch($batch, 'commit');
        if ($batch->status === 'discarded') {
            throw new ImportProblem((string) $batch->error, 'duplicate_file');
        }

        return $batch;
    }

    /**
     * 实际执行预览或入库（同步调用或在队列里调用）。同一类导入的入库串行执行（一次只执行一个），两个文件同时确认也不会重复入库。
     * 入库时先查一次同一个文件是否已被别的批次入库（两份几乎同时上传、都没被拦住的情况），是就自动放弃这一份。
     */
    public function execute(ImportBatch $batch, string $phase): void
    {
        if ($batch->status === 'discarded') {
            return;
        }
        $write = $phase === 'commit';
        $user = $batch->user;
        $progress = fn (int $pct) => ImportProgress::set($batch->id, $pct);
        try {
            $run = function () use ($batch, $user, $write, $progress) {
                return match ($batch->kind) {
                    ImportBatch::KIND_SHIPPING => app(ShippingImporter::class)->run($batch, DataScope::for($user), $write, $progress),
                    ImportBatch::KIND_INVENTORY => app(InventoryImporter::class)->run($batch, $write),
                    ImportBatch::KIND_PRODUCTS => app(ProductImporter::class)->run($batch, $write),
                    default => throw new ImportProblem('未知的导入类型：'.$batch->kind),
                };
            };
            $lock = $write ? Cache::lock('import-commit:'.$batch->kind, 1800) : null;
            $lock?->block(120);
            try {
                if ($write && $batch->kind !== ImportBatch::KIND_PRODUCTS && ($done = $this->committedTwin($batch))) {
                    $this->autoDiscard($batch, self::duplicateMessage($done));

                    return;
                }
                $summary = $run();
            } finally {
                $lock?->release();
            }
            if ($write && ($summary['changed'] ?? false)) {
                // 预览后库里的数据变了：这次不入库，按最新结果刷新预览，回到「待确认」等用户核对后再确认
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
                Audit::log('导入入库', $batch->kindName().' '.$batch->batch_no, $this->describe($batch), $batch->user_id);
            }
        } catch (ImportProblem $e) {
            // 入库失败时回到「待确认」，保留预览结果并显示原因；预览失败是「解析失败」
            $batch->forceFill(['status' => $write ? 'previewed' : 'failed', 'error' => $e->getMessage(), 'progress' => 0])->save();
        } catch (Throwable $e) {
            report($e);
            $batch->forceFill(['status' => $write ? 'previewed' : 'failed',
                'error' => '处理出错：'.Str::limit($e->getMessage(), 500), 'progress' => 0])->save();
        } finally {
            ImportProgress::forget($batch->id);
        }
    }

    /** 已入库的同一个文件（同种类、同 SHA-256，不是这个批次本身）；没有返回 null。 */
    private function committedTwin(ImportBatch $batch): ?ImportBatch
    {
        return ImportBatch::query()->with('user:id,name')->where('kind', $batch->kind)->where('file_sha256', $batch->file_sha256)
            ->where('status', 'committed')->whereKeyNot($batch->id)->orderByDesc('id')->first();
    }

    /** 自动放弃（确认入库时发现同一个文件已入库）：删文件和预览结果，状态改成「已放弃」，原因写进 error，记操作日志。 */
    private function autoDiscard(ImportBatch $batch, string $reason): void
    {
        Storage::disk('local')->delete($batch->stored_path);
        $batch->rows()->delete();
        $batch->forceFill(['status' => 'discarded', 'error' => $reason, 'progress' => 0])->save();
        Audit::log('放弃导入', $batch->kindName().' '.$batch->batch_no,
            $batch->original_name.'（上传人：'.($batch->user->name ?? $batch->user_id).'；同一个文件已入库，系统自动放弃）', null);
    }

    /**
     * 放弃未入库的上传（3.5「待确认的批次」）：删除上传的文件和预览结果，批次状态改成「已放弃」（导入记录里不再显示），
     * 记操作日志（谁放弃的、批次号、文件名、上传人）。谁能放弃在 canDiscard 里判断。
     */
    public function discard(ImportBatch $batch, ?User $by = null): void
    {
        $this->assertStatus($batch, ['previewed', 'failed']);
        Storage::disk('local')->delete($batch->stored_path);
        $batch->rows()->delete();
        $batch->forceFill(['status' => 'discarded'])->save();
        Audit::log('放弃导入', $batch->kindName().' '.$batch->batch_no,
            $batch->original_name.'（上传人：'.($batch->user->name ?? $batch->user_id).'）', $by?->id);
    }

    /** 生成失败文件（D-失败文件）写到 path：原表格式，只含问题行，最后加「失败原因」列。发货表、商品清单支持；库存表在第一批 ③ 做。 */
    public function writeFailureFile(ImportBatch $batch, string $path): void
    {
        match ($batch->kind) {
            ImportBatch::KIND_SHIPPING => app(ShippingImporter::class)->writeFailureFile($batch, $path),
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

    /** 执行预览或入库：文件不超过 meridian.import_sync_max_bytes（默认 3 MB），或队列是同步模式时当场执行；否则交给后台任务 ProcessImport（按顺序排队）。 */
    private function dispatch(ImportBatch $batch, string $phase): ImportBatch
    {
        $max = (int) config('meridian.import_sync_max_bytes', 3 * 1024 * 1024);
        if ($batch->file_size <= $max || config('queue.default') === 'sync') {
            $this->execute($batch, $phase);
        } else {
            ImportProgress::set($batch->id, 0);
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
            $msg = in_array($batch->status, self::PROCESSING, true) ? '这个批次还在处理中，请等它处理完再操作'
                : '当前状态（'.$batch->status.'）不能执行这个操作，请刷新页面';
            throw new ImportProblem($msg, 'bad_status');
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
