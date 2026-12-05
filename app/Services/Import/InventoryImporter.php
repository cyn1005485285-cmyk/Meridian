<?php

namespace App\Services\Import;

use App\Models\ImportBatch;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\DataScope;
use App\Services\Stock\ManualUploadProvider;
use App\Support\Normalize;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * 可用库存表导入（需求说明 v1.14 3.3，D-库存覆盖、D-库存校验、K-合计、K-未建档）：
 * - 找主表：前 10 行里有一行（表头行）同时有「sku」列和至少 3 个已登记的仓库写法；只在没有隐藏的页里找（深度隐藏也算隐藏），
 *   按页签顺序取第一页，其他页跳过（12.1、11.30 可用库存里隐藏的「库龄及仓租情况」等页也符合条件，但不是主表，知识库 03 #64）；
 * - 文件里缺某个仓库的整列：已有 SKU 在这个仓库保留原值，新增 SKU 记 0（知识库 03 #64）；
 * - 只取 11 个仓库的可售列（每个仓库取表头里第一次出现的那一列），原始sku、在途、采购单价等其他列一律忽略；
 * - SKU 为空但有数字的行是表尾合计行，跳过，只用它的「海外仓合计」「总库存合计」和系统相加的数对照；
 * - 行状态：失败（SKU 未建档；同一文件里同一个 SKU 出现多行，几行都失败；有权限的仓库格是非数字、负数、小数或公式出错）、
 *   新增（库里还没有这个 SKU 的库存记录）、有变化（至少一个有权限的仓库和库里不同）、无变化；
 * - 用户只有部分仓库权限时只覆盖有权限的仓库列，其他仓库列忽略，在行说明里提示；
 * - 行内合计列和系统相加不一致只在说明里提示，不判失败；
 * - 确认入库时按当时的库重新算一遍，和预览不同就不入库、刷新预览（v1.10，同发货表）；入库按 SKU 覆盖，见 ManualUploadProvider。
 */
class InventoryImporter
{
    private const SKU_HEADERS = ['sku', '公司sku', '公司sku（仓库sku）'];

    private const OVERSEAS_TOTAL_HEADERS = ['海外仓合计'];

    private const ALL_TOTAL_HEADERS = ['总库存合计', '全渠道总库存合计', '全渠道合计'];

    /** 主表至少要认到几个已登记的仓库列（需求说明 3.3「至少 3 列」）。 */
    private const MIN_WAREHOUSE_COLUMNS = 3;

    /** 找表头看前几行。 */
    private const HEAD_ROWS = 10;

    /** 预览里各状态的排序（失败在前，原型同此）。 */
    private const SORT = ['fail' => 0, 'new' => 1, 'update' => 2, 'same' => 3];

    /** 库存表只有失败一种问题行（没有无权限、冲突）。 */
    public const PROBLEM_STATUSES = ['fail'];

    /** 注入库存来源的「手动上传」实现，入库时由它按 SKU 覆盖。 */
    public function __construct(private readonly ManualUploadProvider $provider) {}

    /**
     * 解析库存表（write = false 是预览，true 是入库）：
     * 1. 找主表和列（findLayout）；找不到报「解析失败」；
     * 2. 逐行解析、判状态（失败 / 新增 / 有变化 / 无变化），每行写进 import_rows（预览页的逐行校验结果）；
     * 3. 入库：先比对预览时的指纹，不同就只刷新预览（返回 changed）；相同就按 SKU 覆盖，import_rows 只留失败行。
     *
     * @return array<string, mixed>
     */
    public function run(ImportBatch $batch, DataScope $scope, bool $write, ?callable $progress = null): array
    {
        $reader = new SpreadsheetReader(Storage::disk('local')->path($batch->stored_path));
        $warehouses = Warehouse::query()->where('is_active', true)->orderBy('sort')->orderBy('id')->get();
        $layout = $this->detect($reader, $warehouses, $batch);
        $progress && $progress(10);

        $allowed = array_flip($scope->warehouseIds());
        $products = Product::query()->get(['sku', 'main_sku', 'set_sku', 'set_index', 'set_total'])
            ->keyBy(fn ($p) => mb_strtoupper($p->sku));

        // 读主表全部数据行（库存表一般几百到几千行，整页放内存）
        $rows = [];
        $footer = null;
        foreach ($reader->rows([$layout['sheet']], null, true) as $r) {
            if ($r['row'] <= $layout['header_row']) {
                continue;
            }
            $v = $r['values'];
            $sku = Normalize::text($v[$layout['sku_col']] ?? null);
            if ($sku === '') {
                // SKU 为空但有数字：表尾合计行（K-合计），跳过；取最后一个这样的行和系统相加的数对照
                if (array_filter($v, fn ($x) => is_int($x) || is_float($x))) {
                    $footer = ['row' => $r['row'],
                        'overseas' => $layout['overseas_col'] !== null ? Normalize::number($v[$layout['overseas_col']] ?? null)[0] : null,
                        'all' => $layout['all_col'] !== null ? Normalize::number($v[$layout['all_col']] ?? null)[0] : null];
                }

                continue;
            }
            $rows[] = ['row' => $r['row'], 'sku' => $sku, 'values' => $v];
        }
        $progress && $progress(30);

        // 同一文件里同一个 SKU 出现多行（不区分大小写）：几行都失败（D-库存校验）
        $byKey = [];
        foreach ($rows as $r) {
            $byKey[mb_strtoupper($r['sku'])][] = $r['row'];
        }

        // 库里现有库存（只查文件里出现的、已建档的 SKU）
        $skus = [];
        foreach ($rows as $r) {
            $p = $products->get(mb_strtoupper($r['sku']));
            if ($p) {
                $skus[] = $p->sku;
            }
        }
        $known = [];
        $current = [];
        foreach (array_chunk(array_unique($skus), 1000) as $part) {
            foreach (DB::table('stock_items')->whereIn('sku', $part)->pluck('sku') as $s) {
                $known[$s] = true;
            }
            foreach (DB::table('stock_levels')->whereIn('sku', $part)->get(['sku', 'warehouse_id', 'qty']) as $l) {
                $current[$l->sku][(int) $l->warehouse_id] = (int) $l->qty;
            }
        }

        $counts = ['new' => 0, 'update' => 0, 'same' => 0, 'fail' => 0];
        $system = ['overseas' => 0, 'all' => 0];
        $lines = [];
        $records = [];
        $hash = hash_init('sha1');
        $missing = [];
        $mismatch = 0;
        foreach ($rows as $r) {
            $res = $this->parseRow($r, $layout, $allowed, $products, $byKey, $known, $current);
            $counts[$res['status']]++;
            if ($res['status'] === 'fail') {
                if ($res['field'] === 'SKU' && ! $products->has(mb_strtoupper($r['sku']))) {
                    $missing[$r['sku']] = true;
                }
            } else {
                $system['overseas'] += $res['data']['overseas'];
                $system['all'] += $res['data']['all'];
                $lines[$res['sku']] = $res['apply'];
                $mismatch += $res['mismatch'] ? 1 : 0;
            }
            hash_update($hash, $r['row'].'|'.$res['status'].'|'.$res['message'].'|'.json_encode($res['data']['changes'] ?? [])."\n");
            $records[] = [
                'batch_id' => $batch->id, 'sheet' => $layout['sheet'], 'row_no' => $r['row'], 'status' => $res['status'],
                'field' => $res['field'], 'message' => $res['message'], 'ref' => mb_substr($r['sku'], 0, 190),
                'data' => json_encode($res['data'], JSON_UNESCAPED_UNICODE), 'store' => null, 'sort_key' => self::SORT[$res['status']],
            ];
        }
        $progress && $progress(60);

        $stockDate = $batch->created_at?->timezone('Asia/Shanghai')->format('Y-m-d') ?? now('Asia/Shanghai')->format('Y-m-d');
        $summary = [
            'sheet' => $layout['sheet'],
            'header_row' => $layout['header_row'],
            'skipped_sheets' => $layout['skipped'],
            'rows' => count($rows),
            'counts' => $counts,
            'stock_date' => $stockDate,
            'warehouses' => array_values(array_map(fn ($w) => ['id' => $w->id, 'name' => $w->name, 'kind' => $w->kind, 'allowed' => isset($allowed[$w->id])], $layout['columns'])),
            'ignored_warehouses' => array_values(array_map(fn ($w) => $w->name, array_filter($layout['columns'], fn ($w) => ! isset($allowed[$w->id])))),
            'missing_warehouses' => $layout['missing'],
            'footer' => $footer,
            'system' => $system,
            'total_mismatch_rows' => $mismatch,
            'missing_skus' => array_map(fn ($s) => ['value' => $s], array_keys($missing)),
            'fingerprint' => hash_final($hash),
        ];

        if ($write && ($batch->summary['fingerprint'] ?? null) !== $summary['fingerprint']) {
            // 预览后库里的库存或商品清单变了：不入库，按最新结果刷新预览（v1.10）
            $this->saveRows($batch, $records);

            return $summary + ['changed' => true];
        }
        if (! $write) {
            $this->saveRows($batch, $records);

            return $summary;
        }
        DB::transaction(function () use ($lines, $stockDate, $batch) {
            $this->provider->overwrite($lines, $stockDate, $batch->id, $batch->user_id);
            // 入库后 import_rows 只留失败行（批次详情的问题行、失败文件用）
            $batch->rows()->whereNotIn('status', self::PROBLEM_STATUSES)->delete();
        });
        $progress && $progress(100);

        return $summary;
    }

    /**
     * 解析一行，判状态（纯计算，不写库）。返回：
     * status、field、message（失败原因或提示）、sku（商品清单里的写法）、apply（要覆盖的仓库 => 数量，只含有权限的仓库）、
     * data（预览显示：所属主 SKU、变化列表、海外仓合计、全渠道合计）、mismatch（行内合计列和系统相加不一致）。
     *
     * @param  array{row: int, sku: string, values: array<int, mixed>}  $r
     * @param  array<string, mixed>  $layout
     * @param  array<int, int>  $allowed  有权限的仓库 ID（作键）
     * @param  Collection<string, Product>  $products
     * @param  array<string, array<int, int>>  $byKey  大写 SKU => 出现的行号
     * @param  array<string, bool>  $known  有库存记录的 SKU
     * @param  array<string, array<int, int>>  $current  SKU => [仓库 ID => 当前可售数]
     * @return array<string, mixed>
     */
    private function parseRow(array $r, array $layout, array $allowed, $products, array $byKey, array $known, array $current): array
    {
        $fail = fn (string $field, string $msg) => ['status' => 'fail', 'field' => $field, 'message' => $msg, 'sku' => $r['sku'],
            'apply' => [], 'mismatch' => false, 'data' => ['raw' => $field === 'SKU' ? $r['sku'] : null]];
        $p = $products->get(mb_strtoupper($r['sku']));
        if (! $p) {
            return $fail('SKU', "公司 SKU「{$r['sku']}」未建档，请先在商品清单建档后重新上传");
        }
        $dups = $byKey[mb_strtoupper($r['sku'])];
        if (count($dups) > 1) {
            $where = count($dups) === 2 ? "两行（第 {$dups[0]} 行和第 {$dups[1]} 行），两行都失败"
                : count($dups).' 行（第 '.implode('、', $dups).' 行），都失败';

            return $fail('SKU', "同一文件里 {$r['sku']} 出现{$where}");
        }

        $qty = [];
        foreach ($layout['columns'] as $col => $w) {
            $raw = $r['values'][$col] ?? null;
            // 说明格式（知识库 03 #64）：「F 列 商仓美西：「12.5」不是整数」
            $label = HeaderMatcher::colLetter($col).' 列 '.$w->name;
            // 只校验要取的列，也就是有权限的仓库可售列；没权限的仓库列不覆盖、不校验，里面有错误值也不影响这一行（知识库 03 #64）。
            // 它的数照常读出来，只用于行内合计和「无权限的仓库列已忽略」的提示；认不出的按 0
            if (! isset($allowed[$w->id])) {
                [$n, $bad] = $raw instanceof CellError ? [null, true] : Normalize::number($raw);
                $qty[$w->id] = $bad || $n === null ? 0 : (int) $n;

                continue;
            }
            // 公式错误值（#N/A、#REF! 等）按非数字判失败，不能悄悄当 0（D-库存校验，知识库 03 #64）
            if ($raw instanceof CellError) {
                return ['data' => ['raw' => $raw->raw]] + $fail($w->name, "{$label}：「{$raw->raw}」不是数字");
            }
            [$n, $bad] = Normalize::number($raw);
            $text = Normalize::text($raw);
            $problem = $bad ? '不是数字' : ($n !== null && $n < 0 ? '是负数' : ($n !== null && (float) $n !== floor((float) $n) ? '不是整数' : null));
            if ($problem !== null) {
                return ['data' => ['raw' => $text]] + $fail($w->name, "{$label}：「{$text}」{$problem}");
            }
            $qty[$w->id] = (int) ($n ?? 0);
        }

        $isNew = ! isset($known[$p->sku]);
        $cur = $current[$p->sku] ?? [];
        $apply = [];
        $changes = [];
        $ignored = [];
        $overseas = 0;
        $all = 0;
        foreach ($layout['columns'] as $w) {
            $to = $qty[$w->id];
            $all += $to;
            if ($w->kind === 'overseas') {
                $overseas += $to;
            }
            $from = $cur[$w->id] ?? 0;
            if (! isset($allowed[$w->id])) {
                if ($from !== $to) {
                    $ignored[] = $w->name;
                }

                continue;
            }
            $apply[$w->id] = $to;
            if ($isNew ? $to !== 0 : $from !== $to) {
                $changes[] = ['w' => $w->id, 'name' => $w->name, 'from' => $from, 'to' => $to];
            }
        }
        $status = $isNew ? 'new' : ($changes ? 'update' : 'same');

        // 说明：无权限的仓库列已忽略；表里的合计列和系统相加不一致（只提示，不判失败）
        $notes = [];
        if ($ignored) {
            $notes[] = '无权限的仓库列已忽略：'.implode('、', $ignored);
        }
        $mismatch = false;
        foreach ([['overseas_col', '海外仓合计', $overseas], ['all_col', '总库存合计', $all]] as [$key, $name, $sum]) {
            if ($layout[$key] === null) {
                continue;
            }
            // 合计列是错误值或认不出的数，也按「和系统相加不一致」只提示（知识库 03 #64）；空着不提示
            $cell = $r['values'][$layout[$key]] ?? null;
            [$fv, $bad] = $cell instanceof CellError ? [null, true] : Normalize::number($cell);
            if ($bad || ($fv !== null && (int) round((float) $fv) !== $sum)) {
                $mismatch = true;
                $notes[] = "表里{$name} ".Normalize::text($cell)."，系统相加 {$sum}";
            }
        }

        return [
            'status' => $status, 'field' => null, 'message' => implode('；', $notes), 'sku' => $p->sku, 'apply' => $apply, 'mismatch' => $mismatch,
            'data' => ['main' => $p->main_sku, 'set' => $p->set_sku ? [$p->set_sku, $p->set_index, $p->set_total] : null,
                'changes' => $changes, 'overseas' => $overseas, 'all' => $all],
        ];
    }

    /**
     * 找主表：每页前 10 行里找表头（findLayout），取第一个可见的符合条件的页；其他页记为跳过（页名和原因，预览提示条用）。
     * 工作表列表记到批次的 sheets 字段（导入记录显示导入页）。
     *
     * @param  Collection<int, Warehouse>  $warehouses
     * @return array<string, mixed>
     */
    private function detect(SpreadsheetReader $reader, $warehouses, ImportBatch $batch): array
    {
        $whByHeader = [];
        foreach ($warehouses as $w) {
            foreach ([$w->name, ...($w->header_aliases ?? [])] as $h) {
                $whByHeader[Normalize::header($h)] ??= $w;
            }
        }
        $layout = null;
        $sheets = [];
        $skipped = [];
        foreach ($reader->heads(self::HEAD_ROWS) as $name => $head) {
            $name = (string) $name;
            $found = $this->findLayout($head['rows'], $whByHeader);
            $sheets[] = ['name' => $name, 'visible' => $head['visible'], 'usable' => $found !== null, 'header_row' => $found['header_row'] ?? null];
            if ($found && ! $layout && $head['visible']) {
                $layout = $found + ['sheet' => $name];

                continue;
            }
            $skipped[] = ['name' => $name, 'reason' => ! $head['visible'] ? '隐藏页' : ($found ? '已经取了前面的主表' : '不是可用库存表')];
        }
        $batch->forceFill(['sheets' => $sheets]);
        if (! $layout) {
            throw new ImportProblem('找不到库存主表（隐藏的页不算）：前 10 行里要有一行同时有「sku」列和至少 3 个已登记的仓库列（如 大健云美西、一诺美西）');
        }
        $inFile = array_map(fn ($w) => $w->id, $layout['columns']);
        $layout['missing'] = $warehouses->filter(fn ($w) => ! in_array($w->id, $inFile, true))->pluck('name')->values()->all();
        $layout['skipped'] = $skipped;

        return $layout;
    }

    /**
     * 在表头前几行里找主表的布局：有 SKU 列，且至少 3 个已登记的仓库列。每个仓库取表头里第一次出现的那一列，
     * 没登记的列（原始sku、在途、采购单价等）忽略；同时记下「海外仓合计」「总库存合计」列（只用来提示行内合计不一致）。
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
        foreach ($rows as $rowNo => $values) {
            $skuCol = null;
            $columns = [];
            $overseasCol = null;
            $allCol = null;
            foreach ($values as $i => $v) {
                $h = Normalize::header($v);
                if ($h === '') {
                    continue;
                }
                if ($skuCol === null && in_array($h, $skuHeaders, true)) {
                    $skuCol = $i;
                } elseif ($overseasCol === null && in_array($h, $overseasHeaders, true)) {
                    $overseasCol = $i;
                } elseif ($allCol === null && in_array($h, $allHeaders, true)) {
                    $allCol = $i;
                } elseif (isset($whByHeader[$h]) && ! in_array($whByHeader[$h], $columns, true)) {
                    $columns[$i] = $whByHeader[$h];
                }
            }
            if ($skuCol !== null && count($columns) >= self::MIN_WAREHOUSE_COLUMNS) {
                return ['header_row' => (int) $rowNo, 'sku_col' => $skuCol, 'columns' => $columns, 'overseas_col' => $overseasCol, 'all_col' => $allCol];
            }
        }

        return null;
    }

    /**
     * 把这次解析的逐行结果写进 import_rows（先删掉这个批次原来的行）。
     *
     * @param  array<int, array<string, mixed>>  $records
     */
    private function saveRows(ImportBatch $batch, array $records): void
    {
        $batch->rows()->delete();
        foreach (array_chunk($records, 1000) as $part) {
            DB::table('import_rows')->insert($part);
        }
    }

    /**
     * 生成失败文件（需求说明 3.3「可下载失败文件，改好后另存上传」）：原表格式，只有主表的表头和失败行，
     * 最后加一列「失败原因」；表头上面的行和空行照原样保留，表头还在原来的行号。
     */
    public function writeFailureFile(ImportBatch $batch, string $path): void
    {
        $reasons = [];
        foreach ($batch->rows()->whereIn('status', self::PROBLEM_STATUSES)->orderBy('id')->cursor() as $p) {
            $reasons[(int) $p->row_no] = '失败：'.$p->message;
        }
        $sheet = (string) ($batch->summary['sheet'] ?? '');
        $headerRow = (int) ($batch->summary['header_row'] ?? 1);
        $reader = new SpreadsheetReader(Storage::disk('local')->path($batch->stored_path));
        $dateStyle = new Style(format: 'yyyy-mm-dd');
        $cells = fn (array $values) => array_map(fn ($v) => $v instanceof DateTimeInterface ? Cell::fromValue($v, $dateStyle)
            : Cell::fromValue($v instanceof CellError ? $v->raw : $v), $values);

        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName($sheet !== '' ? $sheet : '失败行');
        $width = 0;
        $next = 1;
        if ($sheet !== '') {
            foreach ($reader->rows([$sheet], null, true) as $r) {
                if ($r['row'] <= $headerRow) {
                    // 读的时候跳过了空行，这里补上，让表头还在原来的行号
                    for (; $next < $r['row']; $next++) {
                        $writer->addRow(new Row([]));
                    }
                    $next++;
                    if ($r['row'] === $headerRow) {
                        $width = count($r['values']);
                        $writer->addRow(new Row($cells([...$r['values'], '失败原因'])));
                    } else {
                        $writer->addRow(new Row($cells($r['values'])));
                    }

                    continue;
                }
                if (isset($reasons[$r['row']])) {
                    $writer->addRow(new Row($cells([...array_pad($r['values'], $width, null), $reasons[$r['row']]])));
                }
            }
        }
        $writer->close();
    }
}
