<?php

namespace App\Services\Import;

use App\Models\ImportBatch;
use App\Models\Product;
use App\Models\StockSnapshot;
use App\Models\Warehouse;
use App\Services\Stock\ManualUploadProvider;
use App\Support\Normalize;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * 可用库存表导入：一行一个公司 SKU，SKU 列之后到「海外仓合计」之前是各仓可用数量。
 * - 空格按 0；表尾合计行（SKU 为空）跳过；合计由系统按各仓相加，表里的合计列只用来核对。
 * - 公司 SKU 必须在商品清单里；同一 SKU 出现两次时后一行不导入。
 * - 确认后生成一份新的库存快照，覆盖成为当前库存。
 */
class InventoryImporter
{
    private const SKU_HEADERS = ['sku', '公司sku', '公司sku（仓库sku）'];

    private const OVERSEAS_TOTAL_HEADERS = ['海外仓合计'];

    private const ALL_TOTAL_HEADERS = ['总库存合计', '全渠道总库存合计', '全渠道合计'];

    private const IGNORED_HEADERS = ['序号', '原始sku', '备注'];

    /** 注入库存来源的「手动上传」实现，入库时由它写库存快照。 */
    public function __construct(private readonly ManualUploadProvider $provider) {}

    /**
     * 解析库存表（write = false 是预览，true 是入库）：
     * 1. 在各工作表前 5 行里找表头：有 SKU 列、且至少两个已登记的仓库列；没指定工作表时取第一个可见的；
     * 2. 表头里有没登记的仓库列就整份文件报错，先去登记仓库；
     * 3. 逐行校验：SKU 为空的（表尾合计行）跳过，SKU 不在商品清单的判失败，同一 SKU 出现两次后一行判冲突；
     * 4. 系统按各仓相加算合计，和表里的合计列不一致的行记下来；
     * 5. 入库时生成一份新快照（v0.1.0 的做法，v1 起改为按 SKU 覆盖，恢复导入时调整）。问题行写进 import_rows。
     *
     * @return array<string, mixed>
     */
    public function run(ImportBatch $batch, bool $write): array
    {
        $reader = new SpreadsheetReader(Storage::disk('local')->path($batch->stored_path));
        $heads = $reader->heads(5);
        $warehouses = Warehouse::query()->where('is_active', true)->orderBy('sort')->orderBy('id')->get();
        $whByHeader = [];
        foreach ($warehouses as $w) {
            $whByHeader[Normalize::header($w->name)] = $w;
            foreach ($w->header_aliases ?? [] as $alias) {
                $whByHeader[Normalize::header($alias)] = $w;
            }
        }

        $wanted = $batch->options['sheet'] ?? null;
        $layout = null;
        $sheetsInfo = [];
        foreach ($heads as $name => $head) {
            $found = $this->findLayout($head['rows'], $whByHeader);
            $sheetsInfo[] = ['name' => (string) $name, 'visible' => $head['visible'], 'usable' => $found !== null];
            if ($found && ! $layout && ($wanted === null ? $head['visible'] : (string) $name === $wanted)) {
                $layout = $found + ['sheet' => (string) $name];
            }
        }
        $batch->forceFill(['sheets' => $sheetsInfo]);
        if (! $layout) {
            throw new ImportProblem('没有找到可用库存表：表头需要有「sku」列和已登记的仓库列（如 大健云美西、一诺美西）');
        }
        if ($layout['unknown_columns']) {
            throw new ImportProblem('库存表里有未登记的仓库列：'.implode('、', $layout['unknown_columns'])
                .'。请先在「仓库」里添加这个仓库，或给已有仓库加上这个写法，再重新预览', 'unknown_warehouse',
                ['columns' => $layout['unknown_columns']]);
        }

        $products = [];
        foreach (Product::query()->pluck('sku') as $sku) {
            $products[mb_strtoupper($sku)] = $sku;
        }

        $counts = ['rows' => 0, 'ok' => 0, 'fail' => 0, 'conflict' => 0, 'skipped_total_rows' => 0];
        $problems = [];
        $seen = [];
        $lines = [];
        $whTotals = array_fill_keys(array_map(fn ($w) => $w->id, $layout['columns']), 0);
        $fileTotals = ['overseas' => 0, 'all' => 0];
        $totalMismatch = 0;
        $missingSkus = [];

        foreach ($reader->rows([$layout['sheet']]) as $r) {
            if ($r['row'] <= $layout['header_row']) {
                continue;
            }
            $v = $r['values'];
            $skuRaw = Normalize::text($v[$layout['sku_col']] ?? null);
            if ($skuRaw === '') {
                $counts['skipped_total_rows']++;

                continue;
            }
            $counts['rows']++;
            $problem = fn (string $status, string $field, string $msg) => [
                'sheet' => $layout['sheet'], 'row' => $r['row'], 'status' => $status, 'field' => $field, 'message' => $msg, 'ref' => $skuRaw,
            ];
            $sku = $products[mb_strtoupper($skuRaw)] ?? null;
            if ($sku === null) {
                $counts['fail']++;
                $missingSkus[$skuRaw] = true;
                $problems[] = $problem('fail', 'SKU', "公司SKU「{$skuRaw}」不在商品清单里，请先建档后重新上传");

                continue;
            }
            if (isset($seen[$sku])) {
                $counts['conflict']++;
                $problems[] = $problem('conflict', 'SKU', "SKU 与第 {$seen[$sku]} 行重复，这一行未导入");

                continue;
            }
            $qtys = [];
            $bad = null;
            foreach ($layout['columns'] as $col => $wh) {
                [$n, $isBad] = Normalize::number($v[$col] ?? null);
                if ($isBad || ($n !== null && ($n < 0 || (float) $n !== floor((float) $n)))) {
                    $bad = HeaderMatcher::colLetter($col).' '.$wh->name.'：「'.Normalize::text($v[$col]).'」不是非负整数';
                    break;
                }
                $qtys[$wh->id] = (int) ($n ?? 0);
            }
            if ($bad) {
                $counts['fail']++;
                $problems[] = $problem('fail', '数量', $bad);

                continue;
            }
            $seen[$sku] = $r['row'];
            $counts['ok']++;
            $overseas = 0;
            $all = 0;
            foreach ($qtys as $whId => $q) {
                $whTotals[$whId] += $q;
                $all += $q;
                if ($layout['kinds'][$whId] === 'overseas') {
                    $overseas += $q;
                }
            }
            $fileTotals['overseas'] += $overseas;
            $fileTotals['all'] += $all;
            foreach (['overseas_col' => $overseas, 'all_col' => $all] as $key => $computed) {
                if ($layout[$key] !== null) {
                    [$fv] = Normalize::number($v[$layout[$key]] ?? null);
                    if ($fv !== null && (int) $fv !== $computed) {
                        $totalMismatch++;
                        break;
                    }
                }
            }
            $lines[$sku] = $qtys;
        }

        $current = StockSnapshot::current();
        $asOf = $batch->options['as_of_date'] ?? null;
        $summary = [
            'sheet' => $layout['sheet'],
            'counts' => $counts,
            'sku_count' => count($lines),
            'overseas_qty' => $fileTotals['overseas'],
            'total_qty' => $fileTotals['all'],
            'warehouses' => array_values(array_map(fn ($w) => [
                'id' => $w->id, 'name' => $w->name, 'kind' => $w->kind, 'qty' => $whTotals[$w->id],
            ], $layout['columns'])),
            'total_mismatch_rows' => $totalMismatch,
            'missing_skus' => array_map(fn ($s) => ['value' => $s, 'rows' => 1], array_keys($missingSkus)),
            'as_of_date' => $asOf,
            'current' => $current ? [
                'id' => $current->id, 'as_of_date' => $current->as_of_date->format('Y-m-d'),
                'sku_count' => $current->sku_count, 'total_qty' => $current->total_qty, 'overseas_qty' => $current->overseas_qty,
            ] : null,
            'older_than_current' => $current && $asOf && $asOf < $current->as_of_date->format('Y-m-d'),
        ];

        if ($write) {
            if (! $lines) {
                throw new ImportProblem('没有可导入的库存行');
            }
            DB::transaction(function () use ($batch, $lines, $asOf, &$summary) {
                $snapshot = $this->provider->store($lines, $asOf ?? now()->format('Y-m-d'), $batch->id, $batch->user_id);
                $summary['snapshot_id'] = $snapshot->id;
            });
        }

        $batch->rows()->delete();
        foreach (array_chunk($problems, 1000) as $part) {
            DB::table('import_rows')->insert(array_map(fn ($p) => [
                'batch_id' => $batch->id, 'sheet' => $p['sheet'], 'row_no' => $p['row'], 'status' => $p['status'],
                'field' => $p['field'], 'message' => $p['message'], 'ref' => $p['ref'], 'data' => null,
            ], $part));
        }

        return $summary;
    }

    /** 撤销：删除这次导入生成的快照，当前库存回到上一份 */
    public function revoke(ImportBatch $batch): array
    {
        $deleted = StockSnapshot::query()->where('batch_id', $batch->id)->delete();

        return ['deleted_snapshots' => $deleted];
    }

    /**
     * 在表头前几行里找库存表的布局：先找 SKU 列，再往右认仓库列，遇到「海外仓合计」「全渠道合计」之后的列不再当仓库。
     * 找到至少两个仓库列才算；返回表头行号、SKU 列、各仓所在列、合计列位置，以及没登记的列。
     *
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<string, Warehouse>  $whByHeader
     * @return array<string, mixed>|null
     */
    private function findLayout(array $rows, array $whByHeader): ?array
    {
        $skuHeaders = array_map(fn ($h) => Normalize::header($h), self::SKU_HEADERS);
        $overseasHeaders = array_map(fn ($h) => Normalize::header($h), self::OVERSEAS_TOTAL_HEADERS);
        $allHeaders = array_map(fn ($h) => Normalize::header($h), self::ALL_TOTAL_HEADERS);
        $ignored = array_map(fn ($h) => Normalize::header($h), self::IGNORED_HEADERS);
        foreach ($rows as $rowNo => $values) {
            $skuCol = null;
            foreach ($values as $i => $v) {
                if (in_array(Normalize::header($v), $skuHeaders, true)) {
                    $skuCol = $i;
                    break;
                }
            }
            if ($skuCol === null) {
                continue;
            }
            $columns = [];
            $kinds = [];
            $unknown = [];
            $overseasCol = null;
            $allCol = null;
            $afterTotals = false;
            foreach ($values as $i => $v) {
                if ($i <= $skuCol) {
                    continue;
                }
                $h = Normalize::header($v);
                if ($h === '') {
                    continue;
                }
                if (in_array($h, $overseasHeaders, true)) {
                    $overseasCol = $i;
                    $afterTotals = true;
                } elseif (in_array($h, $allHeaders, true)) {
                    $allCol = $i;
                    $afterTotals = true;
                } elseif (isset($whByHeader[$h])) {
                    if (! $afterTotals) {
                        $columns[$i] = $whByHeader[$h];
                        $kinds[$whByHeader[$h]->id] = $whByHeader[$h]->kind;
                    }
                } elseif (! $afterTotals && ! in_array($h, $ignored, true)) {
                    $unknown[] = HeaderMatcher::colLetter($i).' 列「'.Normalize::text($v).'」';
                }
            }
            if (count($columns) >= 2) {
                return ['header_row' => $rowNo, 'sku_col' => $skuCol, 'columns' => $columns, 'kinds' => $kinds,
                    'overseas_col' => $overseasCol, 'all_col' => $allCol, 'unknown_columns' => $unknown];
            }
        }

        return null;
    }
}
