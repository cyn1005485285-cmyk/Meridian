<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20)->comment('shipping 发货表 / inventory 库存表 / products 商品清单');
            $table->string('status', 20)->default('uploaded')
                ->comment('uploaded / previewing / previewed / committing / committed / failed / revoked / discarded');
            $table->string('original_name');
            $table->string('stored_path');
            $table->char('file_sha256', 64);
            $table->unsignedBigInteger('file_size');
            $table->json('options')->nullable()->comment('选择的工作表、库存日期等');
            $table->json('sheets')->nullable()->comment('文件里识别到的工作表');
            $table->json('summary')->nullable()->comment('预览或入库结果汇总');
            $table->unsignedTinyInteger('progress')->default(0);
            $table->text('error')->nullable();
            $table->foreignId('user_id')->constrained('users');
            $table->timestamp('committed_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['kind', 'file_sha256']);
            $table->index(['kind', 'status']);
        });

        Schema::create('import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('import_batches')->cascadeOnDelete();
            $table->string('sheet', 100)->nullable();
            $table->unsignedInteger('row_no')->nullable();
            $table->string('status', 20)->comment('new / update / same / duplicate / conflict / fail');
            $table->string('field', 60)->nullable();
            $table->string('message', 1000)->nullable();
            $table->string('ref', 200)->nullable()->comment('订单号或 SKU，便于查找');
            $table->json('data')->nullable();
            $table->index(['batch_id', 'status']);
        });

        // 导入覆盖、手工补录的前后值；撤销批次时据此恢复
        Schema::create('record_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->nullable()->constrained('import_batches')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('entity', 30)->comment('ship_line / product');
            $table->unsignedBigInteger('entity_id');
            $table->string('action', 20)->comment('update / manual_fill');
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['entity', 'entity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('record_changes');
        Schema::dropIfExists('import_rows');
        Schema::dropIfExists('import_batches');
    }
};
