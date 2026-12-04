<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 主数据表：币种、店铺和平台写法、仓库、发货表仓库写法、用户授权的店铺和仓库、商品、汇率。
 */
return new class extends Migration
{
    /** 建主数据各表。 */
    public function up(): void
    {
        // 表 currencies：币种：代码和名称，如 USD、EUR
        Schema::create('currencies', function (Blueprint $table) {
            $table->char('code', 3)->primary();
            $table->string('name', 30);
            $table->timestamps();
        });

        // 表 stores：店铺：编码、名称、平台、币种、计单规则（strip_cx / last_dash）、是否启用、排序
        Schema::create('stores', function (Blueprint $table) {
            $table->id();
            $table->string('code', 60)->unique()->comment('店铺编码，通常就是发货表「平台」列的写法');
            $table->string('name', 100);
            $table->string('platform', 60)->nullable()->comment('所属平台：Amazon、Home Depot 等');
            $table->char('currency', 3)->default('USD');
            $table->string('order_rule', 20)->default('strip_cx')
                ->comment('计单规则：strip_cx=去掉 -C数字；last_dash=取最后一个「-」前面的部分');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        // 表 store_labels：店铺的平台写法：发货表「平台」列的写法对应哪个店铺、行类别（正常 / 补发 / 送测）；label_norm 是归一后的写法，唯一
        Schema::create('store_labels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('label', 100)->comment('发货表里的写法');
            $table->string('label_norm', 100)->unique()->comment('去空格、转小写后的写法，用于匹配');
            $table->string('line_type', 20)->default('normal')->comment('normal / reissue 补发 / sample 送测测评');
            $table->timestamps();
        });

        // 表 warehouses：仓库：库存表里的各仓，类型（海外仓 / 平台仓）、表头其他写法、库存来源和三方仓编码（预留）
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60)->unique()->comment('与可用库存表表头一致');
            $table->string('kind', 20)->default('overseas')->comment('overseas 海外仓 / platform 平台仓');
            $table->json('header_aliases')->nullable()->comment('库存表表头的其他写法');
            $table->string('stock_source', 30)->default('manual_upload')->comment('库存来源：manual_upload，以后可接三方仓');
            $table->string('external_code', 100)->nullable()->comment('三方仓编码（预留）');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        // 表 ship_warehouse_labels：发货表「仓库」列的写法登记：规范名称、是否真实发货（v0.1.0 的做法，v1 起改为关键词判断）
        Schema::create('ship_warehouse_labels', function (Blueprint $table) {
            $table->id();
            $table->string('label', 100)->comment('发货表「海外仓」列的写法');
            $table->string('label_norm', 100)->unique();
            $table->string('warehouse_name', 60)->comment('规范名称');
            $table->boolean('is_real')->default(true)->comment('false 表示非真实发货（缺货、延迟、刷单空包、other、/）');
            $table->timestamps();
        });

        // 表 user_stores：用户授权的店铺（多对多）
        Schema::create('user_stores', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'store_id']);
        });

        // 表 user_warehouses：用户授权的仓库（多对多）
        Schema::create('user_warehouses', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'warehouse_id']);
        });

        // 表 products：商品：公司 SKU 档案，名称、类别、等级、状态、提前期、安全天数（v0.1.0 的字段，v1 起扩充）
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('sku', 100)->unique()->comment('公司 SKU');
            $table->string('name', 200)->nullable();
            $table->string('category', 60)->nullable();
            $table->string('tier', 30)->nullable()->comment('商品分层：种子链接、走量款、求利润款等');
            $table->string('status', 20)->default('在售');
            $table->unsignedSmallInteger('lead_days')->nullable()->comment('提前期，空则用系统默认');
            $table->unsignedSmallInteger('safety_days')->nullable()->comment('安全天数，空则用系统默认');
            $table->string('remark', 500)->nullable();
            $table->timestamps();
        });

        // 表 fx_rates：每日汇率：某天 1 单位 base 币种折合多少 USD；同一天同一币种只有一条
        Schema::create('fx_rates', function (Blueprint $table) {
            $table->id();
            $table->date('rate_date');
            $table->char('base', 3);
            $table->char('quote', 3)->default('USD');
            $table->decimal('rate', 18, 8);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['rate_date', 'base', 'quote']);
        });
    }

    /** 回滚：按依赖关系倒序删表。 */
    public function down(): void
    {
        Schema::dropIfExists('fx_rates');
        Schema::dropIfExists('products');
        Schema::dropIfExists('user_warehouses');
        Schema::dropIfExists('user_stores');
        Schema::dropIfExists('ship_warehouse_labels');
        Schema::dropIfExists('warehouses');
        Schema::dropIfExists('store_labels');
        Schema::dropIfExists('stores');
        Schema::dropIfExists('currencies');
    }
};
