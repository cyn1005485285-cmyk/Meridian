<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ImportBatch;
use App\Models\RecordChange;
use App\Models\ShipLine;
use App\Services\Import\SpreadsheetReader;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;
use Tests\Support\XlsxFixture;
use Tests\TestCase;

/** 发货情况表导入（需求说明 v1.13 3.2）：口径、行类别、覆盖、冲突、权限、失败文件（数据全部虚构） */
class ShippingImportTest extends TestCase
{
    /** 一份虚构的发货表：覆盖 OS/HD、Temu、WF-MR、Lowes 等店铺的单号形态，以及补发、送测、非真实发货、客户名为空等情况。 */
    private function rows(): array
    {
        $r = fn (array $o) => XlsxFixture::ship($o);

        return [
            XlsxFixture::SHIP_HEADER,
            // OS：-1/-2 同客户 → 1 单；-1-C1/-C2 同客户 → 1 单
            $r(['label' => 'OS-IN', 'order' => '900000001-1', 'name' => '客户A', 'sku' => 'SKU-A']),
            $r(['label' => 'OS-IN', 'order' => '900000001-2', 'name' => '客户A', 'sku' => 'SKU-B']),
            $r(['label' => 'OS-MR', 'order' => '900000002-1-C1', 'name' => '客户B']),
            $r(['label' => 'OS-MR', 'order' => '900000002-1-C2', 'name' => '客户B']),
            // HD：日期段 + -C1/-C2 → 1 单
            $r(['label' => 'HD-MR', 'order' => '37000001-20261130-C1', 'name' => '客户C', 'qty' => 2]),
            $r(['label' => 'HD-MR', 'order' => '37000001-20261130-C2', 'name' => '客户C']),
            // Temu：客户名为空、-C1/-C2 → 1 单；另一个单号 → 1 单
            $r(['label' => 'TEMU-HK', 'order' => 'PO-211-0001-C1', 'name' => null]),
            $r(['label' => 'TEMU-HK', 'order' => 'PO-211-0001-C2', 'name' => null]),
            $r(['label' => 'TEMU-HK', 'order' => 'PO-211-0002', 'name' => null]),
            // WF-MR：-1/-2 不截断 → 2 单；Lowes Airsurfer -A/-B → 2 单
            $r(['label' => 'WF-MR', 'order' => 'CS000001-1', 'name' => '客户D']),
            $r(['label' => 'WF-MR', 'order' => 'CS000001-2', 'name' => '客户D']),
            $r(['label' => 'Lowes Airsurfer', 'order' => '421000001-A', 'name' => '客户E']),
            $r(['label' => 'Lowes Airsurfer', 'order' => '421000001-B', 'name' => '客户E']),
            // 只保留记录：补发、送测、other、/、待确认订单、公司SKU为空
            $r(['label' => 'HD-MR-补发', 'order' => '71000001-P', 'name' => '客户F']),
            $r(['label' => 'Lowes-送测', 'order' => 'T-001', 'name' => '客户G']),
            $r(['label' => 'amazon', 'order' => '113-0000001-0000001', 'wh' => 'other', 'name' => null]),
            $r(['label' => 'amazon', 'order' => '113-0000002-0000002', 'wh' => '/', 'name' => null]),
            $r(['label' => 'amazon', 'order' => '113-0000003-0000003', 'mark' => '待确认订单', 'name' => null]),
            $r(['label' => 'WF-MR', 'order' => 'CS000009', 'sku' => null, 'psku' => '36IN-Downrod-BK', 'name' => '客户H']),
            // 失败：SKU 未建档、平台未登记、正常行数量为空
            $r(['label' => 'amazon', 'order' => '113-0000004-0000004', 'sku' => 'NOT-IN-LIST', 'name' => null]),
            $r(['label' => 'Walmart-XX', 'order' => 'W-1', 'name' => '客户I']),
            $r(['label' => 'amazon', 'order' => '113-0000005-0000005', 'qty' => null, 'name' => null]),
            // 单价 #N/A → 存 0 待补录；物流单号 0 → 空
            $r(['label' => 'bestbuy', 'order' => 'BBY01-0001-A', 'price' => '#N/A', 'tracking' => '0', 'name' => '客户J']),
        ];
    }

    /** 以发货表的种类上传一个现场生成的 xlsx。 */
    private function upload(array $sheets, string $name = '12.1发货情况表.xlsx')
    {
        return $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => XlsxFixture::upload($sheets, $name)]);
    }

    /** 把一个上传文件复制一份（内容完全相同），用来测同一个文件再传。 */
    private function copyOf(UploadedFile $file, string $name): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'cp').'.xlsx';
        copy($file->getRealPath(), $copy);

        return new UploadedFile($copy, $name, null, null, true);
    }

    /** 预览和入库按口径统计：只有正常行计入出库、动销和下单数，订单数按店铺计单规则算，其他类别只保留记录。 */
    public function test_preview_and_commit_follow_business_rules(): void
    {
        $this->makeProducts(['SKU-A', 'SKU-B']);
        $this->actingAs($this->makeUser());

        $res = $this->upload(['12.1' => $this->rows()])->assertCreated();
        $s = $res->json('summary');
        $this->assertSame('previewed', $res->json('status'));
        $this->assertMatchesRegularExpression('/^B\d{8}-\d{3}$/', $res->json('batch_no'));
        $this->assertEquals(['new' => 20, 'update' => 0, 'same' => 0, 'fail' => 3, 'denied' => 0, 'conflict' => 0], $s['counts']);
        // 正常行 14 行 / 15 件；下单数：OS 2 + HD 1 + Temu 2 + WF 2 + Lowes 2 + bestbuy 1 = 10
        $this->assertEquals(['rows' => 14, 'qty' => 15, 'orders' => 10], $s['effective']);
        $cats = array_column($s['categories'], 'rows', 'type');
        $this->assertEquals(['reissue' => 1, 'exchange' => 0, 'sample' => 1, 'not_shipped' => 3, 'no_sku' => 1], $cats);
        $this->assertSame(['Walmart-XX'], array_column($s['unknown_labels'], 'value'));
        $this->assertSame(['NOT-IN-LIST'], array_column($s['missing_skus'], 'value'));
        $this->assertSame(['2026-11-30', '2026-11-30'], $s['date_range']);
        $this->assertSame(1, $s['price_missing']);
        $this->assertArrayNotHasKey('fingerprint', $s, '内部指纹不返回给页面');
        $this->assertSame(0, ShipLine::query()->count(), '预览不写库');
        // 预览逐行结果：每行都有，失败的排在前面，不含地址电话
        $rows = $this->getJson('/api/imports/'.$res->json('id').'/rows?problems_first=1&per_page=50')->assertOk();
        $this->assertSame(23, $rows->json('total'));
        $this->assertSame('fail', $rows->json('data.0.status'));
        $this->assertStringNotContainsString('1 Test St', json_encode($rows->json('data'), JSON_UNESCAPED_UNICODE));
        $fail = collect($rows->json('data'))->firstWhere('ref', '113-0000005-0000005');
        $this->assertSame('正常发货行数量为空', $fail['message']);
        $unknown = collect($rows->json('data'))->firstWhere('ref', 'W-1');
        $this->assertStringContainsString('请到「主数据 → 店铺与平台标签」登记', $unknown['message']);

        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk()->assertJsonPath('status', 'committed');
        $this->assertSame(20, ShipLine::query()->count());
        $types = ShipLine::query()->selectRaw('categories, COUNT(*) n')->groupBy('categories')->pluck('n', 'categories')->all();
        $this->assertEquals(['' => 14, 'reissue' => 1, 'sample' => 1, 'not_shipped' => 3, 'no_sku' => 1], $types);
        $bby = ShipLine::query()->where('order_no', 'BBY01-0001-A')->first();
        $this->assertTrue($bby->price_missing);
        $this->assertSame(0.0, $bby->unit_price);
        $this->assertNull($bby->tracking_no);
        // 入库后只留问题行
        $this->assertSame(3, $this->getJson('/api/imports/'.$res->json('id').'/rows')->json('total'));

        $sum = $this->getJson('/api/sales/summary?from=2026-11-01&to=2026-11-30')->assertOk();
        $this->assertSame(10, $sum->json('totals.orders'));
        $this->assertSame(15, $sum->json('totals.qty'));
    }

    /**
     * 一行有多个类别（D-多类别）、换货（D-换货）、数量或订单日期为空（D-空数量日期）、非真实发货的识别（D-非真实）。
     */
    public function test_categories_exchange_and_blank_qty_or_date(): void
    {
        $this->makeProducts(['SKU-A']);
        $this->actingAs($this->makeUser());
        $r = fn (array $o) => XlsxFixture::ship($o);
        $res = $this->upload(['12.1' => [
            XlsxFixture::SHIP_HEADER,
            $r(['label' => 'HD-MR-补发', 'order' => 'M-1', 'sku' => null]),                       // 补发 + 公司 SKU 为空
            $r(['label' => 'HD-MR', 'order' => 'M-2', 'date' => '2026/12/1-replace']),            // 换货
            $r(['label' => 'HD-MR-补发', 'order' => 'M-3', 'date' => '2026/12/1-Replace', 'sku' => null]), // 补发 + 换货 + 公司 SKU 为空
            $r(['label' => 'HD-MR-补发', 'order' => 'M-4', 'qty' => null]),                       // 补发数量为空 → 按 0 入库
            $r(['label' => 'HD-MR', 'order' => 'M-5', 'wh' => '延期发货', 'date' => null]),        // 非真实发货日期为空 → 日期留空入库
            $r(['label' => 'HD-MR', 'order' => 'M-6', 'wh' => 'Vacaville Warehouse']),            // 不认识的仓库写法：正常行
            $r(['label' => 'HD-MR', 'order' => 'M-7', 'wh' => ' OTHER ']),                        // 等于 other（不区分大小写）
            $r(['label' => 'HD-MR', 'order' => 'M-8', 'wh' => 'others']),                         // 只是包含 other，不算
            $r(['label' => 'HD-MR', 'order' => 'M-9', 'mark' => '待确认订单（客服）']),            // C 列包含「待确认订单」
            $r(['label' => 'HD-MR', 'order' => 'M-10', 'wh' => '一诺刷单发空包']),               // 包含「刷单」「空包」
            $r(['label' => 'HD-MR', 'order' => 'F-1', 'date' => null]),                           // 正常行日期为空 → 失败
            $r(['label' => 'HD-MR', 'order' => 'F-2', 'date' => '12/32']),                        // 日期认不出 → 失败
            $r(['label' => 'HD-MR', 'order' => 'F-3', 'qty' => 1.5]),                             // 不是正整数 → 失败
            $r(['label' => 'HD-MR-补发', 'order' => 'F-4', 'qty' => 'abc']),                      // 只保留记录的行，数量写错照样失败
        ]]);
        $this->assertEquals(['new' => 10, 'update' => 0, 'same' => 0, 'fail' => 4, 'denied' => 0, 'conflict' => 0], $res->json('summary.counts'));
        $rows = collect($this->getJson('/api/imports/'.$res->json('id').'/rows?per_page=50')->json('data'))->keyBy('ref');
        $this->assertSame(['reissue', 'no_sku'], $rows['M-1']['data']['cats']);
        $this->assertSame(['exchange'], $rows['M-2']['data']['cats']);
        $this->assertSame('2026-12-01', $rows['M-2']['data']['date']);
        $this->assertSame('2026/12/1-replace', $rows['M-2']['data']['date_raw']);
        $this->assertSame([], $rows['M-6']['data']['cats']);
        $this->assertSame('正常发货行订单日期为空', $rows['F-1']['message']);
        $this->assertSame('订单日期无法识别：12/32', $rows['F-2']['message']);
        $this->assertSame('数量不是正整数：1.5', $rows['F-3']['message']);
        $this->assertSame('F 订单日期', $rows['F-1']['field'], '字段带列字母');

        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk();
        $cat = ShipLine::query()->pluck('categories', 'order_no')->all();
        $this->assertSame('reissue,no_sku', $cat['M-1']);
        $this->assertSame('exchange', $cat['M-2']);
        $this->assertSame('reissue,exchange,no_sku', $cat['M-3']);
        $this->assertSame('not_shipped', $cat['M-5']);
        $this->assertSame('', $cat['M-6']);
        $this->assertSame('not_shipped', $cat['M-7']);
        $this->assertSame('', $cat['M-8']);
        $this->assertSame('not_shipped', $cat['M-9']);
        $this->assertSame('not_shipped', $cat['M-10']);
        $this->assertSame(0, ShipLine::query()->where('order_no', 'M-4')->value('qty'));
        $this->assertNull(ShipLine::query()->where('order_no', 'M-5')->first()->order_date);
        $this->assertSame('replace', ShipLine::query()->where('order_no', 'M-2')->value('order_date_note'));
        $this->assertSame(['M-6', 'M-8'], ShipLine::query()->effective()->orderBy('id')->pluck('order_no')->all());
    }

    /** 重复上传：没变的行记「无变化」，变了的以最新上传为准并列出改了什么，保留修改前后值；没有撤销（D-无撤销）。 */
    public function test_reupload_marks_unchanged_and_latest_wins(): void
    {
        $this->makeProducts(['SKU-A', 'SKU-B']);
        $this->actingAs($this->makeUser());
        $first = $this->upload(['11.30' => array_slice($this->rows(), 0, 5)], 'a.xlsx');
        $this->postJson('/api/imports/'.$first->json('id').'/commit')->assertOk();

        // 第二个文件：前两行不变，第三行数量从 1 改成 3，再加一行新单
        $rows = array_slice($this->rows(), 0, 5);
        $rows[3][11] = 3;
        $rows[] = XlsxFixture::ship(['label' => 'OS-ZY', 'order' => '900000099', 'name' => '客户Z']);
        $second = $this->upload(['11.30' => $rows], 'b.xlsx');
        $this->assertEquals(['new' => 1, 'update' => 1, 'same' => 3], array_intersect_key($second->json('summary.counts'), array_flip(['new', 'update', 'same'])));
        $upd = collect($this->getJson('/api/imports/'.$second->json('id').'/rows?status=update')->json('data'))->first();
        $this->assertSame('数量：1 → 3', $upd['message']);
        $this->postJson('/api/imports/'.$second->json('id').'/commit')->assertOk();
        $line = ShipLine::query()->where('order_no', '900000002-1-C1')->first();
        $this->assertSame(3, $line->qty);
        $this->assertSame($second->json('id'), $line->updated_batch_id);
        $change = RecordChange::query()->where('entity_id', $line->id)->first();
        $this->assertSame(['qty' => 1, 'updated_batch_id' => null], $change->before);

        $this->postJson('/api/imports/'.$second->json('id').'/revoke')->assertNotFound();
    }

    /** 后一次上传单价为空时，保留之前补录的单价，说明里写明（K-单价）。 */
    public function test_blank_price_in_later_upload_keeps_filled_price(): void
    {
        $this->makeProducts(['SKU-A']);
        $this->actingAs($this->makeUser());
        $rows = [XlsxFixture::SHIP_HEADER, XlsxFixture::ship(['order' => 'K-1', 'price' => null])];
        $b = $this->upload(['12.1' => $rows], 'p1.xlsx');
        $this->postJson('/api/imports/'.$b->json('id').'/commit')->assertOk();
        $line = ShipLine::query()->first();
        $this->putJson("/api/ship-lines/{$line->id}/amounts", ['unit_price' => 88.5])->assertOk();

        // 再上传同一行（单价仍为空、物流单号变了）：单价保留补录值
        $rows[1][7] = '1ZNEW';
        $b2 = $this->upload(['12.1' => $rows], 'p2.xlsx');
        $msg = $this->getJson('/api/imports/'.$b2->json('id').'/rows?status=update')->json('data.0.message');
        $this->assertSame('单价：表里为空，保留已补录的 88.50；物流单号：1ZTEST0001 → 1ZNEW', $msg);
        $this->postJson('/api/imports/'.$b2->json('id').'/commit')->assertOk();
        $line->refresh();
        $this->assertSame(88.5, $line->unit_price);
        $this->assertFalse($line->price_missing);
        $this->assertSame('1ZNEW', $line->tracking_no);
    }

    /** 同一文件里：同键内容不同的行（不管在哪一页、有几行）全部标冲突、都不入库；完全相同的重复行只计一次。 */
    public function test_conflicting_rows_are_all_marked_and_duplicates_count_once(): void
    {
        $this->makeProducts(['SKU-A']);
        $this->actingAs($this->makeUser());
        $row = XlsxFixture::ship(['order' => 'D-1']);
        $changed = XlsxFixture::ship(['order' => 'D-1', 'qty' => 2]);
        $dup = XlsxFixture::ship(['order' => 'E-1']);
        $res = $this->upload(['11.30' => [XlsxFixture::SHIP_HEADER, $row, $dup], '12.1' => [XlsxFixture::SHIP_HEADER, $row, $changed, $dup]], 'dup.xlsx');
        $c = $res->json('summary.counts');
        $this->assertSame([1, 1, 3], [$c['new'], $c['same'], $c['conflict']]);
        $rows = collect($this->getJson('/api/imports/'.$res->json('id').'/rows?per_page=50')->json('data'));
        $first = $rows->first(fn ($r) => $r['ref'] === 'D-1' && $r['sheet'] === '11.30');
        $this->assertSame('conflict', $first['status']);
        $this->assertStringContainsString('与本文件「12.1」页第 2 行、「12.1」页第 3 行的店铺、订单号、客户名称相同但内容不同', $first['message']);
        $same = $rows->first(fn ($r) => $r['ref'] === 'E-1' && $r['status'] === 'same');
        $this->assertSame('与本文件「11.30」页第 3 行完全相同，只计一次', $same['message']);

        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk();
        $this->assertSame(['E-1'], ShipLine::query()->pluck('order_no')->all());
    }

    /**
     * 同一个文件（K-同文件，v1.10）：已入库的、自己传了还没入库的、别人传了还没入库的都拦截，提示不同；
     * 解析失败、已放弃的批次不拦。
     */
    public function test_same_file_is_blocked_while_pending_or_committed(): void
    {
        $this->makeProducts(['SKU-A']);
        $me = $this->makeUser(['销售运营'], ['OS-MR'], [], 'op1');
        $other = $this->makeUser(['销售运营'], ['OS-MR'], [], 'op2');
        $file = XlsxFixture::upload(['12.1' => [XlsxFixture::SHIP_HEADER, XlsxFixture::ship(['order' => 'S-1'])]], 'same.xlsx');
        $copies = array_map(fn ($i) => $this->copyOf($file, 'same.xlsx'), range(1, 4));

        $this->actingAs($me);
        $first = $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => $file])->assertCreated();
        $no = $first->json('batch_no');
        $mine = $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => $copies[0]])->assertStatus(422)->assertJsonPath('reason', 'pending_file');
        $this->assertStringContainsString("上传过（{$no}），还没入库。请到导入记录里打开这个批次继续确认；不要了先放弃再传", $mine->json('message'));

        $this->actingAs($other);
        $theirs = $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => $copies[1]])->assertStatus(422);
        $this->assertStringContainsString("由 op1 上传（{$no}），还没入库，请联系 op1 处理", $theirs->json('message'));

        $this->actingAs($me);
        $this->postJson('/api/imports/'.$first->json('id').'/commit')->assertOk();
        $done = $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => $copies[2]])->assertStatus(422)->assertJsonPath('reason', 'duplicate_file');
        $this->assertSame('这个文件已在 '.now()->format('Y-m-d')." 由 op1 导入（{$no}），一模一样的文件不能重复上传", $done->json('message'));

        // 解析失败的批次不拦；放弃后同一个文件可以重新上传
        $bad = XlsxFixture::upload(['Sheet1' => [['随便', '表头']]], 'bad.xlsx');
        $badCopy = $this->copyOf($bad, 'bad.xlsx');
        $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => $bad])->assertCreated()->assertJsonPath('status', 'failed');
        $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => $badCopy])->assertCreated()->assertJsonPath('status', 'failed');
        $g = XlsxFixture::upload(['12.1' => [XlsxFixture::SHIP_HEADER, XlsxFixture::ship(['order' => 'S-2'])]], 'g.xlsx');
        $gCopy = $this->copyOf($g, 'g.xlsx');
        $gb = $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => $g])->assertCreated();
        $this->deleteJson('/api/imports/'.$gb->json('id'))->assertOk();
        $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => $gCopy])->assertCreated();
    }

    /** 两份一模一样的文件都没被拦住时：先确认的入库，后确认的那份提示 K-同文件 并自动放弃，导入记录里不再显示。 */
    public function test_twin_file_committed_first_auto_discards_the_other(): void
    {
        $this->makeProducts(['SKU-A']);
        $this->actingAs($this->makeUser());
        $file = XlsxFixture::upload(['12.1' => [XlsxFixture::SHIP_HEADER, XlsxFixture::ship(['order' => 'T-1'])]], 't.xlsx');
        $copy = $this->copyOf($file, 't.xlsx');
        $a = $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => $file])->assertCreated();
        // 模拟「几乎同时上传」：第一份的哈希临时改掉，第二份就不会在上传时被拦
        $sha = ImportBatch::query()->find($a->json('id'))->file_sha256;
        ImportBatch::query()->whereKey($a->json('id'))->update(['file_sha256' => str_repeat('0', 64)]);
        $b = $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => $copy])->assertCreated();
        ImportBatch::query()->whereKey($a->json('id'))->update(['file_sha256' => $sha]);

        $this->postJson('/api/imports/'.$a->json('id').'/commit')->assertOk();
        $res = $this->postJson('/api/imports/'.$b->json('id').'/commit')->assertStatus(422)->assertJsonPath('reason', 'duplicate_file');
        $this->assertStringContainsString('一模一样的文件不能重复上传', $res->json('message'));
        $this->assertSame('discarded', ImportBatch::query()->find($b->json('id'))->status);
        $this->assertSame(1, ShipLine::query()->count());
        $this->assertSame([$a->json('id')], array_column($this->getJson('/api/imports')->json('data'), 'id'));
    }

    /** 确认入库时按当时的库重新校验：预览后别的文件已入库了同一批订单，这次不入库、刷新预览，再点确认才入库（v1.10）。 */
    public function test_commit_revalidates_against_latest_data(): void
    {
        $this->makeProducts(['SKU-A']);
        $this->actingAs($this->makeUser());
        $a = $this->upload(['12.1' => [XlsxFixture::SHIP_HEADER, XlsxFixture::ship(['order' => 'R-1'])]], 'a.xlsx');
        $this->assertSame(1, $a->json('summary.counts.new'));
        $b = $this->upload(['12.1' => [XlsxFixture::SHIP_HEADER, XlsxFixture::ship(['order' => 'R-1']), XlsxFixture::ship(['order' => 'R-2'])]], 'b.xlsx');
        $this->postJson('/api/imports/'.$b->json('id').'/commit')->assertOk()->assertJsonPath('status', 'committed');

        $res = $this->postJson('/api/imports/'.$a->json('id').'/commit')->assertOk();
        $this->assertSame('previewed', $res->json('status'));
        $this->assertTrue($res->json('summary.changed_on_commit'));
        $this->assertSame(['new' => 0, 'same' => 1], array_intersect_key($res->json('summary.counts'), array_flip(['new', 'same'])));
        $this->assertSame(1, $this->getJson('/api/imports/'.$a->json('id').'/rows')->json('total'), '刷新后的预览行已重新写入');
        $this->postJson('/api/imports/'.$a->json('id').'/commit')->assertOk()->assertJsonPath('status', 'committed');
        $this->assertSame(2, ShipLine::query()->count());
    }

    /**
     * 待确认的批次（3.5）：只有上传人本人能继续确认；上传人本人和系统管理员能放弃（记操作日志），别人不能；
     * 处理中的批次不能放弃；放弃后导入记录里不再显示。
     */
    public function test_confirm_and_discard_rules(): void
    {
        $this->makeProducts(['SKU-A']);
        $op = $this->makeUser(['销售运营'], ['OS-MR'], [], 'op1');
        $admin = $this->makeUser(username: 'admin1');
        $peer = $this->makeUser(['销售运营'], ['OS-MR'], [], 'op2');
        $this->actingAs($op);
        $b = $this->upload(['12.1' => [XlsxFixture::SHIP_HEADER, XlsxFixture::ship(['order' => 'P-1'])]])->assertCreated();
        $id = $b->json('id');
        $this->assertTrue($b->json('can_confirm'));
        $this->assertTrue($b->json('can_discard'));

        $this->actingAs($peer);
        $this->getJson("/api/imports/{$id}")->assertForbidden();
        $this->deleteJson("/api/imports/{$id}")->assertForbidden();

        $this->actingAs($admin);
        $seen = $this->getJson("/api/imports/{$id}")->assertOk();
        $this->assertFalse($seen->json('can_confirm'));
        $this->assertTrue($seen->json('can_discard'));
        $this->postJson("/api/imports/{$id}/commit")->assertForbidden();
        ImportBatch::query()->whereKey($id)->update(['status' => 'previewing']);
        $this->deleteJson("/api/imports/{$id}")->assertStatus(422);
        ImportBatch::query()->whereKey($id)->update(['status' => 'previewed']);
        $this->deleteJson("/api/imports/{$id}")->assertOk();
        $this->assertSame('discarded', ImportBatch::query()->find($id)->status);
        $log = AuditLog::query()->where('action', '放弃导入')->latest('id')->first();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertStringContainsString($b->json('batch_no'), (string) $log->target);
        $this->assertStringContainsString('上传人：op1', (string) $log->detail);
        $this->assertSame([], $this->getJson('/api/imports')->json('data'));
    }

    /** 运营只能导入自己授权店铺的行，其他店铺的行标「无权限」、不入库；预览里没有金额权限的人看不到成本、单价。 */
    public function test_operator_can_only_import_authorized_stores(): void
    {
        $this->makeProducts(['SKU-A']);
        $op = $this->makeUser(['销售运营'], ['OS-MR'], [], 'op1');
        $this->actingAs($op);
        $res = $this->upload(['12.1' => [XlsxFixture::SHIP_HEADER,
            XlsxFixture::ship(['label' => 'OS-MR', 'order' => 'S-1']),
            XlsxFixture::ship(['label' => 'HD-MR', 'order' => 'S-2', 'sku' => 'NOT-IN-LIST']),
        ]])->assertCreated();
        $this->assertSame(1, $res->json('summary.counts.new'));
        $this->assertSame(1, $res->json('summary.counts.denied'), '无权限的店铺即使 SKU 没建档也标无权限');
        $this->assertSame(['HD-MR', 'OS-MR'], $res->json('summary.stores'));
        $rows = $this->getJson('/api/imports/'.$res->json('id').'/rows?store=HD-MR')->assertOk();
        $this->assertSame(1, $rows->json('total'));
        $this->assertSame('denied', $rows->json('data.0.status'));
        $this->assertArrayNotHasKey('price', $rows->json('data.0.data'));
        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk();
        $this->assertSame(['S-1'], ShipLine::query()->pluck('order_no')->all());

        // 物流角色不能导入发货表
        $this->actingAs($this->makeUser(['物流'], null, null, 'wl1'));
        $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => XlsxFixture::upload(['12.1' => [XlsxFixture::SHIP_HEADER]])])->assertForbidden();
    }

    /**
     * 失败文件（3.2）：原表格式、保留原页名和全部原列（含客户资料），只含失败、无权限、冲突的行，最后加「失败原因」列；
     * 只有上传人本人和有 orders.customer 的人能下载；原文件要 orders.customer。
     */
    public function test_failure_file_and_original_file_permissions(): void
    {
        $this->makeProducts(['SKU-A']);
        $op = $this->makeUser(['销售运营'], ['OS-MR'], [], 'op1');
        $this->actingAs($op);
        $res = $this->upload(['12.1' => [XlsxFixture::SHIP_HEADER,
            XlsxFixture::ship(['order' => 'OK-1']),
            XlsxFixture::ship(['order' => 'BAD-1', 'sku' => 'NOT-IN-LIST']),
            XlsxFixture::ship(['label' => 'HD-MR', 'order' => 'DENY-1']),
        ], 'Sheet2' => [['仓库写法', '规范仓库'], ['美西', '一诺美西']]], '12.2发货情况表.xlsx');
        $id = $res->json('id');
        $this->postJson("/api/imports/{$id}/commit")->assertOk();

        $download = $this->get("/api/imports/{$id}/failures")->assertOk();
        $path = $download->baseResponse->getFile()->getPathname();
        $read = iterator_to_array((new SpreadsheetReader($path))->rows(), false);
        $this->assertSame(['12.1'], array_values(array_unique(array_column($read, 'sheet'))));
        $this->assertSame('失败原因', $read[0]['values'][21]);
        $this->assertSame(['BAD-1', 'DENY-1'], [$read[1]['values'][6], $read[2]['values'][6]]);
        $this->assertSame('1 Test St', $read[1]['values'][15], '失败文件保留客户资料');
        $this->assertStringStartsWith('失败：公司 SKU「NOT-IN-LIST」未建档', $read[1]['values'][21]);
        $this->assertStringStartsWith('无权限：没有店铺「HD-MR」的导入授权', $read[2]['values'][21]);
        $this->get("/api/imports/{$id}/file")->assertOk();

        // 能看所有批次、但没有客户资料权限的人：两个都不能下载
        Role::findOrCreate('批次查看', 'web')->givePermissionTo(['batches.view_all', 'import.shipping']);
        $viewer = $this->makeUser(['批次查看'], [], [], 'viewer');
        $this->actingAs($viewer);
        $b = $this->getJson("/api/imports/{$id}")->assertOk();
        $this->assertFalse($b->json('can_download_failures'));
        $this->assertFalse($b->json('can_download_file'));
        $this->get("/api/imports/{$id}/failures")->assertForbidden();
        $this->get("/api/imports/{$id}/file")->assertForbidden();
    }

    /** 选择业务页（3.2 第 2 步）：列出每页数据行数、订单日期范围，跳过的页写明原因；只选一部分时，没选的页统计不丢。 */
    public function test_sheet_overview_and_reselect(): void
    {
        $this->makeProducts(['SKU-A']);
        $this->actingAs($this->makeUser());
        $res = $this->upload([
            '11.30' => [XlsxFixture::SHIP_HEADER, XlsxFixture::ship(['order' => 'A-1', 'date' => '2026-11-29']), XlsxFixture::ship(['order' => 'A-2'])],
            '12.1' => [XlsxFixture::SHIP_HEADER, XlsxFixture::ship(['order' => 'B-1', 'date' => '2026-12-01'])],
            'Sheet2' => [['仓库写法', '规范仓库'], ['美西', '一诺美西']],
            '空页' => [XlsxFixture::SHIP_HEADER],
        ])->assertCreated();
        $sheets = collect($res->json('sheets'))->keyBy('name');
        $this->assertSame([2, '2026-11-29', '2026-11-30', null], [$sheets['11.30']['rows'], $sheets['11.30']['from'], $sheets['11.30']['to'], $sheets['11.30']['skip']]);
        $this->assertSame('跳过：没有业务表头', $sheets['Sheet2']['skip']);
        $this->assertSame('跳过：页内无数据行', $sheets['空页']['skip']);
        $this->assertSame(3, $res->json('summary.counts.new'));

        $again = $this->postJson('/api/imports/'.$res->json('id').'/preview', ['sheets' => ['12.1']])->assertOk();
        $this->assertSame(1, $again->json('summary.counts.new'));
        $this->assertSame(['12.1'], $again->json('summary.sheets_selected'));
        $this->assertSame(2, collect($again->json('sheets'))->firstWhere('name', '11.30')['rows']);
    }

    /** 导入记录列表（3.5）：批次号、按类型和「只看有问题的批次」筛选；没有 batches.view_all 只看自己的。 */
    public function test_records_list_filters(): void
    {
        $this->makeProducts(['SKU-A']);
        $op = $this->makeUser(['销售运营'], ['OS-MR'], [], 'op1');
        $this->actingAs($op);
        $ok = $this->upload(['12.1' => [XlsxFixture::SHIP_HEADER, XlsxFixture::ship(['order' => 'L-1'])]], 'ok.xlsx');
        $bad = $this->upload(['12.1' => [XlsxFixture::SHIP_HEADER, XlsxFixture::ship(['order' => 'L-2', 'sku' => 'NOPE'])]], 'bad.xlsx');
        $this->assertSame((int) substr($ok->json('batch_no'), -3) + 1, (int) substr($bad->json('batch_no'), -3), '当天序号递增');

        $this->assertSame([$bad->json('id')], array_column($this->getJson('/api/imports?problems=1')->json('data'), 'id'));
        $this->assertCount(2, $this->getJson('/api/imports?kind=shipping')->json('data'));
        $this->assertCount(0, $this->getJson('/api/imports?kind=products')->json('data'));
        $this->assertCount(2, $this->getJson('/api/imports?from='.now()->format('Y-m-d'))->json('data'));
        $this->assertSame('previewed', $this->getJson('/api/imports')->json('data.0.status'));

        $this->actingAs($this->makeUser(['销售运营'], ['OS-MR'], [], 'op2'));
        $this->assertSame([], $this->getJson('/api/imports')->json('data'));
        $this->actingAs($this->makeUser(username: 'admin1'));
        $list = $this->getJson('/api/imports')->assertOk();
        $this->assertCount(2, $list->json('data'));
        $this->assertSame(['op1'], array_column($list->json('users'), 'name'));
    }

    /**
     * 表里有空行时行号和 Excel 一致（测试 9f319e1 问题 1）：第 1 行标题、第 2 行空、第 3 行表头、第 4、5 行数据、第 6 行空，
     * 第 7 行 SKU 未建档 → 预览和问题行都是第 7 行；失败文件里表头还在第 3 行（上面的空行保留）。
     */
    public function test_row_numbers_match_excel_when_sheet_has_blank_rows(): void
    {
        $this->makeProducts(['SKU-A']);
        $this->actingAs($this->makeUser());
        $res = $this->upload(['12.1' => [
            ['发货情况表（示例标题）'],
            [],
            XlsxFixture::SHIP_HEADER,
            XlsxFixture::ship(['order' => 'N-1']),
            XlsxFixture::ship(['order' => 'N-2']),
            [],
            XlsxFixture::ship(['order' => 'N-3', 'sku' => 'NOT-IN-LIST']),
        ]]);
        $rows = collect($this->getJson('/api/imports/'.$res->json('id').'/rows')->json('data'))->pluck('row_no', 'ref')->all();
        $this->assertEquals(['N-1' => 4, 'N-2' => 5, 'N-3' => 7], $rows);
        $this->assertSame(3, collect($res->json('sheets'))->firstWhere('name', '12.1')['header_row']);

        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk();
        $path = $this->get('/api/imports/'.$res->json('id').'/failures')->assertOk()->baseResponse->getFile()->getPathname();
        $read = collect(iterator_to_array((new SpreadsheetReader($path))->rows(), false))->keyBy('row');
        $this->assertSame([1, 3, 4], $read->keys()->all(), '标题在第 1 行，空行保留，表头在第 3 行，失败行接在后面');
        $this->assertSame('失败原因', $read[3]['values'][21]);
        $this->assertSame('N-3', $read[4]['values'][6]);
    }

    /** 上传上限 50MB（需求说明 3.2）：超过时提示「单个文件不超过 50MB」。 */
    public function test_files_over_50mb_are_rejected(): void
    {
        $this->actingAs($this->makeUser());
        $big = UploadedFile::fake()->create('大文件.xlsx', 50 * 1024 + 1);
        $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => $big])
            ->assertStatus(422)->assertJsonPath('errors.file.0', '单个文件不超过 50MB');
    }

    /** 导入记录的入口权限和菜单一致：没有任何导入权限、也没有 batches.view_all 的人（如只读）不能看列表（测试 9f319e1 轻微 2）。 */
    public function test_records_list_requires_an_import_permission(): void
    {
        $this->actingAs($this->makeUser(['只读'], null, null, 'ro1'));
        $this->getJson('/api/imports')->assertForbidden();
    }

    /** 找不到发货表表头的文件：预览失败（解析失败），提示没有找到发货情况表的业务页，批次留着可以放弃。 */
    public function test_missing_headers_fail_to_parse(): void
    {
        $this->actingAs($this->makeUser());
        $res = $this->upload(['Sheet1' => [['随便', '表头']]]);
        $res->assertCreated()->assertJsonPath('status', 'failed');
        $this->assertStringContainsString('没有找到发货情况表的业务页', $res->json('error'));
        $this->assertTrue($res->json('can_discard'));
        $this->deleteJson('/api/imports/'.$res->json('id'))->assertOk();
    }
}
