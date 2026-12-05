<?php

namespace App\Services\Import;

use App\Models\ShipLine;
use App\Models\Store;
use App\Services\Shipping\LineClassifier;

/** 一次发货表预览/入库过程中的状态与汇总 */
class ShippingRunContext
{
    /** @var array<string, array{0: string, 1: string}> 行唯一键 => [内容指纹, 位置] */
    public array $seen = [];

    /** @var array<int, array<string, mixed>> */
    public array $problems = [];

    /** @var array<string, mixed> */
    public array $summary = [
        'rows' => 0,
        'skipped_blank' => 0,
        'counts' => ['new' => 0, 'update' => 0, 'same' => 0, 'duplicate' => 0, 'conflict' => 0, 'fail' => 0, 'denied' => 0],
        'problem_rows_truncated' => false,
        'price_missing' => 0,
        'cost_missing' => 0,
    ];

    /** @var array<string, array<string, int>> */
    private array $lists = ['unknown_labels' => [], 'missing_skus' => [], 'denied_stores' => [], 'unknown_warehouses' => []];

    /** @var array<string, array{rows: int, qty: int}> */
    private array $types = [];

    /** @var array<string, array{rows: int, qty: int, orders: array<string, true>}> */
    private array $byDate = [];

    /** @var array<int, array{rows: int, qty: int, orders: array<string, true>}> */
    private array $byStore = [];

    /** @var array<string, true> */
    private array $orders = [];

    /** @var array<string, array{rows: int, qty: int}> */
    private array $changes = ['new' => ['rows' => 0, 'qty' => 0], 'update' => ['rows' => 0, 'qty' => 0]];

    /**
     * 传入行分类器、商品清单（大写 SKU => 原写法）和本人授权的店铺 ID。
     *
     * @param  array<string, string>  $products
     * @param  array<int, int>  $scopeStoreIds  店铺 ID => 任意值
     */
    public function __construct(
        public LineClassifier $classifier,
        public array $products,
        public array $scopeStoreIds,
    ) {}

    /** 给某个清单里的某个值计数，如 unknown_labels（没登记的平台写法）、missing_skus（不在商品清单的 SKU）。 */
    public function count(string $list, string $value): void
    {
        $this->lists[$list][$value] = ($this->lists[$list][$value] ?? 0) + 1;
    }

    /**
     * 记入问题行列表（预览时逐行展示）。「更新」行也放进来便于核对，但计数在 addValid 里做。
     *
     * @param  array<string, mixed>  $r
     */
    public function addProblem(array $r, bool $count = true): void
    {
        if ($count) {
            $this->summary['counts'][$r['status']]++;
        }
        if (count($this->problems) < ShippingImporter::maxProblemRows()) {
            $this->problems[] = $r;
        } else {
            $this->summary['problem_rows_truncated'] = true;
        }
    }

    /**
     * 统计一行通过校验的行（新增 / 更新 / 无变化）：按状态、行类别计行数件数，统计待补录单价和成本；
     * 「更新」的行也放进问题行列表，方便在预览里核对改了什么。只有正常发货行计入订单数和按日期、店铺的汇总。
     *
     * @param  array<string, mixed>  $r  通过校验的行：new / update / same
     */
    public function addValid(array $r): void
    {
        $status = $r['status'];
        $this->summary['counts'][$status]++;
        if ($status === 'update') {
            $this->addProblem($r, false);
        }
        $line = $r['line'];
        $type = $line['line_type'];
        $this->types[$type]['rows'] = ($this->types[$type]['rows'] ?? 0) + 1;
        $this->types[$type]['qty'] = ($this->types[$type]['qty'] ?? 0) + $line['qty'];
        if (isset($this->changes[$status])) {
            $this->changes[$status]['rows']++;
            $this->changes[$status]['qty'] += $line['qty'];
        }
        if ($line['price_missing']) {
            $this->summary['price_missing']++;
        }
        if ($line['cost_missing']) {
            $this->summary['cost_missing']++;
        }
        if ($type !== ShipLine::TYPE_NORMAL) {
            return;
        }
        $orderId = $line['store_id'].'|'.$line['order_key'];
        $this->orders[$orderId] = true;
        $d = $line['order_date'];
        $this->byDate[$d] ??= ['rows' => 0, 'qty' => 0, 'orders' => []];
        $this->byDate[$d]['rows']++;
        $this->byDate[$d]['qty'] += $line['qty'];
        $this->byDate[$d]['orders'][$orderId] = true;
        $s = $line['store_id'];
        $this->byStore[$s] ??= ['rows' => 0, 'qty' => 0, 'orders' => []];
        $this->byStore[$s]['rows']++;
        $this->byStore[$s]['qty'] += $line['qty'];
        $this->byStore[$s]['orders'][$orderId] = true;
    }

    /**
     * 处理完后汇总成预览统计：各类别行数件数、有效（正常发货）行数件数和订单数、按日期和店铺的汇总、日期范围，以及各种问题清单（按出现次数从多到少）。
     *
     * @return array<string, mixed>
     */
    public function finish(): array
    {
        ksort($this->byDate);
        $stores = Store::query()->whereIn('id', array_keys($this->byStore))->pluck('code', 'id');
        $sortList = function (array $list): array {
            arsort($list);

            return array_map(fn ($k, $v) => ['value' => (string) $k, 'rows' => $v], array_keys($list), $list);
        };
        $types = [];
        foreach (ShipLine::TYPE_NAMES as $type => $name) {
            if (isset($this->types[$type])) {
                $types[] = ['type' => $type, 'name' => $name] + $this->types[$type];
            }
        }
        $byStore = [];
        foreach ($this->byStore as $id => $v) {
            $byStore[] = ['store_id' => $id, 'store' => $stores[$id] ?? '?', 'rows' => $v['rows'], 'qty' => $v['qty'], 'orders' => count($v['orders'])];
        }
        usort($byStore, fn ($a, $b) => $b['qty'] <=> $a['qty']);

        $dates = array_keys($this->byDate);

        return $this->summary + [
            'changes' => $this->changes,
            'line_types' => $types,
            'effective' => [
                'rows' => $this->types[ShipLine::TYPE_NORMAL]['rows'] ?? 0,
                'qty' => $this->types[ShipLine::TYPE_NORMAL]['qty'] ?? 0,
                'orders' => count($this->orders),
            ],
            'by_date' => array_map(fn ($d, $v) => ['date' => $d, 'rows' => $v['rows'], 'qty' => $v['qty'], 'orders' => count($v['orders'])],
                $dates, array_values($this->byDate)),
            'by_store' => $byStore,
            'date_range' => $dates ? [reset($dates), end($dates)] : [null, null],
            'unknown_labels' => $sortList($this->lists['unknown_labels']),
            'missing_skus' => $sortList($this->lists['missing_skus']),
            'denied_stores' => $sortList($this->lists['denied_stores']),
            'unknown_warehouses' => $sortList($this->lists['unknown_warehouses']),
        ];
    }
}
