<?php

namespace Tests\Feature;

use App\Models\ImportBatch;
use App\Models\ShipLine;
use Illuminate\Http\UploadedFile;
use Tests\Support\XlsxFixture;
use Tests\TestCase;

/** 发货情况表导入：口径、覆盖、撤销、权限（数据全部虚构） */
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
            // 失败：SKU 未建档、平台未登记、数量为空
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

    /** 预览和入库按口径统计：只有正常发货行计入出库、动销和下单数，订单数按店铺计单规则算，其他类别只保留记录。 */
    public function test_preview_and_commit_follow_business_rules(): void
    {
        $this->makeProducts(['SKU-A', 'SKU-B']);
        $this->actingAs($this->makeUser());

        $res = $this->upload(['12.1' => $this->rows()])->assertCreated();
        $s = $res->json('summary');
        $this->assertSame('previewed', $res->json('status'));
        $this->assertEquals(['new' => 20, 'update' => 0, 'same' => 0, 'duplicate' => 0, 'conflict' => 0, 'fail' => 3, 'denied' => 0], $s['counts']);
        // 正常发货 14 行 / 15 件；下单数：OS 2 + HD 1 + Temu 2 + WF 2 + Lowes 2 + bestbuy 1 = 10
        $this->assertSame(14, $s['effective']['rows']);
        $this->assertSame(15, $s['effective']['qty']);
        $this->assertSame(10, $s['effective']['orders']);
        $this->assertSame(['Walmart-XX'], array_column($s['unknown_labels'], 'value'));
        $this->assertSame(['NOT-IN-LIST'], array_column($s['missing_skus'], 'value'));
        $this->assertSame(1, $s['price_missing']);
        $this->assertSame(0, ShipLine::query()->count(), '预览不写库');

        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk()->assertJsonPath('status', 'committed');
        $this->assertSame(20, ShipLine::query()->count());
        $types = ShipLine::query()->selectRaw('line_type, COUNT(*) n')->groupBy('line_type')->pluck('n', 'line_type')->all();
        $this->assertEquals(['normal' => 14, 'reissue' => 1, 'sample' => 1, 'not_shipped' => 3, 'no_sku' => 1], $types);
        $bby = ShipLine::query()->where('order_no', 'BBY01-0001-A')->first();
        $this->assertTrue($bby->price_missing);
        $this->assertSame(0.0, $bby->unit_price);
        $this->assertNull($bby->tracking_no);

        $sum = $this->getJson('/api/sales/summary?from=2026-11-01&to=2026-11-30')->assertOk();
        $this->assertSame(10, $sum->json('totals.orders'));
        $this->assertSame(15, $sum->json('totals.qty'));
    }

    /** 重复上传：没变的行记「无变化」，变了的以最新上传为准并列出改了什么；撤销后恢复旧值（v0.1.0 的撤销功能）。 */
    public function test_reupload_marks_unchanged_and_latest_wins_then_revoke_restores(): void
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
        $this->postJson('/api/imports/'.$second->json('id').'/commit')->assertOk();
        $line = ShipLine::query()->where('order_no', '900000002-1-C1')->first();
        $this->assertSame(3, $line->qty);
        $this->assertSame($second->json('id'), $line->updated_batch_id);

        // 先撤销第一批会被阻止（它的行之后又被第二批改过）
        $this->postJson('/api/imports/'.$first->json('id').'/revoke')->assertStatus(422);
        // 撤销第二批：数量恢复为 1，新增的单删除
        $this->postJson('/api/imports/'.$second->json('id').'/revoke')->assertOk();
        $this->assertSame(1, $line->fresh()->qty);
        $this->assertNull($line->fresh()->updated_batch_id);
        $this->assertFalse(ShipLine::query()->where('order_no', '900000099')->exists());
        $this->postJson('/api/imports/'.$first->json('id').'/revoke')->assertOk();
        $this->assertSame(0, ShipLine::query()->count());
    }

    /** 后一次上传单价为空时，保留之前补录的单价。 */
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
        $this->postJson('/api/imports/'.$b2->json('id').'/commit')->assertOk();
        $line->refresh();
        $this->assertSame(88.5, $line->unit_price);
        $this->assertFalse($line->price_missing);
        $this->assertSame('1ZNEW', $line->tracking_no);
    }

    /** 同一文件里完全相同的行只计一次、内容不同的判冲突；完全相同的文件已完整导入过时拦截重复上传。 */
    public function test_duplicate_rows_in_file_and_duplicate_file_rule(): void
    {
        $this->makeProducts(['SKU-A']);
        $this->actingAs($this->makeUser());
        $row = XlsxFixture::ship(['order' => 'D-1']);
        $changed = XlsxFixture::ship(['order' => 'D-1', 'qty' => 2]);
        $res = $this->upload(['11.30' => [XlsxFixture::SHIP_HEADER, $row], '12.1' => [XlsxFixture::SHIP_HEADER, $row, $changed]], 'dup.xlsx');
        $c = $res->json('summary.counts');
        $this->assertSame([1, 1, 1], [$c['new'], $c['duplicate'], $c['conflict']]);

        // 有冲突行的文件允许再次上传；完整导入过（无失败）的文件不允许
        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk();
        $file = XlsxFixture::upload(['12.1' => [XlsxFixture::SHIP_HEADER, XlsxFixture::ship(['order' => 'D-9'])]], 'clean.xlsx');
        $copy = tempnam(sys_get_temp_dir(), 'cp').'.xlsx';
        copy($file->getRealPath(), $copy);
        $ok = $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => $file])->assertCreated();
        $this->postJson('/api/imports/'.$ok->json('id').'/commit')->assertOk();
        $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => new UploadedFile($copy, 'clean.xlsx', null, null, true)])
            ->assertStatus(422)->assertJsonPath('reason', 'duplicate_file');
    }

    /** 运营只能导入自己授权店铺的行，其他店铺的行标「无权限」、不入库。 */
    public function test_operator_can_only_import_authorized_stores(): void
    {
        $this->makeProducts(['SKU-A']);
        $op = $this->makeUser(['销售运营'], ['OS-MR'], [], 'op1');
        $this->actingAs($op);
        $res = $this->upload(['12.1' => [XlsxFixture::SHIP_HEADER,
            XlsxFixture::ship(['label' => 'OS-MR', 'order' => 'S-1']),
            XlsxFixture::ship(['label' => 'HD-MR', 'order' => 'S-2']),
        ]])->assertCreated();
        $this->assertSame(1, $res->json('summary.counts.new'));
        $this->assertSame(1, $res->json('summary.counts.denied'));
        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk();
        $this->assertSame(['S-1'], ShipLine::query()->pluck('order_no')->all());

        // 物流角色不能导入发货表
        $this->actingAs($this->makeUser(['物流'], null, null, 'wl1'));
        $this->postJson('/api/imports', ['kind' => 'shipping', 'file' => XlsxFixture::upload(['12.1' => [XlsxFixture::SHIP_HEADER]])])->assertForbidden();
    }

    /** 找不到发货表表头的文件：预览失败，提示没有找到发货情况表的业务页，批次留着可以放弃。（旧版 .xls 的提示在 SpreadsheetReader 里，这里没测。） */
    public function test_old_xls_and_missing_headers_are_rejected(): void
    {
        $this->actingAs($this->makeUser());
        $res = $this->upload(['Sheet1' => [['随便', '表头']]]);
        $res->assertCreated()->assertJsonPath('status', 'failed');
        $this->assertStringContainsString('没有找到发货情况表的业务页', $res->json('error'));
        $this->assertSame(ImportBatch::query()->count(), 1);
    }
}
