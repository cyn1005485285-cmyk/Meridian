<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 发货相关表：发货行和它的客户资料（客户资料单独存，单独授权）。
 */
return new class extends Migration
{
    /** 建发货行和客户资料两张表。 */
    public function up(): void
    {
        // 表 ship_lines：发货行：发货情况表的每一行；line_key（店铺 + 完整订单号 + 客户名）唯一，order_key 用来数订单
        Schema::create('ship_lines', function (Blueprint $table) {
            $table->id();
            $table->char('line_key', 40)->unique()->comment('sha1(店铺|完整订单号|归一客户名)，同键以最新上传为准');
            $table->foreignId('store_id')->constrained();
            $table->string('label_raw', 100)->comment('发货表「平台」原文');
            $table->string('line_type', 20)->default('normal')
                ->comment('normal 正常 / reissue 补发 / sample 送测测评 / not_shipped 非真实发货 / no_sku 无公司SKU；只有 normal 计入出库、动销和下单数');
            $table->string('order_no', 120);
            $table->string('parent_no', 120)->comment('按店铺计单规则得到的母单号');
            $table->string('customer_name', 200)->nullable();
            $table->char('order_key', 40)->comment('sha1(母单号|归一客户名)，同店铺内同值算一个订单');
            $table->date('order_date');
            $table->string('order_date_note', 100)->nullable()->comment('订单日期后面的附注，如 replace');
            $table->date('ship_date')->nullable();
            $table->string('ship_date_raw', 60)->nullable();
            $table->string('tracking_no', 120)->nullable()->comment('0 和 / 按空处理');
            $table->string('platform_sku', 120)->nullable();
            $table->string('sku', 100)->nullable()->comment('公司 SKU');
            $table->integer('qty');
            $table->decimal('unit_cost', 14, 4)->nullable();
            $table->decimal('unit_price', 14, 4)->default(0);
            $table->boolean('price_missing')->default(false)->comment('单价为空或 #N/A，存 0 待补录');
            $table->boolean('cost_missing')->default(false);
            $table->char('currency', 3)->default('USD');
            $table->string('wh_raw', 100)->nullable()->comment('发货表「海外仓」原文');
            $table->string('wh_name', 60)->nullable();
            $table->string('mark', 60)->nullable()->comment('C 列标记，如 发、手动发、待确认订单');
            $table->string('order_count_raw', 20)->nullable()->comment('K 列单量原值，只保存不参与统计');
            $table->string('source_sheet', 100)->nullable();
            $table->unsignedInteger('source_row')->nullable();
            $table->foreignId('created_batch_id')->constrained('import_batches');
            $table->foreignId('updated_batch_id')->nullable()->constrained('import_batches');
            $table->timestamp('manual_updated_at')->nullable();
            $table->foreignId('manual_updated_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['order_date', 'store_id']);
            $table->index(['sku', 'order_date']);
            $table->index(['store_id', 'order_key']);
            $table->index('order_no');
            $table->index(['line_type', 'order_date']);
        });

        // 表 ship_line_contacts：发货行的客户资料（地址、城市、州、邮编、电话），和发货行一对一，按 orders.customer 权限查看
        Schema::create('ship_line_contacts', function (Blueprint $table) {
            $table->foreignId('line_id')->primary()->constrained('ship_lines')->cascadeOnDelete();
            $table->string('address1', 300)->nullable();
            $table->string('address2', 300)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('state', 60)->nullable();
            $table->string('zip', 30)->nullable();
            $table->string('phone', 60)->nullable();
        });
    }

    /** 回滚：删掉这两张表。 */
    public function down(): void
    {
        Schema::dropIfExists('ship_line_contacts');
        Schema::dropIfExists('ship_lines');
    }
};
