<?php

namespace App\Services\Stock;

use App\Models\StockSnapshot;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/** 物流手动上传的可用库存表 */
class ManualUploadProvider implements StockProvider
{
    /** 库存来源标识，写进快照的 source 字段。 */
    public function source(): string
    {
        return 'manual_upload';
    }

    /**
     * 把一份库存（SKU => [仓库 ID => 数量]）写成一份新快照：同时算出 SKU 数、全部合计和海外仓合计，
     * 明细每 1000 行批量插入。数量为 0 的也保存，用来区分「这个 SKU 可用为 0」和「库存表里没有这个 SKU」。
     */
    public function store(array $lines, string $asOfDate, ?int $batchId, ?int $userId): StockSnapshot
    {
        $kinds = Warehouse::query()->pluck('kind', 'id');
        $total = 0;
        $overseas = 0;
        $rows = [];
        foreach ($lines as $sku => $byWarehouse) {
            foreach ($byWarehouse as $whId => $qty) {
                $total += $qty;
                if (($kinds[$whId] ?? null) === 'overseas') {
                    $overseas += $qty;
                }
                // 0 也保存：区分「库存表里有这个 SKU、可用为 0」和「库存表里没有这个 SKU」
                $rows[] = ['sku' => (string) $sku, 'warehouse_id' => $whId, 'qty' => $qty];
            }
        }
        $snapshot = StockSnapshot::query()->create([
            'as_of_date' => $asOfDate,
            'source' => $this->source(),
            'batch_id' => $batchId,
            'sku_count' => count($lines),
            'total_qty' => $total,
            'overseas_qty' => $overseas,
            'created_by' => $userId,
        ]);
        foreach (array_chunk($rows, 1000) as $part) {
            DB::table('stock_snapshot_lines')->insert(array_map(fn ($r) => $r + ['snapshot_id' => $snapshot->id], $part));
        }

        return $snapshot;
    }
}
