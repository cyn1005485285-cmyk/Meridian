<?php

namespace App\Services\Import;

use App\Models\ShipLine;
use App\Services\Shipping\LineClassifier;
use HashContext;

/**
 * 一次发货表预览 / 入库过程中的状态和汇总（需求说明 v1.13 3.2「预览页面」）：
 * - 各状态行数（总行数、新增、更新、无变化、失败、无权限、冲突）；
 * - 只保留记录的各类别行数，正常行的行数、件数、下单数；
 * - 订单日期范围、涉及店铺、未登记的平台写法、未建档 SKU、无权限的店铺；
 * - 逐行结果（预览时写进 import_rows）和整份结果的指纹（确认入库时按指纹判断和预览是否一致，v1.10）。
 */
class ShippingRunContext
{
    /** 预览表格的排序：失败、冲突、无权限的行在前（需求说明 3.2「默认先显示失败、冲突、无权限的行」），其次更新、新增、无变化。 */
    public const SORT = ['fail' => 0, 'conflict' => 1, 'denied' => 2, 'update' => 3, 'new' => 4, 'same' => 5];

    /** @var array<string, mixed> */
    public array $summary = [
        'rows' => 0,
        'skipped_blank' => 0,
        'counts' => ['new' => 0, 'update' => 0, 'same' => 0, 'fail' => 0, 'denied' => 0, 'conflict' => 0],
        'price_missing' => 0,
        'cost_missing' => 0,
    ];

    /** @var array<int, array<string, mixed>> 待写进 import_rows 的逐行结果（预览时每满一批写一次库） */
    public array $buffer = [];

    /** @var array<string, array<string, int>> 各种清单：值 => 行数 */
    private array $lists = ['unknown_labels' => [], 'missing_skus' => [], 'denied_stores' => []];

    /** @var array<string, int> 只保留记录的各类别行数（一行有多个类别时每个类别都计） */
    private array $categories = [];

    /** @var array{rows: int, qty: int} 正常行的行数、件数 */
    private array $effective = ['rows' => 0, 'qty' => 0];

    /** @var array<string, true> 正常行的订单（店铺 + 订单键），数下单数用 */
    private array $orders = [];

    /** @var array<string, true> 涉及的店铺（含无权限的行） */
    private array $stores = [];

    /** 订单日期范围（所有认出日期的行） */
    private ?string $dateFrom = null;

    private ?string $dateTo = null;

    /** 整份结果的指纹：逐行累加「页、行号、状态、说明」 */
    private HashContext $hash;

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
    ) {
        $this->hash = hash_init('sha1');
    }

    /**
     * 记一行的结果：计入状态统计和各种清单，累加指纹，并放进待写 import_rows 的缓冲区。
     * 同一文件里完全相同的重复行（dup）计「无变化」，但不再计件数、下单数和类别（只计一次）。
     *
     * @param  array<string, mixed>  $r  ShippingImporter::parseRow 的结果，status 已定
     */
    public function addRow(array $r, int $batchId): void
    {
        $status = $r['status'];
        $this->summary['rows']++;
        $this->summary['counts'][$status]++;
        if (isset($r['list'])) {
            [$list, $value] = $r['list'];
            $this->lists[$list][$value] = ($this->lists[$list][$value] ?? 0) + 1;
        }
        if ($r['store'] !== null) {
            $this->stores[$r['store']] = true;
        }
        $date = $r['view']['date'];
        if ($date !== null) {
            $this->dateFrom = $this->dateFrom === null || $date < $this->dateFrom ? $date : $this->dateFrom;
            $this->dateTo = $this->dateTo === null || $date > $this->dateTo ? $date : $this->dateTo;
        }
        $line = $r['line'];
        if ($line !== null && in_array($status, ['new', 'update', 'same'], true) && empty($r['dup'])) {
            $this->countLine($line);
        }
        hash_update($this->hash, $r['sheet']."\x1f".$r['row']."\x1f".$status."\x1f".$r['message']."\n");

        $data = $r['view'];
        if ($r['raw'] !== null) {
            $data['raw'] = $r['raw'];
        }
        $this->buffer[] = [
            'batch_id' => $batchId, 'sheet' => mb_substr($r['sheet'], 0, 100), 'row_no' => $r['row'], 'status' => $status,
            'store' => $r['store'], 'sort_key' => self::SORT[$status] ?? 9, 'field' => $r['field'],
            'message' => $r['message'] !== null ? mb_substr((string) $r['message'], 0, 1000) : null,
            'ref' => mb_substr((string) $r['ref'], 0, 200),
            'data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        ];
    }

    /**
     * 统计一行要计入的行（新增 / 更新 / 无变化）：只保留记录的按类别计行数；正常行计行数、件数和下单数；统计待补录单价和成本。
     *
     * @param  array<string, mixed>  $line
     */
    private function countLine(array $line): void
    {
        if ($line['price_missing']) {
            $this->summary['price_missing']++;
        }
        if ($line['cost_missing']) {
            $this->summary['cost_missing']++;
        }
        if ($line['categories'] !== '') {
            foreach (explode(',', $line['categories']) as $c) {
                $this->categories[$c] = ($this->categories[$c] ?? 0) + 1;
            }

            return;
        }
        $this->effective['rows']++;
        $this->effective['qty'] += $line['qty'];
        $this->orders[$line['store_id'].'|'.$line['order_key']] = true;
    }

    /** 整份结果的指纹（预览时存进 summary，确认入库时比较）。 */
    public function fingerprint(): string
    {
        return hash_final($this->hash);
    }

    /**
     * 处理完后汇总成预览统计：只保留记录的各类别行数、正常行的行数件数和下单数、日期范围、涉及的店铺，以及各种清单（按行数从多到少）。
     *
     * @return array<string, mixed>
     */
    public function finish(): array
    {
        $sortList = function (array $list): array {
            arsort($list);

            return array_map(fn ($k, $v) => ['value' => (string) $k, 'rows' => $v], array_keys($list), $list);
        };
        $categories = [];
        foreach (ShipLine::TYPE_NAMES as $type => $name) {
            if ($type !== ShipLine::TYPE_NORMAL) {
                $categories[] = ['type' => $type, 'name' => $name, 'rows' => $this->categories[$type] ?? 0];
            }
        }
        $stores = array_keys($this->stores);
        sort($stores);

        return $this->summary + [
            'categories' => $categories,
            'effective' => $this->effective + ['orders' => count($this->orders)],
            'date_range' => [$this->dateFrom, $this->dateTo],
            'stores' => $stores,
            'unknown_labels' => $sortList($this->lists['unknown_labels']),
            'missing_skus' => $sortList($this->lists['missing_skus']),
            'denied_stores' => $sortList($this->lists['denied_stores']),
        ];
    }
}
