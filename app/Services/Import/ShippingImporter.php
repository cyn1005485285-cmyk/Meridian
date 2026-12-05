<?php

namespace App\Services\Import;

use App\Models\ImportBatch;
use App\Models\Product;
use App\Models\RecordChange;
use App\Models\ShipLine;
use App\Models\ShipLineContact;
use App\Services\DataScope;
use App\Services\SettingsService;
use App\Services\Shipping\LineClassifier;
use App\Services\Shipping\OrderRules;
use App\Support\ExcelDate;
use App\Support\Normalize;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Throwable;

/**
 * 发货情况表导入（需求说明 v1.13 3.2）：
 * - 唯一键「店铺 + 完整订单号 + 客户名称」，同键以最新上传为准，保留修改前后值（K-去重）；单价、成本在新表为空时保留原值（K-单价、K-成本）；
 * - 行类别按 K-类别、D-非真实、D-换货 判断，一行可以有多个类别（D-多类别）；只有正常行计入出库、动销和下单数；
 * - 公司 SKU 不在商品清单的行失败（K-未建档）；数量、订单日期为空时，只保留记录的行放行、正常行失败（D-空数量日期）；
 * - 同一文件里同键、内容不同的行全部标「冲突」都不入库；完全相同的重复行只计一次；
 * - 确认入库时按当时的库重新校验，结果和预览不一致就不入库、刷新预览（v1.10）；不做撤销（D-无撤销）。
 *
 * 文件读两遍：第一遍只找同一文件里的重复和冲突（还统计各业务页的行数、日期范围）；第二遍逐行判状态，按块（每块 CHUNK 行）比对库里的数据。
 * 几十万行的历史文件也不会占满内存。
 */
class ShippingImporter
{
    private const CHUNK = 2000;

    /**
     * 表头写法（不区分大小写、忽略空格和常见标点），按表头名称找列，不按固定列字母。
     *
     * @var array<string, array<int, string>>
     */
    public const ALIASES = [
        'seq' => ['序号'],
        'wh' => ['海外仓', '仓库', '发货仓', '出库仓'],
        'mark' => ['发', '标记', '发货标记'],
        'ship_date' => ['发货日期', '实际发货日期'],
        'label' => ['平台', '店铺', '平台/店铺', '平台店铺'],
        'order_date' => ['订单日期', '下单日期', '订单日期（中国时间）', '订单日期中国时间'],
        'order_no' => ['订单号', 'po', 'po号', 'ponumber'],
        'tracking' => ['物流单号', '跟踪号', 'trackingno', 'trackingnumber'],
        'psku' => ['平台sku', '店铺sku', 'vendorsku'],
        'sku' => ['公司sku', '公司sku（仓库sku）', '仓库sku'],
        'k' => ['单量'],
        'qty' => ['数量'],
        'cost' => ['cost', '成本'],
        'price' => ['price', '单价'],
        'cust_name' => ['客户名称', '客户姓名', '收件人'],
        'address1' => ['地址', '地址1', '客户地址'],
        'address2' => ['地址2'],
        'city' => ['城市'],
        'state' => ['州', '洲', '州/洲'],
        'zip' => ['邮编'],
        'phone' => ['联系电话', '电话'],
    ];

    /** 业务页必须有的表头（需求说明 3.2「文件要求」）。 */
    public const REQUIRED = ['label', 'order_date', 'order_no', 'sku', 'qty'];

    /** 问题行「字段」列显示的名称。 */
    public const FIELD_NAMES = [
        'wh' => '海外仓', 'mark' => '标记', 'ship_date' => '发货日期', 'label' => '平台', 'order_date' => '订单日期',
        'order_no' => '订单号', 'tracking' => '物流单号', 'psku' => '平台sku', 'sku' => '公司sku', 'k' => '单量',
        'qty' => '数量', 'cost' => 'cost', 'price' => 'price', 'cust_name' => '客户名称',
    ];

    /** 「更新」说明里的字段名（需求说明 3.2：`物流单号：空 → 1ZC…`）。 */
    private const DIFF_NAMES = [
        'label_raw' => '平台', 'categories' => '行类别', 'order_date' => '订单日期', 'order_date_note' => '订单日期附注',
        'ship_date_raw' => '发货日期', 'tracking_no' => '物流单号', 'platform_sku' => '平台sku', 'sku' => '公司sku',
        'qty' => '数量', 'unit_cost' => '成本', 'unit_price' => '单价', 'currency' => '币种', 'wh_raw' => '仓库',
        'mark' => '标记', 'order_count_raw' => '单量', 'contact' => '客户地址电话',
    ];

    /** 这些字段变化不算「更新」：行在表里换了位置、派生字段（由其他字段算出）不影响业务数据。 */
    private const IGNORE_IN_COMPARE = ['source_sheet', 'source_row', 'wh_name', 'parent_no', 'order_key', 'customer_name',
        'price_missing', 'cost_missing', 'ship_date', 'line_type'];

    /** 问题行的状态（失败文件只含这几种，3.2「失败文件」）。 */
    public const PROBLEM_STATUSES = ['fail', 'denied', 'conflict'];

    /** 状态的中文名（失败文件的「失败原因」列前缀）。 */
    public const STATUS_NAMES = ['fail' => '失败', 'denied' => '无权限', 'conflict' => '冲突'];

    /** 注入系统参数服务（补发、送测关键字，非真实发货关键词，物流单号的空值写法等都从系统参数读）。 */
    public function __construct(private readonly SettingsService $settings) {}

    /**
     * 识别业务页：前 10 行里能找到「平台、订单日期、订单号、公司sku、数量」表头的工作表。
     *
     * @return array<int, array{name: string, visible: bool, header_row: int, cols: array<string, int>}>
     */
    public function detectSheets(SpreadsheetReader $reader): array
    {
        $out = [];
        foreach ($reader->heads(10) as $name => $head) {
            [$hdrRow, $cols] = HeaderMatcher::find($head['rows'], self::ALIASES, self::REQUIRED);
            if ($hdrRow === null) {
                continue;
            }
            // C 列标记：表头为空时也当作标记列
            if (! isset($cols['mark'])) {
                $hdr = $head['rows'][$hdrRow];
                if (array_key_exists(2, $hdr) && Normalize::isBlank($hdr[2]) && ! in_array(2, $cols, true)) {
                    $cols['mark'] = 2;
                }
            }
            $out[] = ['name' => (string) $name, 'visible' => $head['visible'], 'header_row' => $hdrRow, 'cols' => $cols];
        }

        return $out;
    }

    /**
     * 预览（$write=false）或入库（$write=true），两者走同一套逻辑。
     * 预览：逐行结果写进 import_rows，统计和指纹存进 summary，各页的行数、日期范围写进批次的 sheets（第 2 步「选择业务页」用）。
     * 入库：在一个事务里写库；整份结果的指纹和预览时不同（预览后库里的数据、主数据或授权变了），就回滚、重新预览，返回 changed = true。
     * 入库成功后 import_rows 只留失败、无权限、冲突的行（导入记录的问题行，3.5）。
     *
     * @param  callable(int): void|null  $progress  进度回调（0～99）
     * @return array<string, mixed> 汇总
     */
    public function run(ImportBatch $batch, DataScope $scope, bool $write, ?callable $progress = null): array
    {
        $reader = new SpreadsheetReader(Storage::disk('local')->path($batch->stored_path));
        $sheets = $this->detectSheets($reader);
        if (! $sheets) {
            throw new ImportProblem('没有找到发货情况表的业务页：表头需要包含「平台、订单日期、订单号、公司sku、数量」');
        }
        $selected = $batch->options['sheets'] ?? null;
        $bySheet = [];
        foreach ($sheets as $s) {
            if ($selected === null || in_array($s['name'], $selected, true)) {
                $bySheet[$s['name']] = $s;
            }
        }
        if (! $bySheet) {
            throw new ImportProblem('请至少选择一个业务页');
        }
        $ctx = new ShippingRunContext(
            classifier: new LineClassifier($this->settings),
            products: $this->productIndex(),
            scopeStoreIds: array_flip($scope->storeIds()),
        );

        // 进度：两遍各占一半；总行数按工作表的 dimension 估算，估不出来时第二遍按第一遍数出的行数算
        $estimate = $reader->estimateRows(array_keys($bySheet));
        $report = function (int $done, int $total) use ($progress) {
            if ($progress && $total > 0) {
                $progress(min(99, intdiv($done * 100, $total)));
            }
        };

        // 第一遍：找同一文件里的重复、冲突，统计各页行数和日期范围（估不出总行数时这一遍不报进度）
        $scan = $this->scan($reader, $bySheet, $ctx, fn (int $n) => $estimate !== null ? $report($n, 2 * $estimate) : null);
        $total = $estimate ?? $scan['rows'];

        $process = function () use ($reader, $bySheet, $ctx, $batch, $write, $scan, $report, $total) {
            $chunk = [];
            $seen = 0;
            foreach ($reader->rows(array_keys($bySheet)) as $r) {
                $sheet = $bySheet[$r['sheet']];
                if ($r['row'] <= $sheet['header_row']) {
                    continue;
                }
                $parsed = $this->parseRow($r['sheet'], $r['row'], $r['values'], $sheet['cols'], $ctx);
                if ($parsed === null) {
                    $ctx->summary['skipped_blank']++;

                    continue;
                }
                $chunk[] = $parsed;
                if (count($chunk) >= self::CHUNK) {
                    $this->processChunk($chunk, $ctx, $batch, $write, $scan);
                    $seen += count($chunk);
                    $chunk = [];
                    $report($total + $seen, 2 * $total);
                }
            }
            if ($chunk !== []) {
                $this->processChunk($chunk, $ctx, $batch, $write, $scan);
            }
        };

        if ($write) {
            DB::beginTransaction();
            try {
                $process();
                $fingerprint = $ctx->fingerprint();
                if ($fingerprint !== ($batch->summary['fingerprint'] ?? null)) {
                    // 预览后数据有变化：这次不入库，按最新数据重新预览
                    DB::rollBack();

                    return $this->run($batch, $scope, false, $progress) + ['changed' => true];
                }
                DB::commit();
            } catch (Throwable $e) {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
                throw $e;
            }
            $batch->rows()->whereNotIn('status', self::PROBLEM_STATUSES)->delete();
        } else {
            $batch->rows()->delete();
            $process();
            $this->flushRows($ctx);
            $fingerprint = $ctx->fingerprint();
        }

        $summary = $ctx->finish() + ['sheets_selected' => array_keys($bySheet), 'fingerprint' => $fingerprint];
        $batch->forceFill(['sheets' => $this->overview($reader, $sheets, $scan['stats'], $batch->sheets ?? [])]);

        return $summary;
    }

    /**
     * 第一遍：逐行解析，只记每个唯一键第一次出现的内容指纹和位置，找出同一文件里内容不同的同键行（冲突）和完全相同的重复行；
     * 顺便统计各业务页的数据行数、订单日期范围（第 2 步「选择业务页」显示）。
     *
     * @param  array<string, array<string, mixed>>  $bySheet
     * @return array{rows: int, conflicts: array<string, array<int, string>>, dups: array<string, string>, stats: array<string, array{rows: int, from: string|null, to: string|null}>}
     */
    private function scan(SpreadsheetReader $reader, array $bySheet, ShippingRunContext $ctx, callable $tick): array
    {
        $first = [];      // 唯一键 => 指纹 \x1f 位置
        $multi = [];      // 出现不止一次的唯一键 => 全部位置
        $conflict = [];   // 内容不同的唯一键 => true
        $stats = [];
        $n = 0;
        foreach ($reader->rows(array_keys($bySheet)) as $r) {
            $sheet = $bySheet[$r['sheet']];
            if ($r['row'] <= $sheet['header_row']) {
                continue;
            }
            $p = $this->parseRow($r['sheet'], $r['row'], $r['values'], $sheet['cols'], $ctx);
            if ($p === null) {
                continue;
            }
            $st = &$stats[$r['sheet']];
            $st ??= ['rows' => 0, 'from' => null, 'to' => null];
            $st['rows']++;
            $d = $p['view']['date'];
            if ($d !== null) {
                $st['from'] = $st['from'] === null || $d < $st['from'] ? $d : $st['from'];
                $st['to'] = $st['to'] === null || $d > $st['to'] ? $d : $st['to'];
            }
            unset($st);
            if (++$n % 5000 === 0) {
                $tick($n);
            }
            if ($p['line'] === null) {
                continue;
            }
            $key = $p['line']['line_key'];
            $fp = substr(sha1((string) json_encode([self::comparable($p['line']), $p['contact']])), 0, 16);
            $loc = $r['sheet']."\x1f".$r['row'];
            if (! isset($first[$key])) {
                $first[$key] = $fp."\x1f".$loc;

                continue;
            }
            [$fp0, $s0, $r0] = explode("\x1f", $first[$key]);
            $multi[$key] ??= [$s0."\x1f".$r0];
            $multi[$key][] = $loc;
            if ($fp !== $fp0) {
                $conflict[$key] = true;
            }
        }
        $conflicts = [];
        $dups = [];
        foreach ($multi as $key => $locs) {
            if (isset($conflict[$key])) {
                $conflicts[$key] = $locs;
            } else {
                $dups[$key] = $locs[0];
            }
        }

        return ['rows' => $n, 'conflicts' => $conflicts, 'dups' => $dups, 'stats' => $stats];
    }

    /**
     * 工作簿里每个工作表的情况（第 2 步「选择业务页」）：业务页的数据行数、订单日期范围；跳过的页写明原因。
     * 这次没选的业务页沿用上次预览统计的行数和日期（第一次预览默认全选，所以都有）。
     *
     * @param  array<int, array<string, mixed>>  $business
     * @param  array<string, array{rows: int, from: string|null, to: string|null}>  $stats
     * @param  array<int, mixed>  $previous
     * @return array<int, array<string, mixed>>
     */
    private function overview(SpreadsheetReader $reader, array $business, array $stats, array $previous): array
    {
        $old = [];
        foreach ($previous as $p) {
            if (is_array($p) && isset($p['name'])) {
                $old[$p['name']] = $p;
            }
        }
        $biz = [];
        foreach ($business as $b) {
            $biz[$b['name']] = $b;
        }
        $out = [];
        foreach ($reader->sheetList() as $s) {
            $name = $s['name'];
            if (! isset($biz[$name])) {
                $out[] = ['name' => $name, 'visible' => $s['visible'], 'business' => false, 'rows' => 0, 'from' => null, 'to' => null, 'skip' => '跳过：没有业务表头'];

                continue;
            }
            $st = $stats[$name] ?? (isset($old[$name]['rows']) ? ['rows' => $old[$name]['rows'], 'from' => $old[$name]['from'] ?? null, 'to' => $old[$name]['to'] ?? null] : ['rows' => 0, 'from' => null, 'to' => null]);
            $out[] = ['name' => $name, 'visible' => $s['visible'], 'business' => true, 'header_row' => $biz[$name]['header_row'],
                'rows' => $st['rows'], 'from' => $st['from'], 'to' => $st['to'], 'skip' => $st['rows'] ? null : '跳过：页内无数据行'];
        }

        return $out;
    }

    /**
     * 生成失败文件（D-失败文件，3.2「失败文件」）写到 path：原表格式，只含失败、无权限、冲突的行，保留原页名和全部原列
     * （含客户资料，因为客户名称是行的识别键），表头最后加「失败原因」列。表头和它上面的行（标题、空行）原样保留在原来的行号上。
     */
    public function writeFailureFile(ImportBatch $batch, string $path): void
    {
        $reasons = [];
        foreach ($batch->rows()->whereIn('status', self::PROBLEM_STATUSES)->orderBy('id')->cursor() as $p) {
            $reasons[(string) $p->sheet][(int) $p->row_no] = (self::STATUS_NAMES[$p->status] ?? $p->status).'：'.$p->message;
        }
        $reader = new SpreadsheetReader(Storage::disk('local')->path($batch->stored_path));
        $dateStyle = new Style(format: 'yyyy-mm-dd');
        $cells = fn (array $values) => array_map(fn ($v) => $v instanceof DateTimeInterface ? Cell::fromValue($v, $dateStyle) : Cell::fromValue($v), $values);

        $writer = new Writer;
        $writer->openToFile($path);
        $first = true;
        foreach ($this->detectSheets($reader) as $sheet) {
            $name = $sheet['name'];
            if (! isset($reasons[$name])) {
                continue;
            }
            if (! $first) {
                $writer->addNewSheetAndMakeItCurrent();
            }
            $first = false;
            $writer->getCurrentSheet()->setName($name);
            $width = 0;
            $next = 1;
            foreach ($reader->rows([$name]) as $r) {
                // 表头和上面的行：读的时候跳过了空行，这里补上空行，让表头还在原来的行号
                if ($r['row'] <= $sheet['header_row']) {
                    for (; $next < $r['row']; $next++) {
                        $writer->addRow(new Row([]));
                    }
                    $next++;
                }
                if ($r['row'] < $sheet['header_row']) {
                    $writer->addRow(new Row($cells($r['values'])));

                    continue;
                }
                if ($r['row'] === $sheet['header_row']) {
                    $width = count($r['values']);
                    $writer->addRow(new Row($cells([...$r['values'], '失败原因'])));

                    continue;
                }
                if (! isset($reasons[$name][$r['row']])) {
                    continue;
                }
                $values = array_pad($r['values'], $width, null);
                $writer->addRow(new Row($cells([...$values, $reasons[$name][$r['row']]])));
            }
        }
        if ($first) {
            $writer->getCurrentSheet()->setName('失败行');
        }
        $writer->close();
    }

    /**
     * 商品清单的 SKU 索引：大写 SKU => 商品清单里的写法，用来不区分大小写地匹配公司 SKU（停用的商品照样能匹配）。
     *
     * @return array<string, string>
     */
    private function productIndex(): array
    {
        $out = [];
        foreach (Product::query()->pluck('sku') as $sku) {
            $out[mb_strtoupper($sku)] = $sku;
        }

        return $out;
    }

    /**
     * 解析一行，判断失败、无权限，算出行类别和要入库的数据；返回 null 表示空行或表尾统计行（没有平台也没有订单号）。
     * 不改任何计数（第一遍、第二遍都会调用），计数在 ShippingRunContext::addRow 里做。
     * 返回的 view 是预览表格要显示的原文（不含地址、电话，D-客户资料）。
     *
     * @param  array<int, mixed>  $values
     * @param  array<string, int>  $cols
     * @return array<string, mixed>|null
     */
    private function parseRow(string $sheet, int $rowNo, array $values, array $cols, ShippingRunContext $ctx): ?array
    {
        $g = fn (string $f) => isset($cols[$f]) ? ($values[$cols[$f]] ?? null) : null;
        $t = fn (string $f) => Normalize::text($g($f));

        $label = $t('label');
        $orderNo = $t('order_no');
        if ($label === '' && $orderNo === '') {
            return null;
        }
        $dateText = $t('order_date');
        [$orderDate, $dateNote] = ExcelDate::parse($g('order_date'));
        $skuRaw = $t('sku');
        $res = [
            'sheet' => $sheet, 'row' => $rowNo, 'status' => 'new', 'field' => null, 'message' => null, 'raw' => null,
            'ref' => $orderNo, 'store' => null, 'line' => null, 'contact' => null,
            'view' => [
                'label' => $label, 'date' => $orderDate?->format('Y-m-d'),
                // 订单日期原文不是纯日期时（带 -replace 这类附注，或认不出）预览里在日期下面显示原文
                'date_raw' => $dateText !== '' && (! $orderDate || $dateNote !== '') ? $dateText : null,
                'order' => $orderNo, 'cust' => $t('cust_name'), 'sku' => $skuRaw, 'qty' => $t('qty'), 'wh' => $t('wh'),
                'cats' => [], 'cost' => $t('cost'), 'price' => $t('price'),
            ],
        ];
        $fail = function (string $field, string $msg, string $status = 'fail') use (&$res, $cols, $t) {
            $res['status'] = $status;
            $res['field'] = (isset($cols[$field]) ? HeaderMatcher::colLetter($cols[$field]).' ' : '').(self::FIELD_NAMES[$field] ?? $field);
            $res['message'] = $msg;
            $res['raw'] = $t($field);

            return $res;
        };

        if ($orderNo === '') {
            return $fail('order_no', '缺订单号');
        }
        if ($label === '') {
            return $fail('label', '缺平台');
        }
        $resolved = $ctx->classifier->resolveLabel($label);
        if (! $resolved) {
            $res['list'] = ['unknown_labels', $label];

            return $fail('label', "平台「{$label}」未登记，请到「主数据 → 店铺与平台标签」登记这个写法后重新上传");
        }
        $store = $resolved['store'];
        $res['store'] = $store->code;
        if (! isset($ctx->scopeStoreIds[$store->id])) {
            $res['list'] = ['denied_stores', $store->code];

            return $fail('label', "没有店铺「{$store->code}」的导入授权，这一行不会入库", 'denied');
        }
        if ($dateText !== '' && ! $orderDate) {
            return $fail('order_date', '订单日期无法识别：'.$dateText);
        }
        [$qty, $qtyBad] = Normalize::number($g('qty'));
        if ($qtyBad || ($qty !== null && ($qty <= 0 || (float) $qty !== floor((float) $qty)))) {
            return $fail('qty', '数量不是正整数：'.$t('qty'));
        }
        $sku = null;
        if ($skuRaw !== '') {
            $sku = $ctx->products[mb_strtoupper($skuRaw)] ?? null;
            if ($sku === null) {
                $res['list'] = ['missing_skus', $skuRaw];

                return $fail('sku', "公司 SKU「{$skuRaw}」未建档，请先在商品清单建档后重新上传");
            }
        }

        $whRaw = $t('wh');
        $mark = $t('mark');
        $categories = LineClassifier::categories($resolved['label_type'], LineClassifier::isExchange($dateNote),
            $ctx->classifier->isNotShipped($whRaw, $mark), $sku !== null);
        $res['view']['cats'] = $categories;
        // 数量或订单日期为空：只保留记录的行放行（数量按 0、日期留空），正常行失败（D-空数量日期）
        if ($categories === []) {
            if ($qty === null) {
                return $fail('qty', '正常发货行数量为空');
            }
            if (! $orderDate) {
                return $fail('order_date', '正常发货行订单日期为空');
            }
        }

        [$cost, $costBad] = Normalize::number($g('cost'));
        [$price, $priceBad] = Normalize::number($g('price'));
        $warnings = [];
        if ($priceBad) {
            $warnings[] = '单价「'.$t('price').'」不是数字，按 0 待补录';
        }
        if ($costBad) {
            $warnings[] = '成本「'.$t('cost').'」不是数字，按缺项待补录';
        }
        $res['message'] = $warnings ? implode('；', $warnings) : null;

        $customer = $t('cust_name');
        $parentNo = OrderRules::parentNo($orderNo, $store->order_rule);
        [$shipDate] = ExcelDate::parse($g('ship_date'));
        $priceMissing = $price === null;
        $costMissing = $cost === null;
        $res['line'] = [
            'line_key' => OrderRules::lineKey($store->id, $orderNo, $customer),
            'store_id' => $store->id,
            'label_raw' => mb_substr($label, 0, 100),
            'line_type' => $categories[0] ?? ShipLine::TYPE_NORMAL,
            'categories' => implode(',', $categories),
            'order_no' => mb_substr($orderNo, 0, 120),
            'parent_no' => mb_substr($parentNo, 0, 120),
            'customer_name' => $customer !== '' ? mb_substr($customer, 0, 200) : null,
            'order_key' => OrderRules::orderKey($parentNo, $customer),
            'order_date' => $orderDate?->format('Y-m-d'),
            'order_date_note' => $dateNote !== '' ? mb_substr($dateNote, 0, 100) : null,
            'ship_date' => $shipDate?->format('Y-m-d'),
            'ship_date_raw' => self::nullIfBlank(mb_substr($t('ship_date'), 0, 60)),
            'tracking_no' => ($tr = $ctx->classifier->tracking($t('tracking'))) !== null ? mb_substr($tr, 0, 120) : null,
            'platform_sku' => self::nullIfBlank(mb_substr($t('psku'), 0, 120)),
            'sku' => $sku,
            'qty' => (int) ($qty ?? 0),
            'unit_cost' => $costMissing ? null : round((float) $cost, 4),
            'unit_price' => $priceMissing ? 0.0 : round((float) $price, 4),
            'price_missing' => $priceMissing,
            'cost_missing' => $costMissing,
            'currency' => $store->currency ?: 'USD',
            'wh_raw' => self::nullIfBlank(mb_substr($whRaw, 0, 100)),
            'wh_name' => null,
            'mark' => self::nullIfBlank(mb_substr($mark, 0, 60)),
            'order_count_raw' => self::nullIfBlank(mb_substr($t('k'), 0, 20)),
            'source_sheet' => mb_substr($sheet, 0, 100),
            'source_row' => $rowNo,
        ];
        $contact = [];
        foreach (ShipLineContact::FIELDS as $f) {
            $v = $t($f);
            $contact[$f] = $v !== '' ? mb_substr($v, 0, $f === 'address1' || $f === 'address2' ? 300 : 100) : null;
        }
        $res['contact'] = array_filter($contact, fn ($v) => $v !== null) ? $contact : null;

        return $res;
    }

    /**
     * 处理一块已解析的行（每块 CHUNK 行）：
     * 1. 同一文件里同键、内容不同的行（第一遍找出的）全部判「冲突」，不入库；完全相同的重复行，第一次照常处理，之后的判「无变化」（只计一次）；
     * 2. 一次查出这块里已入库的同键行；没有的是「新增」；有的比较内容，没变是「无变化」，变了是「更新」并列出改了哪些字段
     *    （新表单价、成本为空时保留原值，可能是手工补录的，K-单价、K-成本）；
     * 3. 入库时：更新的行覆盖并记修改前后值；新行每 500 行批量插入，客户资料单独插进 ship_line_contacts。
     *
     * @param  array<int, array<string, mixed>>  $chunk
     * @param  array{conflicts: array<string, array<int, string>>, dups: array<string, string>}  $scan
     */
    private function processChunk(array $chunk, ShippingRunContext $ctx, ImportBatch $batch, bool $write, array $scan): void
    {
        $keys = [];
        foreach ($chunk as $r) {
            if ($r['line'] && ! isset($scan['conflicts'][$r['line']['line_key']])) {
                $keys[$r['line']['line_key']] = true;
            }
        }
        $existing = $keys ? ShipLine::query()->with('contact')->whereIn('line_key', array_keys($keys))->get()->keyBy('line_key') : collect();
        $where = fn (string $loc) => (function () use ($loc) {
            [$s, $n] = explode("\x1f", $loc);

            return "「{$s}」页第 {$n} 行";
        })();

        $inserts = [];
        $contacts = [];
        foreach ($chunk as $r) {
            if (! $r['line']) {
                $ctx->addRow($r, $batch->id);

                continue;
            }
            $line = $r['line'];
            $key = $line['line_key'];
            $loc = $r['sheet']."\x1f".$r['row'];
            if (isset($scan['conflicts'][$key])) {
                $others = array_map($where, array_values(array_filter($scan['conflicts'][$key], fn ($l) => $l !== $loc)));
                $r['status'] = 'conflict';
                $r['field'] = '订单号';
                $r['raw'] = $line['order_no'];
                $r['message'] = '与本文件'.implode('、', $others).'的店铺、订单号、客户名称相同但内容不同，都不入库，请核对后重新上传';
                $ctx->addRow($r, $batch->id);

                continue;
            }
            if (isset($scan['dups'][$key]) && $scan['dups'][$key] !== $loc) {
                $r['status'] = 'same';
                $r['dup'] = true;
                $r['message'] = '与本文件'.$where($scan['dups'][$key]).'完全相同，只计一次';
                $ctx->addRow($r, $batch->id);

                continue;
            }

            /** @var ShipLine|null $old */
            $old = $existing->get($key);
            if ($old) {
                $kept = [];
                // 单价、成本在新表为空时保留原值（可能是手工补录的）
                if ($line['price_missing'] && ! $old->price_missing) {
                    $line['unit_price'] = (float) $old->unit_price;
                    $line['price_missing'] = false;
                    $kept[] = '单价：表里为空，保留已补录的 '.number_format((float) $old->unit_price, 2, '.', '');
                }
                if ($line['cost_missing'] && ! $old->cost_missing) {
                    $line['unit_cost'] = $old->unit_cost;
                    $line['cost_missing'] = false;
                    $kept[] = '成本：表里为空，保留已补录的 '.number_format((float) $old->unit_cost, 2, '.', '');
                }
                $diff = $this->diff($old, $line, $r['contact']);
                if (! $diff) {
                    $r['status'] = 'same';
                } else {
                    $r['status'] = 'update';
                    $changes = array_map(
                        fn ($f) => (self::DIFF_NAMES[$f] ?? $f).($f === 'contact' ? '有变化' : '：'.self::show($old->getAttribute($f), $f).' → '.self::show($line[$f] ?? null, $f)),
                        array_slice($diff, 0, 6));
                    $r['message'] = implode('；', [...$kept, ...$changes, ...($r['message'] !== null ? [$r['message']] : [])]);
                    if ($write) {
                        $this->applyUpdate($old, $line, $r['contact'], $diff, $batch);
                    }
                }
            } else {
                $r['status'] = 'new';
                if ($write) {
                    $inserts[] = $line + ['created_batch_id' => $batch->id, 'created_at' => now(), 'updated_at' => now()];
                    if ($r['contact']) {
                        $contacts[$key] = $r['contact'];
                    }
                }
            }
            $r['line'] = $line;
            $ctx->addRow($r, $batch->id);
        }

        if ($write && $inserts) {
            foreach (array_chunk($inserts, 500) as $part) {
                DB::table('ship_lines')->insert($part);
            }
            if ($contacts) {
                $ids = ShipLine::query()->whereIn('line_key', array_keys($contacts))->pluck('id', 'line_key');
                $rows = [];
                foreach ($contacts as $key => $c) {
                    $rows[] = ['line_id' => $ids[$key]] + $c;
                }
                foreach (array_chunk($rows, 500) as $part) {
                    DB::table('ship_line_contacts')->insert($part);
                }
            }
        }
        if ($write) {
            // 入库时逐行结果和预览一样（指纹相同才提交），不用再写 import_rows
            $ctx->buffer = [];
        } else {
            $this->flushRows($ctx);
        }
    }

    /** 把缓冲区里的逐行结果写进 import_rows（每 1000 行一批）。 */
    private function flushRows(ShippingRunContext $ctx): void
    {
        foreach (array_chunk($ctx->buffer, 1000) as $part) {
            DB::table('import_rows')->insert($part);
        }
        $ctx->buffer = [];
    }

    /**
     * 比较已入库的行和新行，返回有变化的字段（不比较位置、母单号等派生字段，见 IGNORE_IN_COMPARE）；客户资料有变化时多返回一个 contact。
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>|null  $contact
     * @return array<int, string> 变化的字段
     */
    private function diff(ShipLine $old, array $line, ?array $contact): array
    {
        $a = self::comparable($old->only(ShipLine::DATA_FIELDS));
        $b = self::comparable($line);
        $out = [];
        foreach ($b as $f => $v) {
            if (($a[$f] ?? null) !== $v) {
                $out[] = $f;
            }
        }
        $oldContact = $old->contact ? $old->contact->only(ShipLineContact::FIELDS) : null;
        $oldContact = $oldContact && array_filter($oldContact, fn ($v) => $v !== null && $v !== '') ? $oldContact : null;
        if (json_encode($oldContact) !== json_encode($contact)) {
            $out[] = 'contact';
        }

        return $out;
    }

    /**
     * 用新行覆盖已入库的行：只写有变化的字段，修改前后的值（含客户资料）记进 record_changes（K-去重「保留每次修改的前后值」）。
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>|null  $contact
     * @param  array<int, string>  $diff
     */
    private function applyUpdate(ShipLine $old, array $line, ?array $contact, array $diff, ImportBatch $batch): void
    {
        $fields = array_values(array_diff(ShipLine::DATA_FIELDS, ['line_key']));
        $before = [];
        $after = [];
        foreach ($fields as $f) {
            $ov = $old->getRawOriginal($f);
            $nv = $line[$f] ?? null;
            if (self::cmp($ov) !== self::cmp($nv)) {
                $before[$f] = $ov;
                $after[$f] = $nv;
            }
        }
        $before['updated_batch_id'] = $old->updated_batch_id;
        $after['updated_batch_id'] = $batch->id;
        if (in_array('contact', $diff, true)) {
            $before['__contact'] = $old->contact
                ? $old->contact->only(ShipLineContact::FIELDS)
                : array_fill_keys(ShipLineContact::FIELDS, null);
            $after['__contact'] = $contact ?? array_fill_keys(ShipLineContact::FIELDS, null);
            ShipLineContact::query()->updateOrCreate(['line_id' => $old->id], $after['__contact']);
        }
        $update = $after;
        unset($update['__contact']);
        ShipLine::query()->whereKey($old->id)->update($update + ['updated_at' => now()]);
        RecordChange::query()->create([
            'batch_id' => $batch->id, 'user_id' => $batch->user_id, 'entity' => 'ship_line', 'entity_id' => $old->id,
            'action' => 'update', 'before' => $before, 'after' => $after,
        ]);
    }

    /**
     * 把一行转成可比较的形式：去掉不参与比较的字段，其余字段统一格式（见 cmp）。
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private static function comparable(array $line): array
    {
        $out = [];
        foreach (ShipLine::DATA_FIELDS as $f) {
            if (in_array($f, self::IGNORE_IN_COMPARE, true)) {
                continue;
            }
            $out[$f] = self::cmp($line[$f] ?? null);
        }

        return $out;
    }

    /** 把一个值转成统一的比较格式：空值为 null，日期取 Y-m-d，布尔值为 1/0，数字去掉多余的 0（1.50 和 1.5 算相同）。 */
    private static function cmp(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if ($v instanceof DateTimeInterface) {
            return $v->format('Y-m-d');
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_float($v) || is_int($v) || (is_string($v) && is_numeric($v) && str_contains($v, '.'))) {
            return rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
        }
        if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}( 00:00:00)?$/', $v)) {
            return substr($v, 0, 10);
        }

        return (string) $v;
    }

    /** 「更新」说明里显示的值：行类别显示中文名（多个用「、」连接，空为「正常」），其他空值显示「空」。 */
    private static function show(mixed $v, string $field): string
    {
        $c = self::cmp($v);
        if ($field === 'categories') {
            return $c === null ? ShipLine::TYPE_NAMES[ShipLine::TYPE_NORMAL]
                : implode('、', array_map(fn ($t) => ShipLine::TYPE_NAMES[$t] ?? $t, explode(',', $c)));
        }

        return $c ?? '空';
    }

    /** 空字符串转成 null。 */
    private static function nullIfBlank(string $s): ?string
    {
        return $s === '' ? null : $s;
    }
}
