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

    public function __construct(public int $batchId, public string $phase) {}

    public function handle(ImportService $service): void
    {
        $batch = ImportBatch::query()->find($this->batchId);
        if ($batch) {
            $service->execute($batch, $this->phase);
        }
    }
}
