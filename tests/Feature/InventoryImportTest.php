<?php

namespace Tests\Feature;

use App\Models\ImportBatch;
use App\Models\Product;
use App\Models\StockChange;
use App\Models\StockItem;
use App\Models\Warehouse;
use App\Services\Import\SpreadsheetReader;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use Tests\Support\XlsxFixture;
use Tests\TestCase;

/**
 * 可用库存表导入和库存页（需求说明 v1.14 3.3、3.7、3.14 的库存两块；D-库存覆盖、D-库存校验、D-变更记录、K-合计、K-未建档）。
 * 全部用虚构 SKU 和数量。
 */
class InventoryImportTest extends TestCase
{
    /** 真实可用库存表的表头：序号、sku、11 个仓、海外仓合计、总库存合计、原始sku、在途（在途等列忽略）。 */
    private const HEADER = ['序号', 'sku', '大健云美西', '大健云美东', '基石海外仓', '商仓美西', '商仓美东', '一诺美西', 'mayson', '诺亚美西',
        'FBA -breezary', 'FBA- ZYD', 'CG', '海外仓合计', '总库存合计', '原始sku', 'fba-WH在途'];

    /**
     * 一行库存：$qty 按仓库名给数量（没给的仓库空着，按 0 算），合计列按给的数算好（可用 $totals 覆盖，模拟表里合计写错）。
     *
     * @param  array<string, mixed>  $qty
     * @param  array{0?: mixed, 1?: mixed}  $totals
     * @return array<int, mixed>
     */
    private function line(mixed $sku, array $qty, array $totals = []): array
    {
        $out = [null, $sku];
        $overseas = 0;
        $all = 0;
        foreach (array_slice(self::HEADER, 2, 11) as $i => $wh) {
            $v = $qty[$wh] ?? null;
            $out[] = $v;
            if (is_int($v)) {
                $all += $v;
                $overseas += $i < 8 ? $v : 0;
            }
        }

        return [...$out, $totals[0] ?? $overseas, $totals[1] ?? $all, null, 99];
    }

    /**
     * 表头 + 各行 + 表尾合计行（SKU 为空，海外仓合计、总库存合计按 $footer 写；不给就按各行相加）。
     *
     * @param  array<int, array<int, mixed>>  $lines
     * @param  array{0: int, 1: int}|null  $footer
     * @return array<int, array<int, mixed>>
     */
    private function sheet(array $lines, ?array $footer = null): array
    {
        $o = array_sum(array_map(fn ($l) => is_int($l[13]) ? $l[13] : 0, $lines));
        $a = array_sum(array_map(fn ($l) => is_int($l[14]) ? $l[14] : 0, $lines));
        $foot = array_fill(0, 17, null);
        [$foot[13], $foot[14]] = $footer ?? [$o, $a];

        return [self::HEADER, ...$lines, $foot];
    }

    /** 上传一份库存表（主表页名「1」），返回接口响应。 */
    private function upload(array $rows, string $name = '可用库存.xlsx'): TestResponse
    {
        return $this->postJson('/api/imports', ['kind' => 'inventory', 'file' => XlsxFixture::upload(['1' => $rows], $name)]);
    }

    /** 上传并确认入库，断言入库成功，返回批次 ID。 */
    private function importAndCommit(array $rows, string $name = '可用库存.xlsx'): int
    {
        $res = $this->upload($rows, $name)->assertCreated()->assertJsonPath('status', 'previewed');
        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk()->assertJsonPath('status', 'committed');

        return (int) $res->json('id');
    }

    /**
     * 把 xlsx 里某个格子换成「带公式、缓存值是错误值」的样子（Excel 里 VLOOKUP 出错后保存就是这样）：
     * <c r="H2" t="e"><f>VLOOKUP(...)</f><v>#N/A</v></c>。OpenSpout 写不出这种格子，只能改 XML。
     *
     * @param  array<string, string>  $cells  格子位置（如 H2）=> 错误值，或整个格子的 XML（以「<」开头）
     */
    private function withFormulaErrors(UploadedFile $file, array $cells): UploadedFile
    {
        $zip = new \ZipArchive;
        $zip->open($file->getRealPath());
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        foreach ($cells as $ref => $err) {
            // 以「<」开头的是整个格子的 XML（用来造带公式、缓存值是数字或文字的格子），否则是错误值
            $cell = str_starts_with($err, '<') ? $err : '<c r="'.$ref.'" t="e"><f>VLOOKUP(B2,Sheet9!A:B,2,0)</f><v>'.$err.'</v></c>';
            $xml = (string) preg_replace('#<c r="'.$ref.'"[^>]*?(/>|>.*?</c>)#s', $cell, $xml, 1, $n);
            $this->assertSame(1, $n, "fixture 里找不到格子 {$ref}");
        }
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
        $zip->close();

        return $file;
    }

    /** 某个 SKU 当前在各仓的可售数（仓库名 => 数，只列不为 0 的）。 */
    private function stockOf(string $sku): array
    {
        $names = Warehouse::query()->pluck('name', 'id');
        $out = [];
        foreach (\DB::table('stock_levels')->where('sku', $sku)->get() as $l) {
            if ($l->qty !== 0) {
                $out[$names[$l->warehouse_id]] = $l->qty;
            }
        }

        return $out;
    }

    /**
     * 预览和入库（3.3 验收 1）：表尾合计行跳过、和系统相加对照；空格按 0；原始sku、在途列忽略；
     * 首次导入都是「新增」；入库后库存页合计正确，库存更新日期是上传当天（北京时间）。
     */
    public function test_preview_totals_and_first_import(): void
    {
        $this->makeProducts(['INV-A', '38001', 'INV-B']);
        $this->actingAs($this->makeUser());
        $rows = $this->sheet([
            $this->line('INV-A', ['大健云美西' => 5, '一诺美西' => 10, 'FBA -breezary' => 3]),
            $this->line(38001, ['CG' => 4]),
            $this->line('INV-B', ['大健云美西' => 1, '商仓美东' => 2, 'FBA- ZYD' => 1]),
        ]);
        $res = $this->upload($rows)->assertCreated();
        $s = $res->json('summary');
        $this->assertSame('previewed', $res->json('status'));
        $this->assertEquals(['new' => 3, 'update' => 0, 'same' => 0, 'fail' => 0], $s['counts']);
        $this->assertEquals(['row' => 5, 'overseas' => 18, 'all' => 26], $s['footer']);
        $this->assertEquals(['overseas' => 18, 'all' => 26], $s['system']);
        $this->assertSame(now('Asia/Shanghai')->format('Y-m-d'), $s['stock_date']);
        $this->assertCount(11, $s['warehouses']);
        $this->assertSame([], $s['missing_warehouses']);
        $this->assertSame(['1'], $res->json('sheets_selected'));

        $preview = $this->getJson('/api/imports/'.$res->json('id').'/rows?problems_first=1')->assertOk();
        $first = $preview->json('data.0');
        $this->assertSame(['INV-A', 'new', 2], [$first['ref'], $first['status'], $first['row_no']]);
        $this->assertSame(['大健云美西', '一诺美西', 'FBA -breezary'], array_column($first['data']['changes'], 'name'));

        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk()->assertJsonPath('status', 'committed');
        $stock = $this->getJson('/api/stock')->assertOk();
        $this->assertSame(26, $stock->json('totals.total'));
        $this->assertSame(18, $stock->json('totals.overseas'));
        $this->assertSame(8, $stock->json('totals.platform'));
        $this->assertSame(['38001', 'INV-A', 'INV-B'], array_column($stock->json('rows'), 'sku'));
        $this->assertSame(now('Asia/Shanghai')->format('Y-m-d'), $stock->json('rows.0.updated_on'));
        $this->assertSame(0, ImportBatch::query()->find($res->json('id'))->rows()->count(), '入库后只留失败行');
    }

    /**
     * 按 SKU 覆盖（D-库存覆盖，3.3 验收 3）：第二份文件只有 INV-B（改了数）和 INV-C（没变），
     * INV-B 有变化、各仓按新行覆盖（没填的仓库变 0）；INV-C 无变化但库存更新日期也刷新；文件里没有的 INV-A 保留原值。
     * 变更记录只记新增和有变化的 SKU（D-变更记录）。
     */
    public function test_overwrite_by_sku_keeps_other_skus(): void
    {
        $this->makeProducts(['INV-A', 'INV-B', 'INV-C']);
        $this->actingAs($this->makeUser());
        $this->importAndCommit($this->sheet([
            $this->line('INV-A', ['大健云美西' => 5]),
            $this->line('INV-B', ['大健云美西' => 1, '一诺美西' => 7]),
            $this->line('INV-C', ['CG' => 3]),
        ]), 'a.xlsx');
        StockItem::query()->update(['updated_on' => '2026-11-30']);

        $res = $this->upload($this->sheet([
            $this->line('INV-B', ['大健云美西' => 4]),
            $this->line('inv-c', ['CG' => 3]),
        ]), 'b.xlsx');
        $this->assertEquals(['new' => 0, 'update' => 1, 'same' => 1, 'fail' => 0], $res->json('summary.counts'));
        $rows = collect($this->getJson('/api/imports/'.$res->json('id').'/rows')->json('data'))->keyBy('ref');
        $this->assertSame([['大健云美西', 1, 4], ['一诺美西', 7, 0]],
            array_map(fn ($c) => [$c['name'], $c['from'], $c['to']], $rows['INV-B']['data']['changes']));
        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk();

        $this->assertSame(['大健云美西' => 5], $this->stockOf('INV-A'));
        $this->assertSame(['大健云美西' => 4], $this->stockOf('INV-B'));
        $this->assertSame(['CG' => 3], $this->stockOf('INV-C'));
        $today = now('Asia/Shanghai')->format('Y-m-d');
        $this->assertSame(['INV-A' => '2026-11-30', 'INV-B' => $today, 'INV-C' => $today],
            StockItem::query()->orderBy('sku')->get()->mapWithKeys(fn ($i) => [$i->sku => $i->updated_on->format('Y-m-d')])->all());
        $this->assertSame(['INV-A', 'INV-B', 'INV-C', 'INV-B'], StockChange::query()->orderBy('id')->pluck('sku')->all());
    }

    /**
     * 失败行（D-库存校验、K-未建档，3.3 验收 2）：SKU 未建档、同一个 SKU 出现两行（两行都失败）、仓库格小数 / 负数 / 非数字；
     * 其余照常入库。失败文件是原表格式，只含表头和失败行，最后一列是失败原因。
     */
    public function test_failed_rows_and_failure_file(): void
    {
        $this->makeProducts(['INV-A', 'INV-D', 'INV-E', 'INV-F', 'INV-G']);
        $this->actingAs($this->makeUser());
        $res = $this->upload($this->sheet([
            $this->line('INV-A', ['大健云美西' => 5]),
            $this->line('NOT-BUILT', ['大健云美西' => 1]),
            $this->line('INV-D', ['一诺美西' => 2]),
            $this->line('INV-E', ['商仓美西' => 12.5]),
            $this->line('INV-d', ['一诺美西' => 3]),
            $this->line('INV-F', ['CG' => -1]),
            $this->line('INV-G', ['mayson' => '十']),
        ]))->assertCreated();
        $this->assertEquals(['new' => 1, 'update' => 0, 'same' => 0, 'fail' => 6], $res->json('summary.counts'));
        $this->assertSame(['NOT-BUILT'], array_column($res->json('summary.missing_skus'), 'value'));
        $msgs = collect($this->getJson('/api/imports/'.$res->json('id').'/rows?status[]=fail')->json('data'))->pluck('message', 'row_no');
        $this->assertSame('公司 SKU「NOT-BUILT」未建档，请先在商品清单建档后重新上传', $msgs[3]);
        $this->assertSame('同一文件里 INV-D 出现两行（第 4 行和第 6 行），两行都失败', $msgs[4]);
        $this->assertSame('同一文件里 INV-d 出现两行（第 4 行和第 6 行），两行都失败', $msgs[6]);
        $this->assertSame('F 列 商仓美西：「12.5」不是整数', $msgs[5]);
        $this->assertSame('M 列 CG：「-1」是负数', $msgs[7]);
        $this->assertSame('I 列 mayson：「十」不是数字', $msgs[8]);

        $id = $res->json('id');
        $this->postJson("/api/imports/{$id}/commit")->assertOk()->assertJsonPath('status', 'committed');
        $this->assertSame(['INV-A'], StockItem::query()->pluck('sku')->all());
        $batch = $this->getJson("/api/imports/{$id}")->assertOk();
        $this->assertSame(['fail'], $batch->json('problem_statuses'));
        $this->assertTrue($batch->json('can_download_failures'));

        $path = $this->get("/api/imports/{$id}/failures")->assertOk()->baseResponse->getFile()->getPathname();
        $read = collect(iterator_to_array((new SpreadsheetReader($path))->rows(), false))->keyBy('row');
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], $read->keys()->all(), '表头在原来的第 1 行，6 个失败行接在后面（同发货表）');
        $this->assertSame('失败原因', $read[1]['values'][17]);
        $this->assertSame('NOT-BUILT', $read[2]['values'][1]);
        $this->assertSame('失败：F 列 商仓美西：「12.5」不是整数', $read[4]['values'][17]);
    }

    /**
     * 只有部分仓库权限（3.3 验收 5）：只覆盖有权限的仓库列，其他仓库列忽略并在说明里提示；
     * 新增的 SKU 没权限的仓库记 0（从此算有库存记录）。行内合计和系统相加不一致只提示、不判失败。
     */
    public function test_partial_warehouse_permission_only_overwrites_allowed_columns(): void
    {
        $this->makeProducts(['INV-A', 'INV-N']);
        $this->actingAs($this->makeUser(['系统管理员'], null, null, 'admin1'));
        $this->importAndCommit($this->sheet([$this->line('INV-A', ['大健云美西' => 5, '一诺美西' => 1])]), 'a.xlsx');

        $this->actingAs($this->makeUser(['物流'], null, ['一诺美西'], 'wl1'));
        $res = $this->upload($this->sheet([
            $this->line('INV-A', ['大健云美西' => 9, '一诺美西' => 6], [99, 99]),
            $this->line('INV-N', ['大健云美西' => 3, '一诺美西' => 2]),
        ]), 'b.xlsx')->assertCreated();
        $this->assertEquals(['new' => 1, 'update' => 1, 'same' => 0, 'fail' => 0], $res->json('summary.counts'));
        $this->assertContains('大健云美西', $res->json('summary.ignored_warehouses'));
        $rows = collect($this->getJson('/api/imports/'.$res->json('id').'/rows')->json('data'))->keyBy('ref');
        $this->assertSame('无权限的仓库列已忽略：大健云美西；表里海外仓合计 99，系统相加 15；表里总库存合计 99，系统相加 15', $rows['INV-A']['message']);
        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk();

        $this->assertSame(['大健云美西' => 5, '一诺美西' => 6], $this->stockOf('INV-A'));
        $this->assertSame(['一诺美西' => 2], $this->stockOf('INV-N'));
        $this->assertSame(11, \DB::table('stock_levels')->where('sku', 'INV-N')->count());
    }

    /** 同一个文件再传一次直接拦截（K-同文件，3.3 验收 4）。 */
    public function test_same_file_is_blocked(): void
    {
        $this->makeProducts(['INV-A']);
        $this->actingAs($this->makeUser());
        $file = XlsxFixture::upload(['1' => $this->sheet([$this->line('INV-A', ['CG' => 1])])], 'x.xlsx');
        $copy = tempnam(sys_get_temp_dir(), 'cp').'.xlsx';
        copy($file->getRealPath(), $copy);
        $res = $this->postJson('/api/imports', ['kind' => 'inventory', 'file' => $file])->assertCreated();
        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk();
        $again = $this->postJson('/api/imports', ['kind' => 'inventory', 'file' => new UploadedFile($copy, 'x.xlsx', null, null, true)]);
        $again->assertStatus(422)->assertJsonPath('reason', 'duplicate_file');
    }

    /** 确认时按当时的库重新校验（v1.10）：预览后库存被别的批次改了，这次不入库、刷新预览，回到「待确认」。 */
    public function test_commit_revalidates_against_current_stock(): void
    {
        $this->makeProducts(['INV-A']);
        $this->actingAs($this->makeUser());
        $a = $this->upload($this->sheet([$this->line('INV-A', ['CG' => 1])]), 'a.xlsx');
        $this->assertSame(1, $a->json('summary.counts.new'));
        $this->importAndCommit($this->sheet([$this->line('INV-A', ['CG' => 2])]), 'b.xlsx');

        $res = $this->postJson('/api/imports/'.$a->json('id').'/commit')->assertOk();
        $this->assertSame('previewed', $res->json('status'));
        $this->assertTrue($res->json('summary.changed_on_commit'));
        $this->assertSame(1, $res->json('summary.counts.update'));
        $this->assertSame(['CG' => 2], $this->stockOf('INV-A'));
        $this->postJson('/api/imports/'.$a->json('id').'/commit')->assertOk()->assertJsonPath('status', 'committed');
        $this->assertSame(['CG' => 1], $this->stockOf('INV-A'));
    }

    /**
     * 库存日期是上传当天的北京时间（3.3），和服务器、应用设的时区无关（测试 f8cb879 建议）：
     * 时区设成东京、东京时间 12-05 0:30 上传（北京时间 12-04 23:30），库存日期是 12-04。
     */
    public function test_stock_date_is_beijing_upload_day(): void
    {
        $this->makeProducts(['INV-A']);
        $this->actingAs($this->makeUser());
        $tz = date_default_timezone_get();
        $appTz = config('app.timezone');
        try {
            config(['app.timezone' => 'Asia/Tokyo']);
            date_default_timezone_set('Asia/Tokyo');
            $this->travelTo(CarbonImmutable::parse('2026-12-05 00:30:00', 'Asia/Tokyo'));
            $id = $this->importAndCommit($this->sheet([$this->line('INV-A', ['CG' => 1])]));
            $this->assertSame('2026-12-04', ImportBatch::query()->find($id)->summary['stock_date']);
            $this->assertSame('2026-12-04', StockItem::query()->first()->updated_on->format('Y-m-d'));
            $this->assertSame('2026-12-04', $this->getJson('/api/stock/detail?sku=INV-A')->json('changes.0.stock_date'));
        } finally {
            date_default_timezone_set($tz);
            config(['app.timezone' => $appTz]);
        }
    }

    /**
     * 找主表（3.3 文件要求）：没登记的列（新仓库X、在途）忽略、不拦；前 10 行里没有「sku + 至少 3 个已登记仓库列」的页是解析失败；
     * 文件里缺的仓库列列在 missing_warehouses。
     */
    public function test_main_sheet_detection(): void
    {
        $this->makeProducts(['INV-A']);
        $this->actingAs($this->makeUser());
        $res = $this->postJson('/api/imports', ['kind' => 'inventory', 'file' => XlsxFixture::upload([
            '说明' => [['这是说明页'], ['sku', '大健云美西']],
            '1' => [['标题'], [], ['sku', '大健云美西', '新仓库X', '一诺美西', 'CG', '在途'], ['INV-A', 1, 2, 3, 4, 5]],
        ])])->assertCreated();
        $this->assertSame('previewed', $res->json('status'));
        $this->assertSame(3, $res->json('summary.header_row'));
        $this->assertSame([['name' => '说明', 'reason' => '不是可用库存表']], $res->json('summary.skipped_sheets'));
        $this->assertCount(8, $res->json('summary.missing_warehouses'));
        $this->assertEquals(['overseas' => 4, 'all' => 8], $res->json('summary.system'));

        $bad = $this->postJson('/api/imports', ['kind' => 'inventory', 'file' => XlsxFixture::upload(['1' => [['sku', '大健云美西', '一诺美西'], ['INV-A', 1, 2]]], 'bad.xlsx')]);
        $bad->assertCreated()->assertJsonPath('status', 'failed');
        $this->assertStringContainsString('至少 3 个已登记的仓库列', $bad->json('error'));
    }

    /**
     * 知识库 03 #64：只在没有隐藏的页里找主表（隐藏页符合条件也不取），按页签顺序取第一页，其他页跳过并列出页名；
     * 没有符合的可见页时解析失败「找不到库存主表（隐藏的页不算）」。
     */
    public function test_hidden_sheets_are_never_the_main_sheet(): void
    {
        $this->makeProducts(['INV-A']);
        $this->actingAs($this->makeUser());
        $hiddenMain = $this->sheet([$this->line('INV-A', ['CG' => 99])]);
        $res = $this->postJson('/api/imports', ['kind' => 'inventory', 'file' => XlsxFixture::upload([
            '库龄' => $hiddenMain, '1' => $this->sheet([$this->line('INV-A', ['CG' => 1])]), '2' => $this->sheet([$this->line('INV-A', ['CG' => 2])]),
        ], 'h.xlsx', ['库龄'])])->assertCreated();
        $this->assertSame('1', $res->json('summary.sheet'));
        $this->assertSame([['name' => '库龄', 'reason' => '隐藏页'], ['name' => '2', 'reason' => '已经取了前面的主表']], $res->json('summary.skipped_sheets'));

        $only = $this->postJson('/api/imports', ['kind' => 'inventory', 'file' => XlsxFixture::upload(['库龄' => $hiddenMain, '说明' => [['说明']]], 'h2.xlsx', ['库龄'])]);
        $only->assertCreated()->assertJsonPath('status', 'failed');
        $this->assertStringStartsWith('找不到库存主表（隐藏的页不算）', $only->json('error'));
    }

    /**
     * 知识库 03 #64：公式错误值只在要取的列（有权限的仓库可售列）里判失败，说明「X 列 仓库名：「#N/A」不是数字」；
     * 没权限的仓库列、在途列里的错误值不影响这一行；合计列是错误值按「和系统相加不一致」只提示；SKU 格是错误值按未建档失败。
     */
    public function test_formula_error_values(): void
    {
        $this->makeProducts(['INV-A', 'INV-B', 'INV-C']);
        $this->actingAs($this->makeUser(['物流'], null, ['大健云美西', '一诺美西'], 'wl5'));
        $err = fn () => new ErrorCell('#N/A');
        $a = $this->line('INV-A', ['大健云美西' => 1]);
        $a[7] = $err(); // 一诺美西（有权限）
        $b = $this->line('INV-B', ['大健云美西' => 2]);
        $b[12] = $err(); // CG（没权限）
        $b[16] = $err(); // 在途（忽略的列）
        $b[13] = $err(); // 海外仓合计
        $c = $this->line($err(), ['大健云美西' => 3]);
        $res = $this->upload($this->sheet([$a, $b, $c]))->assertCreated();
        $this->assertEquals(['new' => 1, 'update' => 0, 'same' => 0, 'fail' => 2], $res->json('summary.counts'));
        $rows = collect($this->getJson('/api/imports/'.$res->json('id').'/rows')->json('data'))->keyBy('row_no');
        $this->assertSame('H 列 一诺美西：「#N/A」不是数字', $rows[2]['message']);
        $this->assertSame('#N/A', $rows[2]['data']['raw']);
        $this->assertSame('new', $rows[3]['status']);
        $this->assertSame('表里海外仓合计 #N/A，系统相加 2', $rows[3]['message']);
        $this->assertSame('公司 SKU「#N/A」未建档，请先在商品清单建档后重新上传', $rows[4]['message']);
    }

    /**
     * 测试 f8cb879 严重问题：带公式、缓存值是错误值的格子（Excel 里 VLOOKUP 出错后保存的样子）也要判失败，不能按 0 覆盖；
     * #N/A、#REF!、#VALUE!、#DIV/0! 都一样。没权限的列、合计列里的同样格子照 03 #64 处理（不影响、只提示）。
     */
    public function test_formula_cells_with_cached_error_fail(): void
    {
        $this->makeProducts(['INV-A', 'INV-B', 'INV-C', 'INV-D', 'INV-E']);
        $this->actingAs($this->makeUser(['物流'], null, ['大健云美西', '一诺美西'], 'wl6'));
        $rows = $this->sheet([
            $this->line('INV-A', ['大健云美西' => 1, '一诺美西' => 5]),
            $this->line('INV-B', ['大健云美西' => 1, '一诺美西' => 5]),
            $this->line('INV-C', ['大健云美西' => 1, '一诺美西' => 5]),
            $this->line('INV-D', ['大健云美西' => 1, '一诺美西' => 5]),
            $this->line('INV-E', ['大健云美西' => 1, 'CG' => 4]),
        ]);
        $file = $this->withFormulaErrors(XlsxFixture::upload(['1' => $rows], 'f.xlsx'),
            ['H2' => '#N/A', 'C3' => '#REF!', 'H4' => '#VALUE!', 'C5' => '#DIV/0!', 'M6' => '#N/A', 'N6' => '#REF!',
                // 带公式、缓存值是数字或文字的格子照常读（测试 f8cb879 复测要求）：INV-E 的 SKU 是公式算出的文字，大健云美西是公式算出的 7
                'B6' => '<c r="B6" t="str"><f>"INV-"&amp;"E"</f><v>INV-E</v></c>', 'C6' => '<c r="C6"><f>3+4</f><v>7</v></c>']);
        $res = $this->postJson('/api/imports', ['kind' => 'inventory', 'file' => $file])->assertCreated();
        $this->assertEquals(['new' => 1, 'update' => 0, 'same' => 0, 'fail' => 4], $res->json('summary.counts'));
        $msgs = collect($this->getJson('/api/imports/'.$res->json('id').'/rows')->json('data'))->pluck('message', 'row_no');
        $this->assertSame('H 列 一诺美西：「#N/A」不是数字', $msgs[2]);
        $this->assertSame('C 列 大健云美西：「#REF!」不是数字', $msgs[3]);
        $this->assertSame('H 列 一诺美西：「#VALUE!」不是数字', $msgs[4]);
        $this->assertSame('C 列 大健云美西：「#DIV/0!」不是数字', $msgs[5]);
        $this->assertSame('表里海外仓合计 #REF!，系统相加 7；表里总库存合计 5，系统相加 7', $msgs[6], 'CG 没权限，错误值不影响这一行（按 0 相加）；合计列错误值只提示');

        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk();
        $this->assertSame(['INV-E'], StockItem::query()->pluck('sku')->all(), '出错的 4 行都没有按 0 入库');
        $this->assertSame(['大健云美西' => 7], $this->stockOf('INV-E'), '公式算出的数照常入库');
        $path = $this->get('/api/imports/'.$res->json('id').'/failures')->assertOk()->baseResponse->getFile()->getPathname();
        $read = collect(iterator_to_array((new SpreadsheetReader($path))->rows(), false))->keyBy('row');
        $this->assertSame('#N/A', $read[2]['values'][7], '失败文件里保留错误值原文');
    }

    /**
     * 库存页（3.7 验收 2）：只授权一诺美西的用户只看到这一列，合计也只算这一列；SKU 搜索匹配主 SKU；
     * 「只看有库存」按所选仓库相加大于 0。
     */
    public function test_stock_page_scope_search_and_only_stock(): void
    {
        $this->makeProducts(['INV-A', 'INV-B']);
        Product::query()->where('sku', 'INV-B')->update(['main_sku' => 'INV-A']);
        $this->actingAs($this->makeUser());
        $this->importAndCommit($this->sheet([
            $this->line('INV-A', ['大健云美西' => 5, '一诺美西' => 10]),
            $this->line('INV-B', ['大健云美西' => 1]),
        ]));

        $this->actingAs($this->makeUser(['物流'], null, ['一诺美西'], 'wl2'));
        $stock = $this->getJson('/api/stock')->assertOk();
        $this->assertSame(['一诺美西'], array_column($stock->json('warehouses'), 'name'));
        $this->assertSame(['INV-A'], array_column($stock->json('rows'), 'sku'), '只看有库存：INV-B 在一诺美西是 0');
        $this->assertSame(10, $stock->json('totals.total'));
        $all = $this->getJson('/api/stock?only_stock=0&q=inv-a')->assertOk();
        $this->assertSame(['INV-A', 'INV-B'], array_column($all->json('rows'), 'sku'), '搜主 SKU 也能搜到子 SKU');
        $this->assertSame('INV-A', $all->json('rows.1.main_sku'));
    }

    /**
     * SKU 详情的库存两块（3.14，3.7 验收 3）：变更记录新到旧，带批次号、导入人、各仓「原值 → 新值」，只列有权限的仓库；
     * 组装产品按整套显示，每个仓库可售套数取各分件最小值（3.14 验收 5）；有分件没有库存记录时整套缺项。
     */
    public function test_stock_detail_changes_and_sets(): void
    {
        $this->makeProducts(['INV-A', 'SET-K']);
        foreach ([1, 2] as $i) {
            Product::query()->create(['sku' => "SET-K-{$i}OF2", 'status' => '在售', 'main_sku' => 'SET-K', 'set_sku' => 'SET-K', 'set_index' => $i, 'set_total' => 2]);
        }
        $this->actingAs($this->makeUser());
        $first = $this->importAndCommit($this->sheet([
            $this->line('INV-A', ['大健云美西' => 5]),
            $this->line('SET-K-1OF2', ['商仓美西' => 40, '大健云美西' => 12]),
        ]), 'a.xlsx');
        $this->getJson('/api/stock/detail?sku=SET-K-1OF2')->assertOk()->assertJsonPath('set.missing', true);

        $second = $this->importAndCommit($this->sheet([
            $this->line('INV-A', ['大健云美西' => 3, 'CG' => 2]),
            $this->line('SET-K-2OF2', ['商仓美西' => 38, '大健云美西' => 15]),
        ]), 'b.xlsx');

        Product::query()->create(['sku' => 'INV-A-T', 'status' => '在售', 'main_sku' => 'INV-A']);
        $d = $this->getJson('/api/stock/detail?sku=INV-A')->assertOk();
        $this->assertTrue($d->json('has_record'));
        $this->assertSame(['INV-A', 'INV-A-T'], $d->json('product.siblings'), '主 SKU 排第一');
        $this->assertSame(['INV-A', 'INV-A-T'], $this->getJson('/api/stock/detail?sku=INV-A-T')->json('product.siblings'));
        $this->assertSame([ImportBatch::find($second)->batch_no, ImportBatch::find($first)->batch_no], array_column($d->json('changes'), 'batch_no'));
        $this->assertSame([['大健云美西', 5, 3], ['CG', 0, 2]], array_map(fn ($c) => [$c['name'], $c['from'], $c['to']], $d->json('changes.0.changes')));
        $this->assertSame('tester', $d->json('changes.0.user'));

        $set = $this->getJson('/api/stock/detail?sku=SET-K-1OF2')->assertOk();
        $this->assertSame('SET-K', $set->json('set_sku'));
        $this->assertSame('SET-K', $set->json('sku'), '点分件按整套显示');
        $this->assertSame(['sku' => 'SET-K-1OF2', 'index' => 1, 'total' => 2], $set->json('part'));
        $this->assertSame([], $set->json('product.siblings'), '同一主 SKU 不列分件，只有整套自己时不显示（测试 f8cb879 问题 2）');
        $this->assertFalse($set->json('set.missing'));
        $ids = Warehouse::query()->pluck('id', 'name');
        $this->assertSame(38, $set->json('set.by_wh.'.$ids['商仓美西']));
        $this->assertSame(12, $set->json('set.by_wh.'.$ids['大健云美西']));
        $this->assertSame(['SET-K-2OF2', 'SET-K-1OF2'], array_column($set->json('changes'), 'sku'));

        $this->actingAs($this->makeUser(['物流'], null, ['CG'], 'wl3'));
        $scoped = $this->getJson('/api/stock/detail?sku=INV-A')->assertOk();
        $this->assertSame([['CG', 0, 2]], array_map(fn ($c) => [$c['name'], $c['from'], $c['to']], $scoped->json('changes.0.changes')));
        $this->assertSame([], $scoped->json('changes.1.changes'), '第一次导入只改了没权限的仓库，显示无变化');
    }

    /** 没有库存记录的 SKU（D-无库存记录）：详情里 has_record = false；没有 inventory.view 的人调库存接口 403。 */
    public function test_no_record_and_permission(): void
    {
        $this->makeProducts(['INV-Z']);
        $this->actingAs($this->makeUser());
        $this->getJson('/api/stock/detail?sku=INV-Z')->assertOk()->assertJsonPath('has_record', false);
        $this->actingAs($this->makeUser(['财务'], null, null, 'fin9'));
        $this->getJson('/api/stock')->assertForbidden();
    }
}
