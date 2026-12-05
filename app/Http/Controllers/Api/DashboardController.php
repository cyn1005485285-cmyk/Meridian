<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ImportBatch;
use App\Services\Analytics\SalesAnalytics;
use App\Services\DataScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 看板：近 30 天订单与销量、需补货 SKU、库存与最近导入 */
class DashboardController extends Controller
{
    /**
     * 看板数据：截止日（SalesAnalytics::defaultCutoff）往前 30 天的订单数和销量，并和再往前 30 天对比。
     * 有 sales.view 才返回补货统计和需补货前 10；有 inventory.view 才返回最近的库存更新日期；
     * 最近导入只列本人的，有 batches.view_all 时列所有人的。数据范围都经过 DataScope。
     */
    public function index(Request $request, SalesAnalytics $analytics): JsonResponse
    {
        $user = $request->user();
        $scope = DataScope::for($user);
        $cutoff = $analytics->defaultCutoff();
        $from = $cutoff->subDays(29)->format('Y-m-d');
        $summary = $analytics->summary($scope, $from, $cutoff->format('Y-m-d'));
        $prev = $analytics->summary($scope, $cutoff->subDays(59)->format('Y-m-d'), $cutoff->subDays(30)->format('Y-m-d'));

        $replenish = null;
        if ($user->can('sales.view')) {
            $rows = collect($analytics->replenishment($scope, $cutoff)['rows']);
            $replenish = [
                'counts' => $rows->countBy('status'),
                'top' => $rows->where('status', '需补货')->sortByDesc('suggest_qty')->take(10)->values()
                    ->map(fn ($r) => array_intersect_key($r, array_flip(['sku', 'name', 'stock', 'weighted_daily', 'cover_days', 'suggest_qty']))),
            ];
        }
        $stock = $user->can('inventory.view') ? $analytics->stockBySku($scope)['latest'] : null;

        return response()->json([
            'cutoff' => $cutoff->format('Y-m-d'),
            'coverage' => $analytics->coverage(),
            'totals' => $summary['totals'],
            'previous' => $prev['totals'],
            'daily' => $summary['daily'],
            'top_skus' => array_slice($summary['by_sku']->all(), 0, 10),
            'by_store' => $summary['by_store'],
            'replenish' => $replenish,
            'stock_updated_on' => $stock,
            'recent_imports' => ImportBatch::query()->where('status', 'committed')
                ->when(! $user->can('batches.view_all'), fn ($q) => $q->where('user_id', $user->id))
                ->with('user:id,name')->orderByDesc('id')->limit(6)->get()
                ->map(fn ($b) => ['id' => $b->id, 'kind_name' => $b->kindName(), 'name' => $b->original_name,
                    'user' => $b->user?->name, 'at' => $b->committed_at?->format('m-d H:i')]),
        ]);
    }
}
