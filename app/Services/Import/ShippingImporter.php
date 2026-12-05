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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * 发货情况表导入（v0.1.0 的实现；口径以需求说明当前确认版本 3.2 和知识库 04「口径变更记录」为准，恢复导入时按其调整）：
 * - 唯一键「店铺 + 完整订单号 + 客户名称」，同键以最新上传为准（单价、成本在新表为空时保留原值）；
 * - 只有正常发货行计入出库、动销和下单数；
 * - 公司 SKU 必须在商品清单里，否则该行失败。
 *
 * 处理按块进行（每块 CHUNK 行），几十万行的历史文件也不会占满内存。
 */
class ShippingImporter
{
    private const CHUNK = 2000;

    private const MAX_PROBLEM_ROWS = 20000;

    /** @var array<string, array<int, string>> */
    public const ALIASES = [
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

    public const REQUIRED = ['label', 'order_date', 'order_no', 'sku', 'qty'];

    public const FIELD_NAMES = [
        'wh' => '海外仓', 'mark' => '标记', 'ship_date' => '发货日期', 'label' => '平台', 'order_date' => '订单日期',
        'order_no' => '订单号', 'tracking' => '物流单号', 'psku' => '平台SKU', 'sku' => '公司SKU', 'k' => '单量',
        'qty' => '数量', 'cost' => '成本', 'price' => '单价', 'cust_name' => '客户名称',
    ];

    /** 比较、显示差异用的字段名 */
    private const DIFF_NAMES = [
        'label_raw' => '平台', 'line_type' => '类别', 'order_date' => '订单日期', 'order_date_note' => '日期附注',
        'ship_date_raw' => '发货日期', 'tracking_no' => '物流单号', 'platform_sku' => '平台SKU', 'sku' => '公司SKU',
        'qty' => '数量', 'unit_cost' => '成本', 'unit_price' => '单价', 'currency' => '币种', 'wh_raw' => '海外仓',
        'mark' => '标记', 'order_count_raw' => '单量', 'contact' => '客户地址电话',
    ];

    /** 这些字段变化不算「更新」（行在表里换了位置不影响业务数据） */
    private const IGNORE_IN_COMPARE = ['source_sheet', 'source_row', 'wh_name', 'parent_no', 'order_key', 'customer_name',
        'price_missing', 'cost_missing', 'ship_date'];

    /** 注入系统参数服务（补发、送测关键字，非真实发货关键字，物流单号的空值写法等都从系统参数读）。 */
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
     * 预览（$write=false）或入库（$write=true）。两者走同一套逻辑，入库时在一个事务里写库。
     *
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
        $chosen = array_values(array_filter($sheets, fn ($s) => $selected === null || in_array($s['name'], $selected, true)));
        if (! $chosen) {
            throw new ImportProblem('请至少选择一个业务页');
        }
        $bySheet = [];
        foreach ($chosen as $s) {
            $bySheet[$s['name']] = $s;
        }

        $ctx = new ShippingRunContext(
            classifier: new LineClassifier($this->settings),
            products: $this->productIndex(),
            scopeStoreIds: array_flip($scope->storeIds()),
        );

        $runner = function () use ($reader, $bySheet, $ctx, $batch, $write, $progress) {
            $chunk = [];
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
                    $this->processChunk($chunk, $ctx, $batch, $write, $progress);
                    $chunk = [];
                }
            }
            if ($chunk !== []) {
                $this->processChunk($chunk, $ctx, $batch, $write, $progress);
            }
        };

        if ($write) {
            DB::transaction($runner);
        } else {
            $runner();
        }

        $summary = $ctx->finish();
        $summary['sheets_selected'] = array_keys($bySheet);
        $batch->forceFill([
            'sheets' => array_map(fn ($s) => ['name' => $s['name'], 'visible' => $s['visible'], 'header_row' => $s['header_row']], $sheets),
        ]);
        $this->storeProblemRows($batch, $ctx->problems);

        return $summary;
    }

    /**
     * 撤销一次发货表导入：删除本批新增的行，恢复本批覆盖前的值。
     * 若这些行之后又被其他批次或手工补录改过，需要先撤销后面的操作。
     */
    public function revoke(ImportBatch $batch): array
    {
        $committedAt = $batch->committed_at;
        $created = ShipLine::query()->where('created_batch_id', $batch->id);
        $blockedCreated = (clone $created)
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNotNull('updated_batch_id')->where('updated_batch_id', '!=', $batch->id))
                ->orWhere('manual_updated_at', '>', $committedAt))
            ->count();
        $changes = RecordChange::query()->where('batch_id', $batch->id)->where('entity', 'ship_line')->get();
        $blockedUpdated = $changes->isEmpty() ? 0 : ShipLine::query()
            ->whereIn('id', $changes->pluck('entity_id'))
            ->where(fn ($q) => $q->where('updated_batch_id', '!=', $batch->id)->orWhere('manual_updated_at', '>', $committedAt))
            ->count();
        if ($blockedCreated + $blockedUpdated > 0) {
            $later = ShipLine::query()
                ->where(fn ($q) => $q->where('created_batch_id', $batch->id)->orWhereIn('id', $changes->pluck('entity_id')))
                ->whereNotNull('updated_batch_id')->where('updated_batch_id', '>', $batch->id)
                ->distinct()->pluck('updated_batch_id')->all();
            $msg = sprintf('本批有 %d 行之后又被修改过', $blockedCreated + $blockedUpdated);
            $msg .= $later ? '（导入记录 #'.implode('、#', $later).'），请先撤销后面的导入' : '（可能是手工补录了单价或成本）';
            throw new ImportProblem($msg, 'revoke_blocked');
        }

        $deleted = 0;
        $restored = 0;
        DB::transaction(function () use ($batch, $changes, &$deleted, &$restored) {
            foreach ($changes as $change) {
                $before = $change->before ?? [];
                $contact = $before['__contact'] ?? null;
                unset($before['__contact']);
                ShipLine::query()->whereKey($change->entity_id)->update($before + ['updated_at' => now()]);
                if (is_array($contact)) {
                    ShipLineContact::query()->updateOrCreate(['line_id' => $change->entity_id], $contact);
                }
                $restored++;
            }
            RecordChange::query()->where('batch_id', $batch->id)->delete();
            $ids = ShipLine::query()->where('created_batch_id', $batch->id)->pluck('id');
            foreach ($ids->chunk(1000) as $part) {
                ShipLineContact::query()->whereIn('line_id', $part)->delete();
                $deleted += ShipLine::query()->whereIn('id', $part)->delete();
            }
        });

        return ['deleted' => $deleted, 'restored' => $restored];
    }

    /**
     * 商品清单的 SKU 索引：大写 SKU => 商品清单里的写法，用来不区分大小写地匹配公司 SKU。
     *
     * @return array<string, string> 大写 SKU => 商品清单里的写法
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
     * 解析一行；返回 null 表示空行或表尾统计行（没有平台也没有订单号）。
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
        $res = ['sheet' => $sheet, 'row' => $rowNo, 'status' => 'new', 'field' => null, 'message' => null,
            'ref' => $orderNo, 'line' => null, 'contact' => null, 'warnings' => []];
        $fail = function (string $field, string $msg, string $status = 'fail') use (&$res, $cols) {
            $res['status'] = $status;
            $res['field'] = (isset($cols[$field]) ? HeaderMatcher::colLetter($cols[$field]).' ' : '').(self::FIELD_NAMES[$field] ?? $field);
            $res['message'] = $msg;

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
            $ctx->count('unknown_labels', $label);

            return $fail('label', "平台「{$label}」未登记，请在「店铺与标签」里添加这个写法后重新上传");
        }
        $store = $resolved['store'];
        if (! isset($ctx->scopeStoreIds[$store->id])) {
            $ctx->count('denied_stores', $store->code);

            return $fail('label', "没有店铺「{$store->code}」的导入权限，这一行不会入库", 'denied');
        }
        [$orderDate, $dateNote] = ExcelDate::parse($g('order_date'));
        if (! $orderDate) {
            return $fail('order_date', '订单日期无法识别：'.($t('order_date') ?: '空'));
        }
        [$qty, $qtyBad] = Normalize::number($g('qty'));
        if ($qty === null) {
            return $fail('qty', $qtyBad ? '数量不是数字：'.$t('qty') : '数量为空');
        }
        if ($qty <= 0 || (float) $qty !== floor((float) $qty)) {
            return $fail('qty', '数量必须是正整数：'.$t('qty'));
        }
        $skuRaw = $t('sku');
        $sku = null;
        if ($skuRaw !== '') {
            $sku = $ctx->products[mb_strtoupper($skuRaw)] ?? null;
            if ($sku === null) {
                $ctx->count('missing_skus', $skuRaw);

                return $fail('sku', "公司SKU「{$skuRaw}」不在商品清单里，请先建档后重新上传");
            }
        }

        [$cost, $costBad] = Normalize::number($g('cost'));
        [$price, $priceBad] = Normalize::number($g('price'));
        $whRaw = $t('wh');
        $wh = $ctx->classifier->warehouse($whRaw);
        if (! $wh['known']) {
            $ctx->count('unknown_warehouses', $whRaw);
        }
        $mark = $t('mark');
        $real = $wh['real'] && ! $ctx->classifier->isNotShippedMark($mark);
        $lineType = LineClassifier::lineType($resolved['label_type'], $real, $sku !== null);

        $customer = $t('cust_name');
        $parentNo = OrderRules::parentNo($orderNo, $store->order_rule);
        [$shipDate] = ExcelDate::parse($g('ship_date'));
        $priceMissing = $price === null;
        $costMissing = $cost === null;
        if ($priceBad) {
            $res['warnings'][] = '单价「'.$t('price').'」不是数字，按 0 待补录';
        }
        if ($costBad) {
            $res['warnings'][] = '成本「'.$t('cost').'」不是数字，按缺项';
        }

        $res['line'] = [
            'line_key' => OrderRules::lineKey($store->id, $orderNo, $customer),
            'store_id' => $store->id,
            'label_raw' => mb_substr($label, 0, 100),
            'line_type' => $lineType,
            'order_no' => mb_substr($orderNo, 0, 120),
            'parent_no' => mb_substr($parentNo, 0, 120),
            'customer_name' => $customer !== '' ? mb_substr($customer, 0, 200) : null,
            'order_key' => OrderRules::orderKey($parentNo, $customer),
            'order_date' => $orderDate->format('Y-m-d'),
            'order_date_note' => $dateNote !== '' ? mb_substr($dateNote, 0, 100) : null,
            'ship_date' => $shipDate?->format('Y-m-d'),
            'ship_date_raw' => self::nullIfBlank(mb_substr($t('ship_date'), 0, 60)),
            'tracking_no' => ($tr = $ctx->classifier->tracking($t('tracking'))) !== null ? mb_substr($tr, 0, 120) : null,
            'platform_sku' => self::nullIfBlank(mb_substr($t('psku'), 0, 120)),
            'sku' => $sku,
            'qty' => (int) $qty,
            'unit_cost' => $costMissing ? null : round((float) $cost, 4),
            'unit_price' => $priceMissing ? 0.0 : round((float) $price, 4),
            'price_missing' => $priceMissing,
            'cost_missing' => $costMissing,
            'currency' => $store->currency ?: 'USD',
            'wh_raw' => self::nullIfBlank(mb_substr($whRaw, 0, 100)),
            'wh_name' => $wh['name'] !== null ? mb_substr($wh['name'], 0, 60) : null,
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
     * 1. 一次查出这块里已入库的同键行；
     * 2. 同一文件里唯一键重复的：内容完全相同只计一次，内容不同判冲突、不导入；
     * 3. 已入库的行：新表单价、成本为空时保留原值（可能是手工补录的），有变化记「更新」并列出改了哪些字段，入库时覆盖并记修改前后的值；
     * 4. 新行入库时每 500 行批量插入，客户资料单独插进 ship_line_contacts。
     *
     * @param  array<int, array<string, mixed>>  $chunk
     */
    private function processChunk(array $chunk, ShippingRunContext $ctx, ImportBatch $batch, bool $write, ?callable $progress = null): void
    {
        $keys = [];
        foreach ($chunk as $r) {
            if ($r['line']) {
                $keys[] = $r['line']['line_key'];
            }
        }
        $existing = $keys ? ShipLine::query()->with('contact')->whereIn('line_key', array_unique($keys))->get()->keyBy('line_key') : collect();

        $inserts = [];
        $contacts = [];
        foreach ($chunk as $r) {
            $ctx->summary['rows']++;
            if (! $r['line']) {
                $ctx->addProblem($r);

                continue;
            }
            $line = $r['line'];
            $key = $line['line_key'];
            $fingerprint = sha1(json_encode([self::comparable($line), $r['contact']]));

            if (isset($ctx->seen[$key])) {
                [$fp, $where] = $ctx->seen[$key];
                $r['status'] = $fp === $fingerprint ? 'duplicate' : 'conflict';
                $r['message'] = $fp === $fingerprint
                    ? "与本文件 {$where} 完全相同，只计一次"
                    : "与本文件 {$where} 的店铺、订单号、客户名称相同但内容不同，未导入，请核对后重新上传";
                $ctx->addProblem($r);

                continue;
            }
            $ctx->seen[$key] = [$fingerprint, "「{$r['sheet']}」页第 {$r['row']} 行"];

            /** @var ShipLine|null $old */
            $old = $existing->get($key);
            if ($old) {
                // 单价、成本在新表为空时保留原值（可能是手工补录的）
                if ($line['price_missing'] && ! $old->price_missing) {
                    $line['unit_price'] = (float) $old->unit_price;
                    $line['price_missing'] = false;
                }
                if ($line['cost_missing'] && ! $old->cost_missing) {
                    $line['unit_cost'] = $old->unit_cost;
                    $line['cost_missing'] = false;
                }
                $diff = $this->diff($old, $line, $r['contact']);
                if (! $diff) {
                    $r['status'] = 'same';
                } else {
                    $r['status'] = 'update';
                    $r['message'] = '覆盖已有数据：'.implode('；', array_map(
                        fn ($f) => (self::DIFF_NAMES[$f] ?? $f).($f === 'contact' ? '' : ' '.self::show($old->getAttribute($f), $f).' → '.self::show($line[$f] ?? null, $f)),
                        array_slice($diff, 0, 6)));
                    if ($write) {
                        $this->applyUpdate($old, $line, $r['contact'], $diff, $batch);
                    }
                }
            } elseif ($write) {
                $inserts[] = $line + ['created_batch_id' => $batch->id, 'created_at' => now(), 'updated_at' => now()];
                if ($r['contact']) {
                    $contacts[$key] = $r['contact'];
                }
            }
            $r['line'] = $line;
            $ctx->addValid($r);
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
        if ($progress) {
            $progress($ctx->summary['rows']);
        }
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
     * 用新行覆盖已入库的行：只写有变化的字段，记下修改前后的值（含客户资料）到 record_changes，撤销时靠它恢复。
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
        if ($v instanceof \DateTimeInterface) {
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

    /** 差异提示里显示的值：行类别显示中文名，空值显示「空」。 */
    private static function show(mixed $v, string $field): string
    {
        $c = self::cmp($v);
        if ($field === 'line_type' && $c !== null) {
            return ShipLine::TYPE_NAMES[$c] ?? $c;
        }

        return $c ?? '空';
    }

    /** 空字符串转成 null。 */
    private static function nullIfBlank(string $s): ?string
    {
        return $s === '' ? null : $s;
    }

    /**
     * 把问题行写进 import_rows（先清掉这个批次上次预览的），每 1000 行批量插入；原因最多 1000 字，定位信息最多 200 字。
     *
     * @param  array<int, array<string, mixed>>  $problems
     */
    private function storeProblemRows(ImportBatch $batch, array $problems): void
    {
        $batch->rows()->delete();
        $rows = [];
        foreach ($problems as $p) {
            $rows[] = [
                'batch_id' => $batch->id, 'sheet' => $p['sheet'], 'row_no' => $p['row'], 'status' => $p['status'],
                'field' => $p['field'], 'message' => mb_substr((string) $p['message'], 0, 1000),
                'ref' => mb_substr((string) $p['ref'], 0, 200), 'data' => null,
            ];
        }
        foreach (array_chunk($rows, 1000) as $part) {
            DB::table('import_rows')->insert($part);
        }
    }

    /** 最多保存多少条问题行（MAX_PROBLEM_ROWS），超过的只计数不保存，防止表被撑大。 */
    public static function maxProblemRows(): int
    {
        return self::MAX_PROBLEM_ROWS;
    }
}
