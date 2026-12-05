<?php

namespace App\Services\Stock;

/**
 * 库存来源。一期只有「手动上传可用库存表」一种（ManualUploadProvider）。
 *
 * 库存按 SKU 覆盖（需求说明 v1.14 3.3，D-库存覆盖）：来源给出一批 SKU 在若干仓库的可售数，
 * 只覆盖这些 SKU 的这些仓库，其他 SKU、其他仓库保留原值。
 * 以后对接大健云等三方海外仓时，新增一个实现：从对方接口拉取各仓 SKU 可售数，调用 overwrite() 写进同一套表
 * （stock_items / stock_levels / stock_changes），动销、补货的计算不用改。三方仓的入库批次写 stock_lots（已预留，一期不用）。
 */
interface StockProvider
{
    /** 来源代码（manual_upload；以后对接三方仓时为对应来源）。 */
    public function source(): string;

    /**
     * 按 SKU 覆盖当前库存。
     *
     * @param  array<string, array<int, int>>  $lines  公司 SKU => [仓库 ID => 可售数]，只含要覆盖的仓库
     * @param  string  $date  库存更新日期（Y-m-d）
     * @return array{new: int, update: int, same: int}
     */
    public function overwrite(array $lines, string $date, ?int $batchId, ?int $userId): array;
}
