<?php

namespace App\Jobs;

use App\Models\ImportBatch;
use App\Services\Import\ImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** 大文件的预览、入库在后台执行 */
class ProcessImport implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    /** 记下要处理的导入批次 ID 和阶段（preview 预览 / commit 入库）。 */
    public function __construct(public int $batchId, public string $phase) {}

    /** 后台执行导入的某个阶段；批次已被删除（如用户放弃）就什么都不做。最长 30 分钟，失败不自动重试。 */
    public function handle(ImportService $service): void
    {
        $batch = ImportBatch::query()->find($this->batchId);
        if ($batch) {
            $service->execute($batch, $this->phase);
        }
    }
}
