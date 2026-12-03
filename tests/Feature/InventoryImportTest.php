<?php

namespace Tests\Feature;

use App\Models\StockSnapshot;
use Tests\Support\XlsxFixture;
use Tests\TestCase;

/** 可用库存表导入：空格按 0、合计行跳过、未建档 SKU 失败、覆盖为当前库存、撤销 */
class InventoryImportTest extends TestCase
{
    private function sheet(array $extra = []): array
    {
        $header = ['序号', 'sku', '大健云美西', '大健云美东', '基石海外仓', '商仓美西', '商仓美东', '一诺美西', 'mayson', '诺亚美西',
            'FBA -breezary', 'FBA- ZYD', 'CG', '海外仓合计', '总库存合计', '原始sku'];

        return array_merge([$header,
            [1, 'SKU-A', 5, null, 0, 0, 0, 10, 0, 0, 3, 0, 0, 15, 18, 'SKU-A'],
            [2, 38001, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 4, 0, 4, '38001'],
            [3, 'SKU-B', 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 8, 11, 'SKU-B'],
        ], $extra, [[4, null, 6, 1, 1, 1, 1, 11, 1, 1, 4, 1, 5, 23, 33, null]]);
    }

    public function test_inventory_snapshot_totals(): void
    {
        $this->makeProducts(['SKU-A', '38001', 'SKU-B']);
        $this->actingAs($this->makeUser());
        $res = $this->postJson('/api/imports', ['kind' => 'inventory', 'file' => XlsxFixture::upload(['1' => $this->sheet()], '12.1可用库存.xlsx')])->assertCreated();
        $s = $res->json('summary');
        $this->assertSame('2026-12-01', $res->json('options.as_of_date'));
        $this->assertSame(3, $s['sku_count']);
        $this->assertSame(23, $s['overseas_qty']);
        $this->assertSame(33, $s['total_qty']);
        $this->assertSame(1, $s['counts']['skipped_total_rows']);
        $this->assertSame(0, $s['total_mismatch_rows']);

        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk();
        $stock = $this->getJson('/api/stock')->assertOk();
        $this->assertSame(33, $stock->json('totals.total'));
        $this->assertSame(23, $stock->json('totals.overseas'));
        $this->assertCount(3, $stock->json('rows'));
    }

    public function test_unknown_sku_fails_and_revoke_restores_previous_snapshot(): void
    {
        $this->makeProducts(['SKU-A', '38001', 'SKU-B']);
        $this->actingAs($this->makeUser());
        $a = $this->postJson('/api/imports', ['kind' => 'inventory', 'file' => XlsxFixture::upload(['1' => $this->sheet()], '11.30可用库存.xlsx')]);
        $this->postJson('/api/imports/'.$a->json('id').'/commit')->assertOk();
        $first = StockSnapshot::current()->id;

        $b = $this->postJson('/api/imports', ['kind' => 'inventory', 'file' => XlsxFixture::upload(['1' => $this->sheet([[9, 'NEW-SKU', 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 1, 1, null]])], '12.1可用库存.xlsx')]);
        $this->assertSame(1, $b->json('summary.counts.fail'));
        $this->assertSame(['NEW-SKU'], array_column($b->json('summary.missing_skus'), 'value'));
        $this->postJson('/api/imports/'.$b->json('id').'/commit')->assertOk();
        $this->assertNotSame($first, StockSnapshot::current()->id);
        $this->postJson('/api/imports/'.$b->json('id').'/revoke')->assertOk();
        $this->assertSame($first, StockSnapshot::current()->id);
    }

    public function test_unknown_warehouse_column_blocks(): void
    {
        $this->makeProducts(['SKU-A']);
        $this->actingAs($this->makeUser());
        $sheet = [['sku', '大健云美西', '新仓库X', '一诺美西', '海外仓合计'], ['SKU-A', 1, 2, 3, 6]];
        $res = $this->postJson('/api/imports', ['kind' => 'inventory', 'file' => XlsxFixture::upload(['1' => $sheet])]);
        $res->assertCreated()->assertJsonPath('status', 'failed');
        $this->assertStringContainsString('新仓库X', $res->json('error'));
    }

    public function test_warehouse_scope_limits_visible_stock(): void
    {
        $this->makeProducts(['SKU-A', '38001', 'SKU-B']);
        $this->actingAs($this->makeUser());
        $res = $this->postJson('/api/imports', ['kind' => 'inventory', 'file' => XlsxFixture::upload(['1' => $this->sheet()])]);
        $this->postJson('/api/imports/'.$res->json('id').'/commit')->assertOk();

        $this->actingAs($this->makeUser(['物流'], null, ['一诺美西'], 'wl2'));
        $stock = $this->getJson('/api/stock')->assertOk();
        $this->assertSame(['一诺美西'], array_column($stock->json('warehouses'), 'name'));
        $this->assertSame(11, $stock->json('totals.total'));
    }
}
