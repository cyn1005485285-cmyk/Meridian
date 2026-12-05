<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockSnapshot;
use App\Services\Analytics\SalesAnalytics;
use App\Services\DataScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 库存：当前快照（或指定历史快照），按仓库授权 */
class StockController extends Controller
{
    /**
     * 库存列表：默认取最新一份快照，也可指定历史快照。只含本人授权的仓库；
     * 每个 SKU 给出各仓数量、海外仓合计和全部合计，表尾合计一起返回；可隐藏合计为 0 的 SKU。按合计从大到小排。
     */
    public function index(Request $request, SalesAnalytics $analytics): JsonResponse
    {
        $request->validate(['snapshot_id' => 'nullable|integer', 'kind' => 'nullable|in:overseas,platform']);
        $stock = $analytics->stockBySku(
            DataScope::for($request->user()),
            array_filter(array_map('intval', (array) $request->input('warehouse_ids', []))) ?: null,
            $request->input('kind'),
            $request->integer('snapshot_id') ?: null,
        );
        $kinds = collect($stock['warehouses'])->pluck('kind', 'id');
        // 搜索时也匹配 SPU（v0.1.0 是商品名称）；库存页在第一批 ③ 按 3.7 重做
        $names = Product::query()->whereIn('sku', array_keys($stock['by_sku']))->pluck('spu', 'sku');
        $q = trim((string) $request->input('q'));
        $rows = [];
        $totals = ['overseas' => 0, 'total' => 0, 'by_wh' => []];
        foreach ($stock['by_sku'] as $sku => $s) {
            $sku = (string) $sku;
            if ($q !== '' && stripos($sku, $q) === false && stripos((string) ($names[$sku] ?? ''), $q) === false) {
                continue;
            }
            $overseas = 0;
            foreach ($s['by_wh'] as $wid => $qty) {
                if (($kinds[$wid] ?? null) === 'overseas') {
                    $overseas += $qty;
                }
                $totals['by_wh'][$wid] = ($totals['by_wh'][$wid] ?? 0) + $qty;
            }
            if ($request->boolean('hide_zero') && $s['total'] === 0) {
                continue;
            }
            $totals['overseas'] += $overseas;
            $totals['total'] += $s['total'];
            $rows[] = ['sku' => $sku, 'name' => $names[$sku] ?? null, 'by_wh' => $s['by_wh'], 'overseas' => $overseas, 'total' => $s['total']];
        }
        usort($rows, fn ($a, $b) => $b['total'] <=> $a['total'] ?: strcmp($a['sku'], $b['sku']));

        return response()->json(['snapshot' => $stock['snapshot'], 'warehouses' => $stock['warehouses'], 'rows' => $rows, 'totals' => $totals]);
    }

    /** 最近 100 份库存快照的列表（日期、来源、SKU 数、来自哪个导入批次），给页面切换查看历史快照。 */
    public function snapshots(): JsonResponse
    {
        return response()->json(StockSnapshot::query()->orderByDesc('id')->limit(100)
            ->get(['id', 'as_of_date', 'source', 'sku_count', 'total_qty', 'overseas_qty', 'batch_id', 'created_at'])
            ->map(fn ($s) => [
                'id' => $s->id, 'as_of_date' => $s->as_of_date->format('Y-m-d'), 'source' => $s->source,
                'sku_count' => $s->sku_count, 'batch_id' => $s->batch_id, 'created_at' => $s->created_at?->format('Y-m-d H:i'),
            ]));
    }
}
