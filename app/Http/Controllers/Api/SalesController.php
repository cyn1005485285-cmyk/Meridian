<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Analytics\SalesAnalytics;
use App\Services\DataScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 订单数与 SKU 销量汇总、动销与补货 */
class SalesController extends Controller
{
    public function __construct(private readonly SalesAnalytics $analytics) {}

    public function summary(Request $request): JsonResponse
    {
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date|after_or_equal:from']);
        $to = $request->input('to') ?: $this->analytics->defaultCutoff()->format('Y-m-d');
        $from = $request->input('from') ?: CarbonImmutable::parse($to)->subDays(29)->format('Y-m-d');
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 800) {
            abort(422, '日期范围最多两年多一点（800 天）');
        }

        return response()->json($this->analytics->summary(
            DataScope::for($request->user()), $from, $to,
            array_filter(array_map('intval', (array) $request->input('store_ids', []))) ?: null,
            trim((string) $request->input('sku')) ?: null,
        ) + ['coverage' => $this->analytics->coverage()]);
    }

    public function replenishment(Request $request): JsonResponse
    {
        $request->validate(['cutoff' => 'nullable|date', 'kind' => 'nullable|in:overseas,platform']);
        $cutoff = $request->input('cutoff') ? CarbonImmutable::parse($request->input('cutoff')) : $this->analytics->defaultCutoff();
        $result = $this->analytics->replenishment(
            DataScope::for($request->user()), $cutoff,
            array_filter(array_map('intval', (array) $request->input('store_ids', []))) ?: null,
            array_filter(array_map('intval', (array) $request->input('warehouse_ids', []))) ?: null,
            $request->input('kind'),
        );
        $rows = collect($result['rows']);
        if ($q = trim((string) $request->input('q'))) {
            $rows = $rows->filter(fn ($r) => stripos($r['sku'], $q) !== false || stripos((string) $r['name'], $q) !== false);
        }
        $counts = $rows->countBy('status');
        if ($status = $request->input('status')) {
            $rows = $rows->where('status', $status);
        }
        if (! $request->boolean('include_idle')) {
            // 默认不显示「近 60 天无销量且无库存」的 SKU
            $rows = $rows->filter(fn ($r) => $r['s60'] || $r['s30'] || ($r['stock'] ?? 0) > 0);
        }

        return response()->json(['rows' => $rows->values(), 'counts' => $counts, 'meta' => $result['meta']]);
    }
}
