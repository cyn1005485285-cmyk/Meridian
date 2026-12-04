<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 库存相关表：库存快照、快照明细、库存批次（预留）。
 */
return new class extends Migration
{
    /** 建库存相关的三张表。 */
    public function up(): void
    {
        // 每次上传可用库存表 = 一份完整快照；当前库存取最后上传的一份
        Schema::create('stock_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('as_of_date')->comment('库存日期');
            $table->string('source', 30)->default('manual_upload')->comment('manual_upload；以后对接三方仓时为对应来源');
            $table->foreignId('batch_id')->nullable()->constrained('import_batches')->cascadeOnDelete();
            $table->unsignedInteger('sku_count')->default(0);
            $table->bigInteger('total_qty')->default(0);
            $table->bigInteger('overseas_qty')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
        });

        // 表 stock_snapshot_lines：库存快照明细：某份快照里某个 SKU 在某个仓库的可用数量
        Schema::create('stock_snapshot_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('snapshot_id')->constrained('stock_snapshots')->cascadeOnDelete();
            $table->string('sku', 100);
            $table->foreignId('warehouse_id')->constrained();
            $table->integer('qty');
            $table->unique(['snapshot_id', 'sku', 'warehouse_id']);
            $table->index('sku');
        });

        // 预留：三方海外仓的入库批次库存。一期不写入、不显示。
        Schema::create('stock_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->constrained();
            $table->string('sku', 100);
            $table->string('lot_no', 100);
            $table->date('inbound_date')->nullable();
            $table->integer('qty');
            $table->string('source', 30);
            $table->string('external_ref', 120)->nullable();
            $table->timestamps();
            $table->index(['warehouse_id', 'sku']);
        });
    }

    /** 回滚：删掉这三张表。 */
    public function down(): void
    {
        Schema::dropIfExists('stock_lots');
        Schema::dropIfExists('stock_snapshot_lines');
        Schema::dropIfExists('stock_snapshots');
    }
};
