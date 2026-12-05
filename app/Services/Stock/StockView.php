<?php

namespace App\Services\Stock;

use App\Models\Product;
use App\Models\StockChange;
use App\Models\Warehouse;
use App\Services\DataScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 库存查询（需求说明 v1.14 3.7 库存、3.14 SKU 详情的「各仓可售」「库存变更记录」两块）。
 * 都只含用户有权限的仓库（2.2 数据范围，DataScope）；页面上选了仓库时再取交集。
 */
class StockView
{
    /**
     * 库存页列表（3.7）：有库存记录的 SKU，各仓可售数、海外仓合计、全渠道合计、库存更新日期，以及所属主 SKU 和组装信息。
     * - SKU 搜索匹配公司 SKU 和所属主 SKU（不区分大小写）；
     * - 只看有库存：所选仓库相加大于 0（原型同此）；
     * - 合计行按筛选后的 SKU 相加；按 SKU 排序。按主 SKU 分组在页面上做。
     *
     * @param  array<int, int>|null  $warehouseIds
     * @return array<string, mixed>
     */
    public function list(DataScope $scope, ?array $warehouseIds, string $q, bool $onlyStock): array
    {
        $whs = $scope->warehouses($warehouseIds);
        $kinds = $whs->pluck('kind', 'id');
        $items = DB::table('stock_items')->orderBy('sku')->get(['sku', 'updated_on'])->keyBy('sku');
        $products = Product::query()->whereIn('sku', $items->keys())->get(['sku', 'main_sku', 'set_sku', 'set_index', 'set_total'])->keyBy('sku');
        $levels = [];
        foreach (DB::table('stock_levels')->whereIn('warehouse_id', $whs->pluck('id')->all() ?: [0])->get(['sku', 'warehouse_id', 'qty']) as $l) {
            $levels[$l->sku][(int) $l->warehouse_id] = (int) $l->qty;
        }
        $kw = mb_strtolower(trim($q));
        $rows = [];
        $totals = ['by_wh' => [], 'overseas' => 0, 'platform' => 0, 'total' => 0];
        foreach ($items as $sku => $item) {
            $sku = (string) $sku;
            $p = $products->get($sku);
            $main = $p?->main_sku ?: $sku;
            if ($kw !== '' && ! str_contains(mb_strtolower($sku), $kw) && ! str_contains(mb_strtolower($main), $kw)) {
                continue;
            }
            $byWh = $levels[$sku] ?? [];
            $overseas = 0;
            $all = 0;
            foreach ($byWh as $id => $qty) {
                $all += $qty;
                if (($kinds[$id] ?? null) === 'overseas') {
                    $overseas += $qty;
                }
            }
            if ($onlyStock && $all <= 0) {
                continue;
            }
            foreach ($byWh as $id => $qty) {
                $totals['by_wh'][$id] = ($totals['by_wh'][$id] ?? 0) + $qty;
            }
            $totals['overseas'] += $overseas;
            $totals['platform'] += $all - $overseas;
            $totals['total'] += $all;
            $rows[] = ['sku' => $sku, 'main_sku' => $p?->main_sku, 'set' => $p?->set_sku ? [$p->set_sku, $p->set_index, $p->set_total] : null,
                'by_wh' => (object) $byWh, 'overseas' => $overseas, 'total' => $all, 'updated_on' => (string) $item->updated_on];
        }

        return [
            'warehouses' => $whs->map(fn ($w) => ['id' => $w->id, 'name' => $w->name, 'kind' => $w->kind])->values()->all(),
            'latest' => $items->max('updated_on'),
            'rows' => $rows,
            'totals' => ['skus' => count($rows), 'by_wh' => (object) $totals['by_wh']] + $totals,
        ];
    }

    /**
     * SKU 详情里库存的两块（3.14）：
     * - 各仓可售：所选仓库的当前可售数；没有库存记录时 has_record = false（D-无库存记录）；
     * - 组装产品（点分件也按整套显示）：按仓库列出各分件的可售数和可售套数（D-组装：每种包装在仓内取各分件最小值，再相加；
     *   某种包装的分件全都没有库存记录，这种包装不算；一种包装里部分分件有记录、部分没有，或所有包装都没记录，整套缺项，v1.12）；
     * - 库存变更记录（D-变更记录）：新到旧，每次导入一行（库存日期、批次号、导入人、各仓「原值 → 新值」），
     *   只列有权限的仓库；组装产品列出各分件的记录。
     *
     * @param  array<int, int>|null  $warehouseIds
     * @return array<string, mixed>
     */
    public function detail(DataScope $scope, Product $product, ?array $warehouseIds): array
    {
        $whs = $scope->warehouses($warehouseIds);
        $allowed = $scope->warehouses();
        $setSku = $product->set_sku ?: (Product::query()->where('set_sku', $product->sku)->exists() ? $product->sku : null);
        $parts = $setSku
            ? Product::query()->where('set_sku', $setSku)->orderBy('set_total')->orderBy('set_index')->get(['sku', 'set_index', 'set_total'])
            : collect();
        $skus = $parts->isNotEmpty() ? $parts->pluck('sku')->all() : [$product->sku];
        $recorded = DB::table('stock_items')->whereIn('sku', $skus)->pluck('updated_on', 'sku');
        $qty = [];
        foreach (DB::table('stock_levels')->whereIn('sku', $skus)->whereIn('warehouse_id', $whs->pluck('id')->all() ?: [0])->get() as $l) {
            $qty[$l->sku][(int) $l->warehouse_id] = (int) $l->qty;
        }

        // 头部（3.14，原型 openSkuDrawer）：点分件按整套显示，头部取整套的资料；「同一主 SKU」只列不是分件的 SKU
        // （主 SKU 排第一，其余按 SKU 排），只有它自己时不列（测试 f8cb879 问题 2）
        $base = $product->set_sku ? (Product::query()->where('sku', $product->set_sku)->first() ?? $product) : $product;
        $main = $base->main_sku ?: $base->sku;
        $siblings = Product::query()->where(fn ($q) => $q->where('sku', $main)->orWhere('main_sku', $main))
            ->whereNull('set_sku')->orderByRaw('sku = ? DESC', [$main])->orderBy('sku')->limit(50)->pluck('sku')->all();
        $out = [
            'sku' => $base->sku,
            'part' => $product->set_sku ? ['sku' => $product->sku, 'index' => $product->set_index, 'total' => $product->set_total] : null,
            'product' => ['main_sku' => $base->main_sku, 'spu' => $base->spu, 'grade' => $base->grade, 'status' => $base->status,
                'launch_date' => $base->launch_date?->format('Y-m-d'), 'planned' => $base->launch_date !== null && $base->launch_date->isAfter(today()),
                'siblings' => count($siblings) > 1 ? $siblings : []],
            'set_sku' => $setSku,
            'warehouses' => $whs->map(fn ($w) => ['id' => $w->id, 'name' => $w->name, 'kind' => $w->kind])->values()->all(),
            'has_record' => $parts->isEmpty() ? isset($recorded[$product->sku]) : null,
            'updated_on' => $parts->isEmpty() ? ($recorded[$product->sku] ?? null) : $recorded->max(),
            'by_wh' => (object) ($qty[$product->sku] ?? []),
            'set' => $parts->isEmpty() ? null : self::setStock($parts, $recorded->all(), $qty, $whs->pluck('id')->all()),
            'changes' => $this->changes($skus, $allowed),
        ];

        return $out;
    }

    /**
     * 组装产品的可售套数（D-组装、D-无库存记录 v1.12）。按包装（分件总数）分组：
     * 这种包装的分件全都没有库存记录 → 不算；部分有、部分没有（含序号缺了没建档的分件）→ 整套缺项；
     * 所有包装都不算 → 整套缺项。否则每个仓库的套数 = 各包装在这个仓库里分件可售数的最小值，再相加。
     *
     * @param  Collection<int, Product>  $parts
     * @param  array<string, mixed>  $recorded  有库存记录的分件 SKU => 库存更新日期
     * @param  array<string, array<int, int>>  $qty  分件 SKU => [仓库 ID => 可售数]
     * @param  array<int, int>  $whIds
     * @return array<string, mixed>
     */
    public static function setStock(Collection $parts, array $recorded, array $qty, array $whIds): array
    {
        $packs = [];
        $missing = false;
        $counted = 0;
        $bySet = array_fill_keys($whIds, 0);
        foreach ($parts->groupBy('set_total') as $total => $group) {
            $withRecord = $group->filter(fn ($p) => isset($recorded[$p->sku]));
            $complete = $withRecord->count() === (int) $total && $group->pluck('set_index')->unique()->count() === (int) $total;
            $state = $withRecord->isEmpty() ? 'no_record' : ($complete ? 'ok' : 'partial');
            $packs[] = ['total' => (int) $total, 'state' => $state, 'parts' => $group->map(fn ($p) => [
                'sku' => $p->sku, 'index' => $p->set_index, 'has_record' => isset($recorded[$p->sku]), 'by_wh' => (object) ($qty[$p->sku] ?? []),
            ])->values()->all()];
            if ($state === 'partial') {
                $missing = true;
            } elseif ($state === 'ok') {
                $counted++;
                foreach ($whIds as $id) {
                    $bySet[$id] += min($group->map(fn ($p) => $qty[$p->sku][$id] ?? 0)->all());
                }
            }
        }
        $missing = $missing || $counted === 0;

        return ['missing' => $missing, 'packs' => $packs, 'by_wh' => (object) ($missing ? [] : $bySet), 'total' => $missing ? null : array_sum($bySet)];
    }

    /**
     * 这些 SKU 的库存变更记录（新到旧），每条只列有权限的仓库的变化；变化全在没权限的仓库时 changes 为空（页面显示「无变化」）。
     *
     * @param  array<int, string>  $skus
     * @param  Collection<int, Warehouse>  $allowed
     * @return array<int, array<string, mixed>>
     */
    private function changes(array $skus, Collection $allowed): array
    {
        $names = $allowed->pluck('name', 'id');

        return StockChange::query()->whereIn('sku', $skus)->with(['batch:id,batch_no', 'user:id,name'])->orderByDesc('id')->limit(200)->get()
            ->map(fn (StockChange $c) => [
                'id' => $c->id, 'sku' => $c->sku, 'stock_date' => $c->stock_date->format('Y-m-d'), 'is_new' => $c->is_new,
                'batch_id' => $c->batch_id, 'batch_no' => $c->batch?->batch_no, 'user' => $c->user?->name,
                'changes' => collect($c->changes)->filter(fn ($x) => isset($names[$x['w']]))
                    ->map(fn ($x) => ['name' => $names[$x['w']], 'from' => $x['from'], 'to' => $x['to']])->values()->all(),
            ])->all();
    }
}
