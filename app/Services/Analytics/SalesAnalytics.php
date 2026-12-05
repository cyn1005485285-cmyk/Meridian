<?php

namespace App\Services\Analytics;

use App\Models\Product;
use App\Models\ShipLine;
use App\Models\StockSnapshot;
use App\Services\DataScope;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * 订单数、SKU 销量、动销与补货。只统计「正常发货」行（line_type = normal）。
 *
 * 公式（调研确认）：
 * - 窗口：近 7／15／30／60 天，均含统计截止日。
 * - 加权日销 = 近7天÷7×50% + 近15天÷15×30% + 近30天÷30×20%；加权月销 = 加权日销×30。
 * - 可售天数 = 可售数量 ÷ 加权日销；加权日销为 0 时显示「该期间无销量」。
 * - 补货点 = 加权日销 ×（提前期 + 安全天数），显示时向上取整。
 * - 建议补货量 = 向上取整 max(0, 未取整补货点 − 可售数量)。
 * - 历史不足 30 天时相关字段为缺项。
 */
class SalesAnalytics
{
    /** 注入系统参数服务（默认提前期、安全天数等）。 */
    public function __construct(private readonly SettingsService $settings) {}

    /**
     * 全库正常发货行覆盖的订单日期范围（最早、最晚），页面据此提示「系统里有哪段时间的数据」，补货判断「历史不足」也用它。
     *
     * @return array{start: string|null, end: string|null} 全库正常发货行覆盖的订单日期
     */
    public function coverage(): array
    {
        $r = DB::table('ship_lines')->where('line_type', ShipLine::TYPE_NORMAL)
            ->selectRaw('MIN(order_date) a, MAX(order_date) b')->first();

        return ['start' => $r?->a, 'end' => $r?->b];
    }

    /**
     * 默认统计截止日：库里正常发货行的最后一个订单日期；库里还没有数据时取今天。
     * （v0.1.0 的做法；需求说明 v1 起默认是北京时间昨天，D-截止日，恢复业务页时调整。）
     */
    public function defaultCutoff(): CarbonImmutable
    {
        $end = $this->coverage()['end'];

        return $end ? CarbonImmutable::parse($end) : CarbonImmutable::today();
    }

    /**
     * 截止日往前 7、15、30、60 天的日期区间（含截止日当天），补货公式按这几段的销量算加权日销。
     *
     * @return array<int, array{0: string, 1: string}> 天数 => [开始, 截止]
     */
    public static function windows(CarbonImmutable $cutoff): array
    {
        $out = [];
        foreach ([7, 15, 30, 60] as $n) {
            $out[$n] = [$cutoff->subDays($n - 1)->format('Y-m-d'), $cutoff->format('Y-m-d')];
        }

        return $out;
    }

    /** 向上取整前先保留 6 位小数，去掉浮点尾差，避免本该是整数的结果被多算 1（如 2.4 × 49 算出 117.60000000000001 应得 118，100.00000000001 应得 100）。 */
    public static function ceilClean(float $x): int
    {
        // 去掉浮点尾差：2.4×49 = 117.60000000000001 → 118；100.00000000001 → 100
        return (int) ceil(round($x, 6));
    }

    /** 正常发货行 + 数据范围 + 可选筛选 */
    public function baseQuery(DataScope $scope, ?string $from, ?string $to, ?array $storeIds = null, ?string $sku = null): Builder
    {
        $q = DB::table('ship_lines')->where('line_type', ShipLine::TYPE_NORMAL);
        $scope->applyStores($q, 'store_id', $storeIds);
        if ($from) {
            $q->where('order_date', '>=', $from);
        }
        if ($to) {
            $q->where('order_date', '<=', $to);
        }
        if ($sku) {
            $q->where('sku', $sku);
        }

        return $q;
    }

    /**
     * 订单数与 SKU 销量汇总。
     *
     * @param  array<int, int>|null  $storeIds
     * @return array<string, mixed>
     */
    public function summary(DataScope $scope, string $from, string $to, ?array $storeIds = null, ?string $sku = null): array
    {
        $base = fn () => $this->baseQuery($scope, $from, $to, $storeIds, $sku);

        $totals = $base()->selectRaw('COUNT(*) lines_count, COALESCE(SUM(qty),0) qty, COUNT(DISTINCT store_id, order_key) orders, COUNT(DISTINCT sku) skus')->first();

        $byStore = $base()->join('stores', 'stores.id', '=', 'ship_lines.store_id')
            ->groupBy('ship_lines.store_id', 'stores.code', 'stores.name', 'stores.platform')
            ->selectRaw('ship_lines.store_id, stores.code, stores.name, stores.platform, COUNT(*) lines_count, SUM(qty) qty, COUNT(DISTINCT order_key) orders')
            ->orderByDesc('qty')->get();

        $bySku = $base()->leftJoin('products', 'products.sku', '=', 'ship_lines.sku')
            // 商品资料用 SPU、类型（v0.1.0 的商品名称、分类已去掉）；订单数与 SKU 销量在第一批 ④ 按 3.6 重做
            ->groupBy('ship_lines.sku', 'products.spu', 'products.type')
            ->selectRaw('ship_lines.sku, products.spu AS name, products.type AS category, SUM(qty) qty, COUNT(*) lines_count, COUNT(DISTINCT store_id, order_key) orders')
            ->orderByDesc('qty')->get();

        $daily = $base()->groupBy('order_date')
            ->selectRaw('order_date d, SUM(qty) qty, COUNT(DISTINCT store_id, order_key) orders')
            ->orderBy('order_date')->get()->keyBy('d');
        $series = [];
        for ($d = CarbonImmutable::parse($from); $d->lte(CarbonImmutable::parse($to)); $d = $d->addDay()) {
            $k = $d->format('Y-m-d');
            $series[] = ['date' => $k, 'qty' => (int) ($daily[$k]->qty ?? 0), 'orders' => (int) ($daily[$k]->orders ?? 0)];
        }

        // 不计入统计的行（补发、送测、非真实发货、无公司SKU），便于核对
        $excluded = DB::table('ship_lines')->where('line_type', '!=', ShipLine::TYPE_NORMAL)
            ->whereBetween('order_date', [$from, $to]);
        $scope->applyStores($excluded, 'store_id', $storeIds);
        if ($sku) {
            $excluded->where('sku', $sku);
        }
        $excludedRows = $excluded->groupBy('line_type')->selectRaw('line_type, COUNT(*) n, SUM(qty) qty')->get()
            ->map(fn ($r) => ['type' => $r->line_type, 'name' => ShipLine::TYPE_NAMES[$r->line_type] ?? $r->line_type, 'rows' => (int) $r->n, 'qty' => (int) $r->qty])
            ->values();

        return [
            'range' => [$from, $to],
            'totals' => ['lines' => (int) $totals->lines_count, 'qty' => (int) $totals->qty, 'orders' => (int) $totals->orders, 'skus' => (int) $totals->skus],
            'by_store' => $byStore->map(fn ($r) => ['store_id' => $r->store_id, 'code' => $r->code, 'name' => $r->name, 'platform' => $r->platform,
                'lines' => (int) $r->lines_count, 'qty' => (int) $r->qty, 'orders' => (int) $r->orders])->values(),
            'by_sku' => $bySku->map(fn ($r) => ['sku' => $r->sku, 'name' => $r->name, 'category' => $r->category,
                'qty' => (int) $r->qty, 'lines' => (int) $r->lines_count, 'orders' => (int) $r->orders])->values(),
            'daily' => $series,
            'excluded' => $excludedRows,
        ];
    }

    /**
     * 动销与补货：按 SKU 计算加权日销、可售天数、补货点、建议补货量。
     *
     * @param  array<int, int>|null  $storeIds
     * @param  array<int, int>|null  $warehouseIds
     * @return array{rows: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function replenishment(DataScope $scope, CarbonImmutable $cutoff, ?array $storeIds = null, ?array $warehouseIds = null, ?string $kind = null): array
    {
        $w = self::windows($cutoff);
        $sales = $this->baseQuery($scope, $w[60][0], $w[60][1], $storeIds)
            ->whereNotNull('sku')
            ->groupBy('sku')
            ->selectRaw('sku,
                SUM(CASE WHEN order_date >= ? THEN qty ELSE 0 END) s7,
                SUM(CASE WHEN order_date >= ? THEN qty ELSE 0 END) s15,
                SUM(CASE WHEN order_date >= ? THEN qty ELSE 0 END) s30,
                SUM(qty) s60,
                COUNT(DISTINCT CASE WHEN order_date >= ? THEN CONCAT(store_id, \'|\', order_key) END) orders30,
                MAX(order_date) last_date', [$w[7][0], $w[15][0], $w[30][0], $w[30][0]])
            ->get()->keyBy('sku');

        $stock = $this->stockBySku($scope, $warehouseIds, $kind);
        $products = Product::query()->get()->keyBy('sku');
        $coverage = $this->coverage();
        $history = $coverage['start'] ? (int) CarbonImmutable::parse($coverage['start'])->diffInDays($cutoff) + 1 : 0;
        $leadDefault = $this->settings->int('lead_days');
        $safetyDefault = $this->settings->int('safety_days');
        $lowCover = $this->settings->int('low_cover_days');

        $skus = array_unique(array_merge($products->keys()->all(), $sales->keys()->all(), array_keys($stock['by_sku'])));
        sort($skus);
        $rows = [];
        foreach ($skus as $sku) {
            $p = $products->get($sku);
            $s = $sales->get($sku);
            $st = $stock['by_sku'][$sku] ?? null;
            $row = self::replenishRow(
                $s ? ['s7' => (int) $s->s7, 's15' => (int) $s->s15, 's30' => (int) $s->s30, 's60' => (int) $s->s60, 'orders30' => (int) $s->orders30, 'last_date' => $s->last_date] : null,
                $st['total'] ?? null,
                $history,
                $p->lead_days ?? $leadDefault,
                $p->safety_days ?? $safetyDefault,
            );
            // 商品资料：v1 起用 SPU、类型、等级（v0.1.0 的商品名称、分类、分层已去掉）；动销与补货页在第一批 ④ 按 3.8 重做
            $rows[] = ['sku' => $sku, 'spu' => $p?->spu, 'type' => $p?->type, 'grade' => $p?->grade,
                'product_status' => $p?->status, 'in_master' => (bool) $p, 'stock_by_wh' => $st['by_wh'] ?? (object) []] + $row;
        }

        return ['rows' => $rows, 'meta' => [
            'cutoff' => $cutoff->format('Y-m-d'), 'windows' => $w, 'history_days' => $history, 'coverage' => $coverage,
            'lead_days' => $leadDefault, 'safety_days' => $safetyDefault, 'low_cover_days' => $lowCover,
            'snapshot' => $stock['snapshot'], 'warehouses' => $stock['warehouses'],
        ]];
    }

    /**
     * 单个 SKU 的动销与补货计算（与 Python 原型 analytics.replenish_row 一致）。
     *
     * @param  array<string, mixed>|null  $s  s7/s15/s30/s60/orders30/last_date
     * @return array<string, mixed>
     */
    public static function replenishRow(?array $s, ?int $stockTotal, int $historyDays, int $lead, int $safety): array
    {
        $s7 = (int) ($s['s7'] ?? 0);
        $s15 = (int) ($s['s15'] ?? 0);
        $s30 = (int) ($s['s30'] ?? 0);
        $s60 = (int) ($s['s60'] ?? 0);
        $missing = [];
        $row = [
            's7' => $s7, 's15' => $s15, 's30' => $s30, 's60' => $historyDays >= 60 ? $s60 : null,
            'orders30' => (int) ($s['orders30'] ?? 0), 'last_date' => $s['last_date'] ?? null,
            'stock' => $stockTotal, 'lead_days' => $lead, 'safety_days' => $safety,
            'weighted_daily' => null, 'weighted_monthly' => null, 'cover_days' => null, 'cover_note' => '',
            'reorder_point' => null, 'reorder_point_raw' => null, 'suggest_qty' => null,
        ];
        if ($historyDays < 30) {
            $missing[] = '历史不足30天（现有'.max($historyDays, 0).'天）';
        }
        if ($stockTotal === null) {
            $missing[] = '当前库存表里没有这个 SKU';
        }
        if ($historyDays >= 30) {
            $wd = $s7 / 7 * 0.5 + $s15 / 15 * 0.3 + $s30 / 30 * 0.2;
            $row['weighted_daily'] = round($wd, 4);
            $row['weighted_monthly'] = round($wd * 30, 2);
            $rp = $wd * ($lead + $safety);
            $row['reorder_point_raw'] = round($rp, 4);
            $row['reorder_point'] = self::ceilClean($rp);
            if ($stockTotal !== null) {
                if ($wd > 0) {
                    $row['cover_days'] = round($stockTotal / $wd, 1);
                } else {
                    $row['cover_note'] = '该期间无销量';
                }
                $row['suggest_qty'] = self::ceilClean(max(0.0, $rp - $stockTotal));
            }
        }
        $row['missing'] = $missing;
        $row['status'] = match (true) {
            (bool) $missing => '缺项',
            ($row['suggest_qty'] ?? 0) > 0 => '需补货',
            $row['cover_note'] !== '' => '无销量',
            default => '正常',
        };

        return $row;
    }

    /**
     * 当前库存快照里各 SKU 的可售数量（限用户可见仓库）。
     *
     * @param  array<int, int>|null  $warehouseIds
     * @return array{snapshot: array<string, mixed>|null, warehouses: array<int, array<string, mixed>>, by_sku: array<string, array{total: int, by_wh: array<int, int>}>}
     */
    public function stockBySku(DataScope $scope, ?array $warehouseIds = null, ?string $kind = null, ?int $snapshotId = null): array
    {
        $snapshot = $snapshotId ? StockSnapshot::query()->find($snapshotId) : StockSnapshot::current();
        $whs = $scope->warehouses($warehouseIds, $kind);
        $out = ['snapshot' => null, 'warehouses' => $whs->map(fn ($w) => ['id' => $w->id, 'name' => $w->name, 'kind' => $w->kind])->values()->all(), 'by_sku' => []];
        if (! $snapshot) {
            return $out;
        }
        $out['snapshot'] = ['id' => $snapshot->id, 'as_of_date' => $snapshot->as_of_date->format('Y-m-d'), 'source' => $snapshot->source,
            'created_at' => $snapshot->created_at?->format('Y-m-d H:i')];
        $lines = DB::table('stock_snapshot_lines')->where('snapshot_id', $snapshot->id)
            ->whereIn('warehouse_id', $whs->pluck('id')->all() ?: [0])->get(['sku', 'warehouse_id', 'qty']);
        foreach ($lines as $l) {
            $o = &$out['by_sku'][$l->sku];
            $o ??= ['total' => 0, 'by_wh' => []];
            $o['by_wh'][$l->warehouse_id] = (int) $l->qty;
            $o['total'] += (int) $l->qty;
            unset($o);
        }

        return $out;
    }
}
