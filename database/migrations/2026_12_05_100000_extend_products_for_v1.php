<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 商品表按需求说明 v1.12 3.1 扩充字段（D-商品字段、D-独立SKU、D-组装、D-币种、D-包装、D-图片、D-上架日期）。
 * v0.1.0 的「商品名称、分类、商品分层」不在 v1 的字段里，一并去掉（v1 用 SPU、款式、类型、等级代替）。
 */
return new class extends Migration
{
    /** 加 v1 的字段，去掉 v0.1.0 的 name、category、tier。 */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // 关系：所属主 SKU 存主 SKU 的文本（建档后 SKU 不能改，销量合计到主 SKU 时直接按文本关联）
            $table->string('main_sku', 100)->nullable()->after('sku')->comment('所属主 SKU，空表示自己是主 SKU');
            // 组装分件：按「整套SKU-序号OF总件数」自动识别，不手填
            $table->string('set_sku', 100)->nullable()->after('main_sku')->comment('组装分件所属的整套 SKU');
            $table->unsignedSmallInteger('set_index')->nullable()->after('set_sku')->comment('分件序号');
            $table->unsignedSmallInteger('set_total')->nullable()->after('set_index')->comment('分件总数');
            // 基础信息
            $table->string('spu', 100)->nullable()->after('set_total')->comment('SPU（系列）');
            $table->string('style', 100)->nullable()->after('spu')->comment('款式');
            $table->decimal('size_in', 8, 2)->nullable()->after('style')->comment('尺寸（英寸）');
            $table->string('grade', 10)->nullable()->after('size_in')->comment('等级 A～F、N、未上架');
            $table->date('launch_date')->nullable()->after('status')->comment('上架日期，可以是未来日期（计划上架）');
            // 采购信息（最新采购价要 products.purchase_price 才能看）
            $table->decimal('purchase_price', 12, 2)->nullable()->after('launch_date')->comment('最新采购价');
            $table->char('price_currency', 3)->nullable()->after('purchase_price')->comment('采购价币种 CNY / USD');
            $table->string('factory', 30)->nullable()->after('price_currency')->comment('最新工厂（供应商编号）');
            // 分类属性
            $table->string('type', 20)->nullable()->after('factory')->comment('类型：吊扇、灯等');
            $table->string('has_light', 10)->nullable()->after('type')->comment('是否有灯');
            $table->string('light_type', 20)->nullable()->after('has_light')->comment('光源类型');
            $table->string('blade_material', 20)->nullable()->after('light_type')->comment('扇叶材质');
            $table->unsignedSmallInteger('blade_count')->nullable()->after('blade_material')->comment('扇叶数量');
            // 包装规格：只存厘米、千克（D-包装），英寸、磅、CBM 由系统换算
            $table->decimal('box_length_cm', 8, 2)->nullable()->after('blade_count');
            $table->decimal('box_width_cm', 8, 2)->nullable()->after('box_length_cm');
            $table->decimal('box_height_cm', 8, 2)->nullable()->after('box_width_cm');
            $table->decimal('gross_weight_kg', 8, 2)->nullable()->after('box_height_cm');
            $table->decimal('net_weight_kg', 8, 2)->nullable()->after('gross_weight_kg');
            // 商品图片：一张主图，存在本地磁盘，经接口读取
            $table->string('image_path')->nullable()->after('remark');
            $table->foreignId('created_by')->nullable()->after('image_path')->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            $table->index('main_sku');
            $table->index('set_sku');
        });
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['name', 'category', 'tier']);
        });

        // 已有的商品里按写法是组装分件、整套 SKU 也已建档的，补上整套 SKU 和序号，所属主 SKU 就是整套 SKU（D-组装）
        $skus = DB::table('products')->pluck('sku')->mapWithKeys(fn ($s) => [mb_strtoupper($s) => $s]);
        foreach (DB::table('products')->get(['id', 'sku']) as $p) {
            if (preg_match('/^(.+)-(\d+)OF(\d+)$/i', $p->sku, $m) && isset($skus[mb_strtoupper($m[1])])
                && (int) $m[3] >= 2 && (int) $m[2] >= 1 && (int) $m[2] <= (int) $m[3]) {
                DB::table('products')->where('id', $p->id)->update([
                    'main_sku' => $skus[mb_strtoupper($m[1])], 'set_sku' => $skus[mb_strtoupper($m[1])],
                    'set_index' => (int) $m[2], 'set_total' => (int) $m[3],
                ]);
            }
        }
    }

    /** 回滚：去掉 v1 的字段，恢复 v0.1.0 的 name、category、tier（原来的值不能恢复）。 */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['created_by']);
            $table->dropForeign(['updated_by']);
            $table->dropIndex(['main_sku']);
            $table->dropIndex(['set_sku']);
            $table->dropColumn([
                'main_sku', 'set_sku', 'set_index', 'set_total', 'spu', 'style', 'size_in', 'grade', 'launch_date',
                'purchase_price', 'price_currency', 'factory', 'type', 'has_light', 'light_type', 'blade_material', 'blade_count',
                'box_length_cm', 'box_width_cm', 'box_height_cm', 'gross_weight_kg', 'net_weight_kg', 'image_path', 'created_by', 'updated_by',
            ]);
        });
        Schema::table('products', function (Blueprint $table) {
            $table->string('name', 200)->nullable()->after('sku');
            $table->string('category', 60)->nullable()->after('name');
            $table->string('tier', 30)->nullable()->after('category');
        });
    }
};
