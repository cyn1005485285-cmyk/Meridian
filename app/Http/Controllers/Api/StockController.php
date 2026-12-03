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
        $names = Product::query()->whereIn('sku', array_keys($stock['by_sku']))->pluck('name', 'sku');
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
