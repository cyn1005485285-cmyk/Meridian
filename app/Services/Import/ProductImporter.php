<?php

namespace App\Services\Import;

use App\Models\ImportBatch;
use App\Models\Product;
use App\Models\RecordChange;
use App\Services\Product\ProductRules;
use App\Support\Normalize;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * 商品清单导入（需求说明 v1.12 3.4，模板见第四节）：按公司 SKU 匹配，库里没有就新增，有就更新。
 * - 更新时模板里留空的列保留原值（要清空到商品清单页面编辑）；
 * - 同一文件里同一个 SKU 出现两次，两行都失败；
 * - 所属主 SKU 要是库里已有的主 SKU，或同一文件里的主 SKU 行；组装分件按写法自动识别，整套 SKU 要已建档或在同一文件里；
 * - 没有 products.purchase_price 的人导入时，采购价、币种列忽略并提示；
 * - 确认入库时按当时的库重新校验，结果和预览不同就不入库、刷新预览（v1.10，同 3.2 流程第 4 步）。
 */
class ProductImporter
{
    /** 模板示例行的备注开头：导入时跳过这些行（知识库 03 #62）。 */
    public const EXAMPLE_PREFIX = '示例：';

    /** 每个字段认的表头写法：模板列名，外加去掉单位的写法（如「尺寸」「提前期」）。表头比较时忽略空格、括号和大小写。 */
    public static function aliases(): array
    {
        $out = [];
        foreach (ProductRules::FIELDS as $field => [$label]) {
            $out[$field] = array_values(array_unique([$label, ProductRules::label($field)]));
        }
        $out['sku'][] = 'sku';

        return $out;
    }

    /**
     * 解析商品清单（write = false 是预览，true 是确认入库）。
     * 每一行都记进 import_rows（新增、更新、无变化、失败），预览表格逐行显示；统计和「指纹」记在 summary 里。
     * 入库时先按当时的库重新算一遍，指纹和预览时不同（例如别人刚导入了同一批 SKU、主 SKU 被改了）就不入库，
     * 返回 changed = true，由 ImportService 把批次留在「待确认」并提示用户核对后再确认。
     *
     * @return array<string, mixed>
     */
    public function run(ImportBatch $batch, bool $write): array
    {
        $reader = new SpreadsheetReader(Storage::disk('local')->path($batch->stored_path));
        [$sheet, $hdrRow, $cols, $info] = $this->findSheet($reader);
        $batch->forceFill(['sheets' => $info]);

        $canPrice = (bool) $batch->user?->can('products.purchase_price');
        $priceIgnored = ! $canPrice && (isset($cols['purchase_price']) || isset($cols['price_currency']));
        if (! $canPrice) {
            unset($cols['purchase_price'], $cols['price_currency']);
        }

        [$rows, $skipped] = $this->readRows($reader, $sheet, $hdrRow, $cols);
        $existing = Product::query()->get()->keyBy(fn (Product $p) => mb_strtoupper($p->sku));
        $this->resolve($rows, $existing);

        $counts = ['rows' => count($rows), 'new' => 0, 'update' => 0, 'same' => 0, 'fail' => 0];
        foreach ($rows as $r) {
            $counts[$r['status']]++;
        }
        $fingerprint = sha1(json_encode([$priceIgnored, array_map(fn ($r) => [$r['row'], $r['status'], $r['message']], $rows)]) ?: '');
        $summary = [
            'sheet' => $sheet, 'counts' => $counts, 'fingerprint' => $fingerprint, 'price_ignored' => $priceIgnored,
            'columns' => array_map(fn ($f) => ProductRules::FIELDS[$f][0], array_keys($cols)),
            'missing_launch_column' => ! isset($cols['launch_date']),
            // 跳过的模板示例行数（备注以「示例：」开头，知识库 03 #62），预览顶部提示
            'skipped_examples' => $skipped,
        ];

        if ($write && $fingerprint !== ($batch->summary['fingerprint'] ?? null)) {
            // 预览后库里的数据变了：这次不入库，按最新结果刷新预览
            $this->saveRows($batch, $sheet, $rows);

            return $summary + ['changed' => true];
        }
        if ($write) {
            $this->apply($batch, $rows);
        }
        $this->saveRows($batch, $sheet, $rows);

        return $summary;
    }

    /**
     * 生成失败文件（需求说明 D-失败文件）：原表头加「失败原因」列，只含失败行，保留原来的值；员工改好后作为新文件上传。
     */
    public function writeFailureFile(ImportBatch $batch, string $path): void
    {
        $sheet = (string) ($batch->summary['sheet'] ?? '');
        $reasons = $batch->rows()->where('status', 'fail')->pluck('message', 'row_no')->all();
        $reader = new SpreadsheetReader(Storage::disk('local')->path($batch->stored_path));
        [, $hdrRow] = $this->findSheet($reader);
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName($sheet !== '' ? mb_substr($sheet, 0, 31) : '商品清单');
        $width = 0;
        foreach ($reader->rows([$sheet]) as $r) {
            if ($r['row'] === $hdrRow) {
                $width = count($r['values']);
                $writer->addRow(Row::fromValues([...$r['values'], '失败原因']));
            } elseif ($r['row'] > $hdrRow && isset($reasons[$r['row']])) {
                $values = array_pad($r['values'], max($width, count($r['values'])), null);
                // 日期单元格写成 YYYY-MM-DD 文本（导入时照样认），避免显示成数字
                $values = array_map(fn ($v) => $v instanceof DateTimeInterface ? $v->format('Y-m-d') : $v, $values);
                $writer->addRow(Row::fromValues([...$values, $reasons[$r['row']]]));
            }
        }
        $writer->close();
    }

    /**
     * 找商品清单所在的工作表：可见工作表前 10 行里有「公司SKU」列、且至少还认出一列的那一行是表头
     * （只认一列的不算，避免把「填写说明」页的「公司SKU」那一行当成表头）。
     *
     * @return array{0: string, 1: int, 2: array<string, int>, 3: array<int, array<string, mixed>>} [工作表, 表头行号, 字段 => 列下标, 各页情况]
     */
    private function findSheet(SpreadsheetReader $reader): array
    {
        $found = null;
        $info = [];
        foreach ($reader->heads(10) as $name => $head) {
            [$r, $c] = HeaderMatcher::find($head['rows'], self::aliases(), ['sku']);
            $usable = $r !== null && count($c) >= 2;
            $info[] = ['name' => (string) $name, 'visible' => $head['visible'], 'usable' => $usable];
            if ($usable && $found === null && $head['visible']) {
                $found = [(string) $name, (int) $r, $c];
            }
        }
        if ($found === null) {
            throw new ImportProblem('没有找到商品清单：表头需要有「公司SKU」列。可以在页面上下载导入模板');
        }

        return [...$found, $info];
    }

    /**
     * 逐行读出各字段并检查格式，返回 [各行, 跳过的模板示例行数]。
     * 整行都空的跳过；备注以「示例：」开头的是模板示例行，也跳过：不入库、不计入统计、不进失败文件（需求说明 3.4，知识库 03 #62）。
     * 公司SKU 为空、格式不对的行标为失败；同一个 SKU 出现多次的，每一行都失败。
     *
     * @param  array<string, int>  $cols
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    private function readRows(SpreadsheetReader $reader, string $sheet, int $hdrRow, array $cols): array
    {
        $rows = [];
        $bySku = [];
        $skipped = 0;
        foreach ($reader->rows([$sheet]) as $r) {
            if ($r['row'] <= $hdrRow) {
                continue;
            }
            $raw = [];
            foreach ($cols as $field => $idx) {
                $raw[$field] = $r['values'][$idx] ?? null;
            }
            if (! array_filter($raw, fn ($v) => ! Normalize::isBlank($v))) {
                continue;
            }
            if (str_starts_with(Normalize::text($raw['remark'] ?? null), self::EXAMPLE_PREFIX)) {
                $skipped++;

                continue;
            }
            $item = ['row' => $r['row'], 'sku' => Normalize::text($raw['sku'] ?? null), 'values' => [], 'main_input' => null,
                'status' => null, 'field' => '', 'message' => '', 'main' => null];
            $errors = [];
            $errorField = null;
            foreach ($raw as $field => $v) {
                [$value, $err] = ProductRules::parse($field, $v);
                if ($err) {
                    $errors[] = $err;
                    $errorField ??= $field;
                } elseif ($value !== null && $field !== 'sku') {
                    $item['values'][$field] = $value;
                }
            }
            if ($item['sku'] === '') {
                [$errors, $errorField] = [['缺公司SKU'], 'sku'];
            }
            $item['main_input'] = $item['values']['main_sku'] ?? null;
            unset($item['values']['main_sku']);
            if ($errors) {
                $this->fail($item, $errorField, implode('；', $errors));
            }
            $rows[] = $item;
            if ($item['sku'] !== '') {
                $bySku[mb_strtoupper($item['sku'])][] = count($rows) - 1;
            }
        }
        foreach ($bySku as $idxs) {
            if (count($idxs) > 1) {
                $nums = implode('、', array_map(fn ($i) => $rows[$i]['row'], $idxs));
                foreach ($idxs as $i) {
                    $this->fail($rows[$i], 'sku', "同一文件里 {$rows[$i]['sku']} 出现多行（第 {$nums} 行）", true);
                }
            }
        }

        return [$rows, $skipped];
    }

    /**
     * 判断每一行是新增、更新、无变化还是失败。
     * 关系（所属主 SKU、组装分件）按「库里现有的 + 本文件里没失败的行」这个最终状态检查。
     * 一行因关系失败后，它对最终状态的改动要拿掉：可能连带别的行失败，也可能让原来因它失败的行又能通过
     * （如 QL 改所属主失败，库里的 QL 仍是主 SKU，指向 QL 的行就能入库），所以一轮轮重新检查，直到失败的行不再变化。
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  Collection<string, Product>  $existing  库里现有的商品，键是大写 SKU
     */
    private function resolve(array &$rows, Collection $existing): void
    {
        $fileRow = [];
        foreach ($rows as $i => $r) {
            if ($r['sku'] !== '') {
                $fileRow[mb_strtoupper($r['sku'])] ??= $i;
            }
        }
        // 「下面挂着其他用名」按文件里写的算（v1.12「导入时同一文件里的也算」）：文件里有行要挂到 X 下，X 就不能再设所属主 SKU，
        // 即使挂过来的那一行最后也失败了。再加上按当前最终状态算的（失败行的 SKU 留在库里原来的位置），两边任一挂着就算。
        [, $planned] = $this->finalState($rows, $existing, []);
        $failed = []; // 因关系失败的行：下标 => [出错字段, 说明]
        for ($round = 0; $round < 30; $round++) {
            [$find, $current] = $this->finalState($rows, $existing, $failed);
            $hasChildren = fn (string $sku) => isset($planned[mb_strtoupper($sku)]) || isset($current[mb_strtoupper($sku)]);
            $now = [];
            foreach ($rows as $i => $r) {
                if ($r['status'] === 'fail') {
                    continue; // 格式不对、缺 SKU、同一 SKU 多行：本身就失败，不参与关系检查
                }
                $old = $existing->get(mb_strtoupper($r['sku']));
                $main = $r['main_input'] ?? ($old && ! Product::parseSetPart($r['sku']) ? $old->main_sku : null);
                [$rel, $field, $err] = ProductRules::relations($r['sku'], $main, $find, $hasChildren);
                if ($err) {
                    $now[$i] = [(string) $field, $err];
                } else {
                    $rows[$i]['relations'] = $rel;
                }
            }
            // 前 10 轮按本轮结果重新定失败的行；万一来回变，之后只加不减，保证能停下
            $next = $round < 10 ? $now : $failed + $now;
            $stable = array_keys($next) == array_keys($failed);
            $failed = $next;
            if ($stable) {
                break;
            }
        }
        foreach ($failed as $i => [$field, $err]) {
            $this->fail($rows[$i], $field, $this->failedInFile($err, $rows, $fileRow, $failed) ?? $err);
        }

        // 库里已有的分件，按整套 SKU 分组：整套改了所属主 SKU 时，预览里写出跟着改的分件
        $parts = [];
        foreach ($existing as $p) {
            if ($p->set_sku !== null) {
                $parts[mb_strtoupper($p->set_sku)][] = $p;
            }
        }
        foreach ($rows as $i => $r) {
            if ($r['status'] !== 'fail') {
                $this->classify($rows[$i], $existing, $rows, $fileRow, $parts[mb_strtoupper($r['sku'])] ?? []);
            }
        }
    }

    /**
     * 定出没失败的行是新增、更新还是无变化，并写好说明：
     * 新增写明主 SKU 在本文件第几行、识别为组装分件；更新列出改了哪些字段（如「等级 B → A」）。
     *
     * @param  array<string, mixed>  $item
     * @param  Collection<string, Product>  $existing  库里现有的商品，键是大写 SKU
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $fileRow
     * @param  array<int, Product>  $parts  这个 SKU 作为整套时，库里已有的分件
     */
    private function classify(array &$item, Collection $existing, array $rows, array $fileRow, array $parts): void
    {
        $old = $existing->get(mb_strtoupper($item['sku']));
        $rel = $item['relations'];
        $item['main'] = $rel['main_sku'];
        $notes = [];
        if ($rel['set_sku'] !== null) {
            $notes[] = "识别为组装分件：{$rel['set_sku']} 第 {$rel['set_index']}/{$rel['set_total']} 件";
        } elseif ($rel['main_sku'] !== null && ! $existing->has(mb_strtoupper($rel['main_sku'])) && isset($fileRow[mb_strtoupper($rel['main_sku'])])) {
            // 主 SKU 是本文件里新建的，告诉用户在第几行
            $notes[] = "所属主 SKU {$rel['main_sku']} 在本文件第 {$rows[$fileRow[mb_strtoupper($rel['main_sku'])]]['row']} 行";
        }
        if (! $old) {
            $item['status'] = 'new';
            $item['values'] += ['status' => '在售'];
            $item['message'] = implode('；', ['新增', ...$notes]);
            $item['data'] = ['sku' => $item['sku']] + $rel + $item['values'];

            return;
        }
        $changes = [];
        foreach ($rel + $item['values'] as $f => $v) {
            if (! ProductRules::same($f, $old->getAttribute($f), $v)) {
                $changes[$f] = $v;
            }
        }
        if (! $changes) {
            $item['status'] = 'same';

            return;
        }
        if (array_key_exists('main_sku', $changes)) {
            // 整套的所属主 SKU 变了，库里的分件跟着改（v1.12：预览「说明」里写出跟着改的分件）
            $target = $changes['main_sku'] ?? $old->sku;
            $follow = array_filter($parts, fn (Product $p) => mb_strtoupper((string) $p->main_sku) !== mb_strtoupper($target));
            if ($follow) {
                $notes[] = '分件跟着改：'.implode('、', array_map(fn (Product $p) => $p->sku, $follow))." 的所属主 SKU 改为 {$target}";
            }
        }
        $item['status'] = 'update';
        $item['changes'] = $changes;
        $visible = array_diff_key($changes, array_flip(['set_sku', 'set_index', 'set_total']));
        $item['field'] = implode('、', array_map(fn ($f) => ProductRules::label($f), array_keys($visible)));
        $item['message'] = implode('；', array_filter([ProductRules::describeChanges($old->getAttributes(), $visible), ...$notes]));
    }

    /**
     * 「未建档」类的失败，如果指向的 SKU 是本文件里新建、但那一行自己失败了，换成指明那一行的提示（v1.12，知识库 03 #61）：
     * 所属主 SKU →「所属主 SKU 那一行（第 N 行）失败了」，整套 SKU →「整套 SKU 那一行（第 N 行）失败了」。
     * 那个 SKU 库里已经有的不会走到这里（按库里的照常检查）。不是这种情况返回 null，用原来的提示。
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $fileRow
     * @param  array<int, mixed>  $failed  因关系失败的行（下标为键）
     */
    private function failedInFile(string $err, array $rows, array $fileRow, array $failed): ?string
    {
        if (preg_match('/(所属主 SKU|整套 SKU)「([^」]+)」未建档/u', $err, $m) && isset($fileRow[mb_strtoupper($m[2])])) {
            $j = $fileRow[mb_strtoupper($m[2])];
            if ($rows[$j]['status'] === 'fail' || isset($failed[$j])) {
                return "{$m[1]} 那一行（第 {$rows[$j]['row']} 行）失败了";
            }
        }

        return null;
    }

    /**
     * 按「库里现有的商品 + 本文件里没失败的行」算出最终状态，返回 [find, 挂着其他用名的 SKU]：
     * find(SKU) 查最终状态（不区分大小写）；第二项是下面挂着其他用名的 SKU（大写 SKU => true）。
     * 所属主 SKU 留空的更新行保留原来的所属主 SKU；分件的所属主 SKU 跟着整套走（v1.11）；「不能两层」只看其他用名、分件不算（v1.12）。
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  Collection<string, Product>  $existing
     * @param  array<int, mixed>  $failed  因关系失败的行（下标为键），它们的改动不算进最终状态
     * @return array{0: callable(string): (array{sku: string, main_sku: string|null}|null), 1: array<string, bool>}
     */
    private function finalState(array $rows, Collection $existing, array $failed): array
    {
        $state = [];
        foreach ($existing as $key => $p) {
            $state[$key] = ['sku' => $p->sku, 'main_sku' => $p->main_sku];
        }
        foreach ($rows as $i => $r) {
            if ($r['status'] === 'fail' || isset($failed[$i])) {
                continue;
            }
            $key = mb_strtoupper($r['sku']);
            $main = Product::parseSetPart($r['sku']) ? null : ($r['main_input'] ?? ($state[$key]['main_sku'] ?? null));
            $state[$key] = ['sku' => $existing->get($key)->sku ?? $r['sku'], 'main_sku' => $main];
        }
        foreach ($state as $key => $st) {
            $part = Product::parseSetPart($st['sku']);
            if ($part && isset($state[mb_strtoupper($part[0])])) {
                $state[$key]['main_sku'] = ProductRules::partMain($state[mb_strtoupper($part[0])]);
            }
        }
        $children = [];
        foreach ($state as $st) {
            if ($st['main_sku'] !== null && ! Product::parseSetPart($st['sku'])) {
                $children[mb_strtoupper($st['main_sku'])] = true;
            }
        }

        return [fn (string $sku) => $state[mb_strtoupper($sku)] ?? null, $children];
    }

    /**
     * 把一行标成失败。已经失败的行默认不覆盖原因；force = true 时（同一 SKU 出现多行）把这条原因放在最前面。
     *
     * @param  array<string, mixed>  $item
     */
    private function fail(array &$item, string $field, string $message, bool $force = false): void
    {
        $label = ProductRules::FIELDS[$field][0] ?? $field;
        if ($item['status'] === 'fail' && ! $force) {
            return;
        }
        $item['message'] = $item['status'] === 'fail' ? $message.'；'.$item['message'] : $message;
        $item['field'] = $label;
        $item['status'] = 'fail';
    }

    /**
     * 写入新增和更新的商品（一个事务里），每一条都记进 record_changes（批次号、前后值），创建人、修改人记上传人。
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function apply(ImportBatch $batch, array $rows): void
    {
        DB::transaction(function () use ($batch, $rows) {
            $existing = Product::query()->get()->keyBy(fn (Product $p) => mb_strtoupper($p->sku));
            foreach ($rows as $r) {
                if ($r['status'] === 'new') {
                    $product = Product::query()->create($r['data'] + ['created_by' => $batch->user_id, 'updated_by' => $batch->user_id]);
                    RecordChange::query()->create(['batch_id' => $batch->id, 'user_id' => $batch->user_id, 'entity' => 'product',
                        'entity_id' => $product->id, 'action' => 'create', 'before' => null, 'after' => $r['data']]);
                } elseif ($r['status'] === 'update') {
                    /** @var Product $old */
                    $old = $existing->get(mb_strtoupper($r['sku']));
                    $before = array_intersect_key($old->getAttributes(), $r['changes']);
                    $old->update($r['changes'] + ['updated_by' => $batch->user_id]);
                    RecordChange::query()->create(['batch_id' => $batch->id, 'user_id' => $batch->user_id, 'entity' => 'product',
                        'entity_id' => $old->id, 'action' => 'update', 'before' => $before, 'after' => $r['changes']]);
                    if (array_key_exists('main_sku', $r['changes'])) {
                        // 整套 SKU 的所属主 SKU 变了，没在本文件里的分件也跟着改（v1.11）
                        Product::syncPartsMain($old->sku, $r['changes']['main_sku'], $batch->user_id);
                    }
                }
            }
        });
    }

    /**
     * 每一行的结果写进 import_rows（先清掉这个批次原来的），预览表格和失败文件从这里读。
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function saveRows(ImportBatch $batch, string $sheet, array $rows): void
    {
        $batch->rows()->delete();
        foreach (array_chunk($rows, 1000) as $part) {
            DB::table('import_rows')->insert(array_map(fn ($x) => [
                'batch_id' => $batch->id, 'sheet' => $sheet, 'row_no' => $x['row'], 'status' => $x['status'],
                'field' => mb_substr((string) $x['field'], 0, 60), 'message' => mb_substr((string) $x['message'], 0, 1000),
                'ref' => mb_substr((string) $x['sku'], 0, 200), 'data' => json_encode(['main' => $x['main'] ?? $x['main_input']], JSON_UNESCAPED_UNICODE),
            ], $part));
        }
    }
}
