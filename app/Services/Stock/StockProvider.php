<?php

namespace App\Services\Stock;

use App\Models\StockSnapshot;

/**
 * 库存来源。一期只有「手动上传可用库存表」一种（ManualUploadProvider）。
 *
 * 以后对接大健云等三方海外仓时，新增一个实现：从对方接口拉取各仓 SKU 可用数量，
 * 调用 store() 写入同一套快照表。动销、补货的计算只读快照，不需要改。
 * 三方仓的入库批次数据写入 stock_lots 表（已预留，一期不使用）。
 */
interface StockProvider
{
    /** 来源代码，写入 stock_snapshots.source */
    public function source(): string;

    /**
     * 写入一份完整快照，成为当前库存。
     *
     * @param  array<string, array<int, int>>  $lines  公司 SKU => [仓库 ID => 可用数量]
     */
    public function store(array $lines, string $asOfDate, ?int $batchId, ?int $userId): StockSnapshot;
}
