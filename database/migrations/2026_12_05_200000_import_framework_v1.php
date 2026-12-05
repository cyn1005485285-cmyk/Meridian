<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 第一批 ②：导入框架和发货表（需求说明 v1.13 3.2、3.5）。
 * - import_batches 加批次号 batch_no（B + 上传日期 + 当天序号，如 B20261203-001，按原型「导入记录」）；
 * - import_rows 加店铺（预览按店铺筛选）和排序键（预览默认先显示失败、冲突、无权限的行）；
 * - ship_lines 加 categories（一行可以有多个类别，D-多类别）；订单日期改为可空（只保留记录的行日期为空时照样入库，D-空数量日期）。
 */
return new class extends Migration
{
    /** 加列、建索引，并给已有数据补批次号和行类别。 */
    public function up(): void
    {
        Schema::table('import_batches', function (Blueprint $table) {
            $table->string('batch_no', 20)->nullable()->after('id')->comment('批次号：B + 上传日期（北京时间）+ 当天序号');
        });
        // 已有批次按上传日期补批次号（同一天按 id 顺序编 001、002…）
        $seq = [];
        foreach (DB::table('import_batches')->orderBy('id')->get(['id', 'created_at']) as $b) {
            $day = $b->created_at ? date('Ymd', strtotime((string) $b->created_at)) : '00000000';
            $seq[$day] = ($seq[$day] ?? 0) + 1;
            DB::table('import_batches')->where('id', $b->id)->update(['batch_no' => sprintf('B%s-%03d', $day, $seq[$day])]);
        }
        Schema::table('import_batches', function (Blueprint $table) {
            $table->unique('batch_no');
        });

        Schema::table('import_rows', function (Blueprint $table) {
            $table->string('store', 60)->nullable()->after('status')->comment('识别出的店铺（发货表预览按店铺筛选）');
            $table->unsignedTinyInteger('sort_key')->default(9)->after('store')->comment('预览排序：失败 0、冲突 1、无权限 2、更新 3、新增 4、无变化 5');
            $table->index(['batch_id', 'sort_key', 'id']);
            $table->index(['batch_id', 'store']);
            $table->index(['batch_id', 'sheet']);
        });

        Schema::table('ship_lines', function (Blueprint $table) {
            $table->string('categories', 100)->default('')->after('line_type')
                ->comment('行类别，逗号分隔：reissue 补发 / exchange 换货 / sample 送测测评 / not_shipped 非真实发货 / no_sku 公司SKU为空；空表示正常');
            $table->date('order_date')->nullable()->change();
        });
        // 已有的行：原来的单一类别就是它的类别
        DB::table('ship_lines')->where('line_type', '!=', 'normal')->update(['categories' => DB::raw('line_type')]);
    }

    /** 回滚：去掉这几列和索引（订单日期为空的行先补成入库日期，才能改回不可空）。 */
    public function down(): void
    {
        DB::table('ship_lines')->whereNull('order_date')->update(['order_date' => DB::raw('DATE(created_at)')]);
        Schema::table('ship_lines', function (Blueprint $table) {
            $table->dropColumn('categories');
            $table->date('order_date')->nullable(false)->change();
        });
        Schema::table('import_rows', function (Blueprint $table) {
            $table->dropIndex(['batch_id', 'sort_key', 'id']);
            $table->dropIndex(['batch_id', 'store']);
            $table->dropIndex(['batch_id', 'sheet']);
            $table->dropColumn(['store', 'sort_key']);
        });
        Schema::table('import_batches', function (Blueprint $table) {
            $table->dropUnique(['batch_no']);
            $table->dropColumn('batch_no');
        });
    }
};
