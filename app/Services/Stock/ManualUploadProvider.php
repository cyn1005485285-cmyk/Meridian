<?php

namespace App\Services\Stock;

use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/** 物流手动上传的可用库存表（需求说明 v1.14 3.3）：确认入库时按 SKU 覆盖当前库存，记库存变更记录。 */
class ManualUploadProvider implements StockProvider
{
    /** 库存来源标识。 */
    public function source(): string
    {
        return 'manual_upload';
    }

    /**
     * 按 SKU 覆盖（D-库存覆盖、D-变更记录），每 500 个 SKU 一批：
     * - 库里还没有的 SKU（新增）：每个仓库都建一行，$lines 里没给的仓库记 0，从此算「有库存记录」（D-无库存记录）；
     * - 已有的 SKU：只改 $lines 里给的仓库，其他仓库保留原值（没权限的仓库列、文件里没有的仓库列都不在 $lines 里）；
     * - 文件里出现的 SKU（含无变化的）库存更新日期都改成 $date（原型同此）；
     * - 新增和有变化的 SKU 各记一条变更记录（有变化的仓库「原值 → 新值」；新增 SKU 原值按 0，只列不为 0 的仓库）。
     * 调用方负责放在事务里。
     */
    public function overwrite(array $lines, string $date, ?int $batchId, ?int $userId): array
    {
        $whIds = Warehouse::query()->orderBy('sort')->orderBy('id')->pluck('id')->all();
        $counts = ['new' => 0, 'update' => 0, 'same' => 0];
        $now = now();
        foreach (array_chunk($lines, 500, true) as $part) {
            $skus = array_map('strval', array_keys($part));
            $known = array_flip(DB::table('stock_items')->whereIn('sku', $skus)->pluck('sku')->all());
            $current = [];
            foreach (DB::table('stock_levels')->whereIn('sku', $skus)->get(['sku', 'warehouse_id', 'qty']) as $l) {
                $current[$l->sku][(int) $l->warehouse_id] = (int) $l->qty;
            }
            $levels = [];
            $items = [];
            $changes = [];
            foreach ($part as $sku => $byWh) {
                $sku = (string) $sku;
                $isNew = ! isset($known[$sku]);
                $diff = [];
                foreach ($whIds as $whId) {
                    $has = array_key_exists($whId, $byWh);
                    if (! $has && ! $isNew && isset($current[$sku][$whId])) {
                        continue; // 这个仓库不覆盖，保留原值
                    }
                    $from = $current[$sku][$whId] ?? 0;
                    $to = $has ? (int) $byWh[$whId] : $from;
                    $levels[] = ['sku' => $sku, 'warehouse_id' => $whId, 'qty' => $to];
                    if ($from !== $to) {
                        $diff[] = ['w' => $whId, 'from' => $from, 'to' => $to];
                    }
                }
                $items[] = ['sku' => $sku, 'updated_on' => $date, 'batch_id' => $batchId, 'created_at' => $now, 'updated_at' => $now];
                $counts[$isNew ? 'new' : ($diff ? 'update' : 'same')]++;
                if ($isNew || $diff) {
                    $changes[] = ['batch_id' => $batchId, 'sku' => $sku, 'stock_date' => $date, 'is_new' => $isNew,
                        'changes' => json_encode($diff), 'user_id' => $userId, 'created_at' => $now];
                }
            }
            DB::table('stock_levels')->upsert($levels, ['sku', 'warehouse_id'], ['qty']);
            DB::table('stock_items')->upsert($items, ['sku'], ['updated_on', 'batch_id', 'updated_at']);
            if ($changes) {
                DB::table('stock_changes')->insert($changes);
            }
        }

        return $counts;
    }
}
