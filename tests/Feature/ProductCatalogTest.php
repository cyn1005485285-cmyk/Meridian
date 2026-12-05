<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Product;
use App\Support\Permissions;
use Illuminate\Http\UploadedFile;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/**
 * 商品清单页面的接口（需求说明 v1.11 3.1「验收标准」）。SKU 都是编造的（9xxxx 开头），不用真实资料。
 */
class ProductCatalogTest extends TestCase
{
    /** 新增商品时提交的完整字段（采购价、币种只有有权限的人才处理）。 */
    private function form(array $over = []): array
    {
        return array_merge([
            'sku' => '90001-BK', 'main_sku' => '', 'spu' => '90001系列', 'style' => '90001', 'type' => '吊扇', 'size_in' => '52',
            'grade' => 'B', 'status' => '在售', 'launch_date' => '', 'purchase_price' => '100.5', 'price_currency' => 'USD',
            'factory' => 'Z01', 'has_light' => '有灯', 'light_type' => 'led', 'blade_material' => 'ABS', 'blade_count' => '5',
            'box_length_cm' => '60', 'box_width_cm' => '30', 'box_height_cm' => '20', 'gross_weight_kg' => '6.5', 'net_weight_kg' => '5.5',
            'lead_days' => '', 'safety_days' => '0', 'remark' => '',
        ], $over);
    }

    /** 验收 1、8：没有 products.manage 的人（销售运营）看不到维护功能，调接口新增、编辑、传图、下模板都 403；只能改上架日期。 */
    public function test_manage_actions_need_products_manage(): void
    {
        $this->makeProducts(['90001-BK']);
        $id = Product::query()->value('id');
        $this->actingAs($this->makeUser(['销售运营']));
        $this->getJson('/api/products')->assertOk();
        $this->postJson('/api/products', $this->form(['sku' => '90009-BK']))->assertForbidden();
        $this->putJson("/api/products/{$id}", ['grade' => 'A'])->assertForbidden();
        $this->postJson("/api/products/{$id}/image", ['image' => UploadedFile::fake()->image('a.jpg')])->assertForbidden();
        $this->get('/api/products/template')->assertForbidden();

        $this->putJson("/api/products/{$id}/launch-date", ['launch_date' => '2025/6/18'])->assertOk()->assertJsonPath('launch_date', '2025-06-18');
        $log = AuditLog::query()->where('action', '修改上架日期')->latest('id')->first();
        $this->assertSame('90001-BK', $log->target);
        $this->assertSame('上架日期 空 → 2025-06-18', $log->detail);
        $this->putJson("/api/products/{$id}/launch-date", ['launch_date' => '2025年6月18日'])->assertStatus(422);

        // 只读角色两样都没有
        $this->actingAs($this->makeUser(['只读'], username: 'reader'));
        $this->putJson("/api/products/{$id}/launch-date", ['launch_date' => '2025-06-18'])->assertForbidden();
    }

    /** 验收 2：没有 products.purchase_price 的人（物流）列表、详情里都拿不到采购价和币种；编辑时带了也不生效。财务能看到。 */
    public function test_purchase_price_needs_permission(): void
    {
        $this->actingAs($this->makeUser());
        $id = $this->postJson('/api/products', $this->form())->assertCreated()->json('id');

        $this->actingAs($this->makeUser(['物流'], username: 'logistics'));
        $row = $this->getJson('/api/products')->assertOk()->json('data.0');
        $this->assertArrayNotHasKey('purchase_price', $row);
        $this->assertArrayNotHasKey('price_currency', $row);
        $this->assertArrayNotHasKey('purchase_price', $this->getJson("/api/products/{$id}")->json());
        $this->putJson("/api/products/{$id}", ['purchase_price' => '1', 'price_currency' => '', 'grade' => 'A'])->assertOk();
        $p = Product::query()->find($id);
        $this->assertSame('100.50', $p->purchase_price);
        $this->assertSame('USD', $p->price_currency);
        $this->assertSame('A', $p->grade);

        $this->actingAs($this->makeUser(['财务'], username: 'finance'));
        $this->getJson("/api/products/{$id}")->assertOk()->assertJsonPath('purchase_price', '100.50')->assertJsonPath('price_currency', 'USD');
    }

    /** 验收 3、6：SKU 按文本保存（保留前导零）；下拉不区分大小写存标准写法；采购价有值、币种为空时算「资料不全」；数字格式不对按字段报错。 */
    public function test_create_keeps_text_sku_and_validates_fields(): void
    {
        $this->actingAs($this->makeUser());
        $res = $this->postJson('/api/products', $this->form(['sku' => '00123-XX', 'price_currency' => '']))->assertCreated();
        $res->assertJsonPath('sku', '00123-XX')->assertJsonPath('light_type', 'LED')->assertJsonPath('cbm', '0.0360')
            ->assertJsonPath('size_in', '52')->assertJsonPath('box_in', ['23.6', '11.8', '7.9'])->assertJsonPath('gross_weight_lb', '14.3');
        $this->getJson('/api/products?incomplete=1')->assertJsonPath('total', 1);

        $this->postJson('/api/products', $this->form(['sku' => '00123-xx']))->assertStatus(422)->assertJsonValidationErrors(['sku']);
        $this->postJson('/api/products', $this->form(['sku' => '90002-BK', 'size_in' => '52寸', 'lead_days' => '0', 'safety_days' => '-1', 'status' => '']))
            ->assertStatus(422)->assertJsonValidationErrors(['size_in', 'lead_days', 'safety_days', 'status']);
        $this->postJson('/api/products', $this->form(['sku' => '90002-BK', 'grade' => 'G']))->assertStatus(422)->assertJsonValidationErrors(['grade']);
    }

    /** 验收 4：其他用名设所属主 SKU 后，「按主 SKU 分组」排在主 SKU 下面；所属主 SKU 不能是自己、不能指向其他用名、要已建档；挂着子 SKU 的主 SKU 不能再设所属主 SKU。 */
    public function test_main_sku_relations_and_group_order(): void
    {
        $this->actingAs($this->makeUser());
        foreach (['90001-BK', '90001-AA', '90001-BL'] as $sku) {
            $this->postJson('/api/products', $this->form(['sku' => $sku]))->assertCreated();
        }
        $alias = $this->postJson('/api/products', $this->form(['sku' => '90001-BK-T', 'main_sku' => '90001-bk']))->assertCreated();
        $alias->assertJsonPath('main_sku', '90001-BK');
        $this->assertSame(['90001-AA', '90001-BK', '90001-BK-T', '90001-BL'], array_column($this->getJson('/api/products')->json('data'), 'sku'));
        $this->assertSame(['90001-AA', '90001-BK', '90001-BK-T', '90001-BL'], array_column($this->getJson('/api/products?view=flat')->json('data'), 'sku'));
        $this->getJson('/api/products?q=90001-BK&only_main=1')->assertJsonPath('total', 1);
        $this->getJson('/api/products?q=90001-BK')->assertJsonPath('total', 2);

        $err = fn ($over) => $this->postJson('/api/products', $this->form($over))->assertStatus(422)->json('errors');
        $this->assertStringContainsString('只能指向主 SKU', $err(['sku' => '90001-BK-F', 'main_sku' => '90001-BK-T'])['main_sku'][0]);
        $this->assertStringContainsString('未建档', $err(['sku' => '90001-BK-F', 'main_sku' => '90099-BK'])['main_sku'][0]);
        $this->assertStringContainsString('不能是自己', $err(['sku' => '90001-BK-F', 'main_sku' => '90001-bk-f'])['main_sku'][0]);

        $main = Product::query()->where('sku', '90001-BK')->value('id');
        $this->putJson("/api/products/{$main}", ['main_sku' => '90001-AA'])->assertStatus(422)->assertJsonValidationErrors(['main_sku']);
        $detail = $this->getJson("/api/products/{$main}")->assertOk();
        $this->assertSame([['sku' => '90001-BK-T', 'relation' => '其他用名']], array_map(fn ($r) => ['sku' => $r['sku'], 'relation' => $r['relation']], $detail->json('related')));
    }

    /**
     * 验收 5（v1.11）：组装分件按写法自动识别「整套 第 1/2 件」，所属主 SKU 由系统推出（整套是主 SKU 时就是整套，所属主 SKU 列填了也不算）；
     * 整套 SKU 未建档、分件写法不对时保存失败；整套 SKU 显示「整套」；同一个整套可以有总件数不同的两种包装。
     */
    public function test_set_parts_are_recognised(): void
    {
        $this->actingAs($this->makeUser());
        $this->postJson('/api/products', $this->form(['sku' => '90005-BK-1OF2']))->assertStatus(422)->assertJsonValidationErrors(['sku']);
        $this->postJson('/api/products', $this->form(['sku' => '90005-BK']))->assertCreated();
        $this->postJson('/api/products', $this->form(['sku' => '90001-BK']))->assertCreated();
        $part = $this->postJson('/api/products', $this->form(['sku' => '90005-BK-1of2']))->assertCreated();
        $part->assertJsonPath('set_sku', '90005-BK')->assertJsonPath('set_index', 1)->assertJsonPath('set_total', 2)->assertJsonPath('main_sku', '90005-BK');
        foreach (['90005-BK-3OF2', '90005-BK-0OF2', '90005-BK-1OF1'] as $bad) {
            $this->assertSame('分件写法不对：序号要在 1 到总件数之间，总件数至少 2',
                $this->postJson('/api/products', $this->form(['sku' => $bad]))->assertStatus(422)->json('errors.sku.0'));
        }
        $this->postJson('/api/products', $this->form(['sku' => '90005-BK-2OF2', 'main_sku' => '90001-BK']))->assertCreated()->assertJsonPath('main_sku', '90005-BK');
        $this->postJson('/api/products', $this->form(['sku' => '90005-BK-1OF3']))->assertCreated();
        $rows = collect($this->getJson('/api/products')->json('data'))->keyBy('sku');
        $this->assertTrue($rows['90005-BK']['is_set']);
        $this->assertFalse($rows['90005-BK-1of2']['is_set']);
        $this->getJson('/api/products')->assertJsonPath('stats.parts', 3)->assertJsonPath('stats.mains', 2);
    }

    /**
     * v1.11、v1.12 草稿：整套 SKU 是其他用名（X-T）时，分件的所属主 SKU 取 X，组装所属整套仍是 X-T；
     * 「不能两层」只看挂在下面的其他用名：挂着分件的整套也能设所属主 SKU，分件跟着走；挂着其他用名的不能设。
     */
    public function test_set_parts_under_alias_follow_the_main(): void
    {
        $this->actingAs($this->makeUser());
        foreach (['90006-BK', '90007-BK', '90008-BK'] as $sku) {
            $this->postJson('/api/products', $this->form(['sku' => $sku]))->assertCreated();
        }
        $alias = $this->postJson('/api/products', $this->form(['sku' => '90006-BK-T', 'main_sku' => '90006-BK']))->json('id');
        $part = $this->postJson('/api/products', $this->form(['sku' => '90006-BK-T-1OF2']))->assertCreated();
        $part->assertJsonPath('main_sku', '90006-BK')->assertJsonPath('set_sku', '90006-BK-T');
        $this->postJson('/api/products', $this->form(['sku' => '90007-BK-1OF2']))->assertCreated();
        $this->postJson('/api/products', $this->form(['sku' => '90008-BK-T', 'main_sku' => '90008-BK']))->assertCreated();
        $id = fn (string $sku) => Product::query()->where('sku', $sku)->value('id');
        $mainOf = fn (string $sku) => Product::query()->where('sku', $sku)->value('main_sku');

        // 90007-BK 下面只挂着分件：可以挂到 90006-BK 下，分件跟着改
        $this->putJson('/api/products/'.$id('90007-BK'), ['main_sku' => '90006-BK'])->assertOk();
        $this->assertSame('90006-BK', $mainOf('90007-BK-1OF2'));
        $this->assertStringContainsString('1 个分件的所属主 SKU 跟着改为 90006-BK', AuditLog::query()->where('action', '编辑商品')->latest('id')->value('detail'));
        // 90008-BK 下面挂着其他用名：不能再设所属主 SKU
        $err = $this->putJson('/api/products/'.$id('90008-BK'), ['main_sku' => '90006-BK'])->assertStatus(422)->json('errors.main_sku.0');
        $this->assertSame('「90008-BK」下面还挂着其他用名，不能再设所属主 SKU', $err);

        // X-T 清空所属主 SKU 变回主 SKU，分件的所属主变回 X-T；再挂到别的主 SKU 下，分件跟着走
        $this->putJson("/api/products/{$alias}", ['main_sku' => ''])->assertOk();
        $this->assertSame('90006-BK-T', $mainOf('90006-BK-T-1OF2'));
        $related = $this->getJson("/api/products/{$alias}")->json('related');
        $this->assertSame([['90006-BK-T-1OF2', '分件 1/2']], array_map(fn ($r) => [$r['sku'], $r['relation']], $related));
        $this->putJson("/api/products/{$alias}", ['main_sku' => '90008-BK'])->assertOk();
        $this->assertSame('90008-BK', $mainOf('90006-BK-T-1OF2'));
        // 主 SKU 的关联 SKU 里，整套是其他用名的分件写明是哪个整套的
        $related = $this->getJson('/api/products/'.$id('90008-BK'))->json('related');
        $this->assertContains(['90006-BK-T-1OF2', '分件 1/2（90006-BK-T）'], array_map(fn ($r) => [$r['sku'], $r['relation']], $related));
    }

    /** 验收 7、9：填上架日期后「缺上架日期」个数减 1（分件不算）；上架日期在今天之后显示「计划上架」。编辑时空值清空字段，记修改前后值。 */
    public function test_launch_date_counts_and_planned(): void
    {
        $this->actingAs($this->makeUser());
        $a = $this->postJson('/api/products', $this->form(['sku' => '90007-BK']))->json('id');
        $this->postJson('/api/products', $this->form(['sku' => '90008-BK']))->assertCreated();
        $this->postJson('/api/products', $this->form(['sku' => '90008-BK-1OF2']))->assertCreated();
        $this->postJson('/api/products', $this->form(['sku' => '90009-BK', 'status' => '淘汰']))->assertCreated();
        $this->getJson('/api/products')->assertJsonPath('stats.no_launch', 2);
        $this->getJson('/api/products?no_launch=1')->assertJsonPath('total', 2);

        $this->putJson("/api/products/{$a}", ['launch_date' => now()->addDays(3)->format('Y-m-d')])->assertOk()->assertJsonPath('planned', true);
        $this->getJson('/api/products')->assertJsonPath('stats.no_launch', 1);
        $this->putJson("/api/products/{$a}", ['launch_date' => '2024-01-02', 'remark' => '', 'spu' => ''])->assertOk()
            ->assertJsonPath('planned', false)->assertJsonPath('spu', null);
        $log = AuditLog::query()->where('action', '编辑商品')->latest('id')->first();
        $this->assertStringContainsString('SPU 90001系列 → 空', $log->detail);
    }

    /** 3.1「上传图片」：jpg / png / webp 不超过 5MB，生成缩略图，读图要 products.view；换图记操作日志。 */
    public function test_image_upload_and_read(): void
    {
        $this->actingAs($this->makeUser());
        $id = $this->postJson('/api/products', $this->form())->json('id');
        $this->postJson("/api/products/{$id}/image", ['image' => UploadedFile::fake()->create('a.gif', 10, 'image/gif')])->assertStatus(422);
        $this->postJson("/api/products/{$id}/image", ['image' => UploadedFile::fake()->image('a.png', 800, 600)])->assertOk()->assertJsonPath('has_image', true);
        $this->get("/api/products/{$id}/image?size=thumb")->assertOk();
        $this->postJson("/api/products/{$id}/image", ['image' => UploadedFile::fake()->image('b.jpg', 400, 400)])->assertOk();
        $this->assertSame(['上传商品图片', '更换商品图片'], AuditLog::query()->where('target', '90001-BK')->where('action', 'like', '%图片')->orderBy('id')->pluck('action')->all());
        $this->getJson('/api/products?incomplete=1')->assertJsonPath('total', 0);

        $this->actingAs($this->makeUser([Permissions::ROLE_ADMIN], username: 'other'));
        $this->get("/api/products/{$id}/image")->assertOk();
    }

    /** 第四节：下载的模板是两页（商品清单、填写说明），表头 24 列，和产品提供的模板一致。 */
    public function test_template_download(): void
    {
        $this->actingAs($this->makeUser(['物流']));
        $res = $this->get('/api/products/template')->assertOk();
        // 下载用的是临时文件（发送后删除），测试里没有真的发送，直接读这个文件
        $path = $res->baseResponse->getFile()->getPathname();
        $reader = new Reader;
        $reader->open($path);
        $sheets = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()] = $row->toArray();
                break;
            }
        }
        $reader->close();
        $this->assertSame(['商品清单', '填写说明'], array_keys($sheets));
        $this->assertCount(24, $sheets['商品清单']);
        $this->assertSame(['公司SKU', '所属主SKU'], array_slice($sheets['商品清单'], 0, 2));
        $this->assertSame('上架日期', $sheets['商品清单'][8]);
    }
}
