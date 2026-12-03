<?php

namespace App\Services\Stock;

use App\Models\StockSnapshot;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/** 物流手动上传的可用库存表 */
class ManualUploadProvider implements StockProvider
{
    public function source(): string
    {
        return 'manual_upload';
    }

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
