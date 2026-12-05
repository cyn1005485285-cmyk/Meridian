<?php

namespace App\Services\Import;

use App\Models\ImportBatch;
use App\Models\Product;
use App\Models\RecordChange;
use App\Support\Normalize;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * 商品清单导入：按公司 SKU 新建或更新。
 * 已有商品只更新表里填了值的列，空格保留原值。
 */
class ProductImporter
{
    /** @var array<string, array<int, string>> */
    public const ALIASES = [
        'sku' => ['公司sku', 'sku', '公司sku（仓库sku）', '仓库sku'],
        'name' => ['商品名称', '产品名称', '品名', '名称', '中文名称'],
        'category' => ['分类', '品类', '类目', '产品分类'],
        'tier' => ['商品分层', '分层', '产品分层'],
        'status' => ['状态', '商品状态', '销售状态'],
        'lead_days' => ['提前期', '提前期天', '提前期（天）', '备货周期'],
        'safety_days' => ['安全天数', '安全天数天', '安全天数（天）'],
        'remark' => ['备注'],
    ];

    public const TEMPLATE_HEADERS = ['公司SKU', '商品名称', '分类', '商品分层', '状态', '提前期（天）', '安全天数（天）', '备注'];

    private const FIELD_NAMES = [
        'sku' => '公司SKU', 'name' => '商品名称', 'category' => '分类', 'tier' => '商品分层', 'status' => '状态',
        'lead_days' => '提前期', 'safety_days' => '安全天数', 'remark' => '备注',
    ];

    private const MAX_LEN = ['name' => 200, 'category' => 60, 'tier' => 30, 'status' => 20, 'remark' => 500];

    /**
     * 解析商品清单（write = false 是预览，true 是入库）：在可见工作表前 10 行找带「公司SKU」的表头，
     * 逐行比对：不存在的新建，已有的只更新表里填了值的列，没有变化的记「无变化」；入库时每个新建、更新都记进 record_changes。
     * （v0.1.0 的模板；v1 起按需求说明第四节的 24 列模板，恢复商品清单时重做。）
     *
     * @return array<string, mixed>
     */
    public function run(ImportBatch $batch, bool $write): array
    {
        $reader = new SpreadsheetReader(Storage::disk('local')->path($batch->stored_path));
        $sheet = null;
        $hdrRow = null;
        $cols = [];
        $info = [];
        foreach ($reader->heads(10) as $name => $head) {
            [$r, $c] = HeaderMatcher::find($head['rows'], self::ALIASES, ['sku']);
            $info[] = ['name' => (string) $name, 'visible' => $head['visible'], 'usable' => $r !== null];
            if ($r !== null && $sheet === null && $head['visible']) {
                [$sheet, $hdrRow, $cols] = [(string) $name, $r, $c];
            }
        }
        $batch->forceFill(['sheets' => $info]);
        if ($sheet === null) {
            throw new ImportProblem('没有找到商品清单：表头需要有「公司SKU」列。可以在商品页下载模板');
        }

        $existing = Product::query()->get()->keyBy(fn ($p) => mb_strtoupper($p->sku));
        $counts = ['rows' => 0, 'new' => 0, 'update' => 0, 'same' => 0, 'fail' => 0, 'duplicate' => 0];
        $problems = [];
        $seen = [];
        $ops = [];
        foreach ($reader->rows([$sheet]) as $r) {
            if ($r['row'] <= $hdrRow) {
                continue;
            }
            $v = $r['values'];
            $g = fn (string $f) => isset($cols[$f]) ? ($v[$cols[$f]] ?? null) : null;
            $sku = Normalize::text($g('sku'));
            if ($sku === '') {
                continue;
            }
            $counts['rows']++;
            $p = fn (string $status, string $field, string $msg) => ['sheet' => $sheet, 'row' => $r['row'], 'status' => $status,
                'field' => $field, 'message' => $msg, 'ref' => $sku];
            if (mb_strlen($sku) > 100) {
                $counts['fail']++;
                $problems[] = $p('fail', '公司SKU', 'SKU 超过 100 个字符');

                continue;
            }
            $upper = mb_strtoupper($sku);
            if (isset($seen[$upper])) {
                $counts['duplicate']++;
                $problems[] = $p('duplicate', '公司SKU', "与第 {$seen[$upper]} 行重复，这一行未导入");

                continue;
            }
            $seen[$upper] = $r['row'];
            $values = [];
            $error = null;
            foreach (['name', 'category', 'tier', 'status', 'remark'] as $f) {
                $t = Normalize::text($g($f));
                if ($t !== '') {
                    $values[$f] = mb_substr($t, 0, self::MAX_LEN[$f]);
                }
            }
            foreach (['lead_days', 'safety_days'] as $f) {
                [$n, $bad] = Normalize::number($g($f));
                if ($bad || ($n !== null && ($n < 0 || $n > 3650 || (float) $n !== floor((float) $n)))) {
                    $error = $p('fail', self::FIELD_NAMES[$f], self::FIELD_NAMES[$f].'需要是 0 到 3650 的整数：'.Normalize::text($g($f)));
                    break;
                }
                if ($n !== null) {
                    $values[$f] = (int) $n;
                }
            }
            if ($error) {
                $counts['fail']++;
                $problems[] = $error;

                continue;
            }
            /** @var Product|null $old */
            $old = $existing->get($upper);
            if (! $old) {
                $counts['new']++;
                $ops[] = ['new', ['sku' => $sku] + $values];

                continue;
            }
            $changed = [];
            foreach ($values as $f => $nv) {
                if ((string) $old->getAttribute($f) !== (string) $nv) {
                    $changed[$f] = $nv;
                }
            }
            if (! $changed) {
                $counts['same']++;

                continue;
            }
            $counts['update']++;
            $problems[] = $p('update', implode('、', array_map(fn ($f) => self::FIELD_NAMES[$f], array_keys($changed))),
                '更新：'.implode('；', array_map(fn ($f) => self::FIELD_NAMES[$f].' '.($old->getAttribute($f) ?? '空').' → '.$changed[$f], array_keys($changed))));
            $ops[] = ['update', $old, $changed];
        }

        if ($write) {
            if (! $ops) {
                throw new ImportProblem('没有需要新增或更新的商品');
            }
            DB::transaction(function () use ($ops, $batch) {
                foreach ($ops as $op) {
                    if ($op[0] === 'new') {
                        $product = Product::query()->create($op[1]);
                        RecordChange::query()->create(['batch_id' => $batch->id, 'user_id' => $batch->user_id, 'entity' => 'product',
                            'entity_id' => $product->id, 'action' => 'create', 'before' => null, 'after' => $op[1]]);
                    } else {
                        /** @var Product $old */
                        $old = $op[1];
                        $before = $old->only(array_keys($op[2]));
                        $old->update($op[2]);
                        RecordChange::query()->create(['batch_id' => $batch->id, 'user_id' => $batch->user_id, 'entity' => 'product',
                            'entity_id' => $old->id, 'action' => 'update', 'before' => $before, 'after' => $op[2]]);
                    }
                }
            });
        }

        $batch->rows()->delete();
        foreach (array_chunk($problems, 1000) as $part) {
            DB::table('import_rows')->insert(array_map(fn ($x) => [
                'batch_id' => $batch->id, 'sheet' => $x['sheet'], 'row_no' => $x['row'], 'status' => $x['status'],
                'field' => mb_substr($x['field'], 0, 60), 'message' => mb_substr($x['message'], 0, 1000), 'ref' => mb_substr($x['ref'], 0, 200), 'data' => null,
            ], $part));
        }

        return ['sheet' => $sheet, 'counts' => $counts, 'columns' => array_map(fn ($f) => self::FIELD_NAMES[$f], array_keys($cols))];
    }

    /** 撤销：删除本批新建的商品，恢复本批更新前的值；之后又被改过的商品会阻止撤销 */
    public function revoke(ImportBatch $batch): array
    {
        $changes = RecordChange::query()->where('batch_id', $batch->id)->where('entity', 'product')->get();
        $later = RecordChange::query()->where('entity', 'product')
            ->whereIn('entity_id', $changes->pluck('entity_id'))
            ->where('id', '>', $changes->max('id') ?? 0)
            ->where(fn ($q) => $q->whereNull('batch_id')->orWhere('batch_id', '!=', $batch->id))
            ->exists();
        if ($later) {
            throw new ImportProblem('本批导入的商品之后又被修改过，请先撤销后面的修改', 'revoke_blocked');
        }
        $deleted = 0;
        $restored = 0;
        DB::transaction(function () use ($changes, &$deleted, &$restored) {
            foreach ($changes as $c) {
                if ($c->action === 'create') {
                    $deleted += Product::query()->whereKey($c->entity_id)->delete();
                } else {
                    Product::query()->whereKey($c->entity_id)->update(($c->before ?? []) + ['updated_at' => now()]);
                    $restored++;
                }
            }
            RecordChange::query()->whereIn('id', $changes->pluck('id'))->delete();
        });

        return ['deleted' => $deleted, 'restored' => $restored];
    }
}
