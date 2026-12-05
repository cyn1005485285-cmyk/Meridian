<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 库存改为按 SKU 覆盖（需求说明 v1.14 3.3、3.7，D-库存覆盖、D-变更记录）：
 * - 原来每次上传生成一份完整快照（stock_snapshots / stock_snapshot_lines），当前库存取最新一份；
 * - 现在只保存每个 SKU 当前在各仓的可售数（stock_levels）和库存更新日期（stock_items），
 *   每次导入时新增、有变化的 SKU 各仓「原值 → 新值」记在 stock_changes，替代原来的「查看历史快照」。
 * 已有数据：最新一份快照转成当前库存（库存更新日期取那份快照的库存日期），然后删掉两张快照表。
 */
return new class extends Migration
{
    /** 建三张新表，把最新一份快照搬过来，删掉快照表。 */
    public function up(): void
    {
        // 每个出现过在库存表里的 SKU 一行：库存更新日期（北京时间上传当天）、最后一次覆盖它的导入批次
        Schema::create('stock_items', function (Blueprint $table) {
            $table->id();
            $table->string('sku', 100)->unique();
            $table->date('updated_on')->comment('库存更新日期：最近一次导入里出现这个 SKU 的上传日期（北京时间）');
            $table->foreignId('batch_id')->nullable()->constrained('import_batches')->nullOnDelete();
            $table->timestamps();
        });

        // 当前库存：某个 SKU 在某个仓库的可售数。有 stock_items 行的 SKU 在 11 个仓都有一行（没填的是 0）
        Schema::create('stock_levels', function (Blueprint $table) {
            $table->id();
            $table->string('sku', 100);
            $table->foreignId('warehouse_id')->constrained();
            $table->integer('qty');
            $table->unique(['sku', 'warehouse_id']);
            $table->index('warehouse_id');
        });

        // 库存变更记录（D-变更记录、3.14）：一次导入里新增或有变化的 SKU 一行，changes 是有变化的仓库
        // [{w: 仓库 ID, from: 原值, to: 新值}]；新增 SKU 的原值按 0 记（原型同此），is_new 标出来。无变化的 SKU 不记
        Schema::create('stock_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->nullable()->constrained('import_batches')->cascadeOnDelete();
            $table->string('sku', 100);
            $table->date('stock_date')->comment('库存日期：这次导入的上传日期（北京时间）');
            $table->boolean('is_new')->default(false)->comment('这次导入前库里没有这个 SKU 的库存记录');
            $table->json('changes');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['sku', 'id']);
        });

        // 最新一份快照转成当前库存（开发、验收库里可能有 v0.9.0 之前导入的快照）
        $snap = Schema::hasTable('stock_snapshots') ? DB::table('stock_snapshots')->orderByDesc('id')->first() : null;
        if ($snap) {
            $whIds = DB::table('warehouses')->pluck('id')->all();
            $lines = DB::table('stock_snapshot_lines')->where('snapshot_id', $snap->id)->get(['sku', 'warehouse_id', 'qty'])->groupBy('sku');
            $now = now();
            foreach ($lines->chunk(500) as $part) {
                $items = [];
                $levels = [];
                foreach ($part as $sku => $rows) {
                    $items[] = ['sku' => $sku, 'updated_on' => $snap->as_of_date, 'batch_id' => $snap->batch_id, 'created_at' => $now, 'updated_at' => $now];
                    $qty = $rows->pluck('qty', 'warehouse_id');
                    foreach ($whIds as $id) {
                        $levels[] = ['sku' => $sku, 'warehouse_id' => $id, 'qty' => (int) ($qty[$id] ?? 0)];
                    }
                }
                DB::table('stock_items')->insert($items);
                DB::table('stock_levels')->insert($levels);
            }
        }
        Schema::dropIfExists('stock_snapshot_lines');
        Schema::dropIfExists('stock_snapshots');
    }

    /** 回滚：重建两张快照表，把当前库存存成一份快照（库存日期取最近的库存更新日期），删掉三张新表。 */
    public function down(): void
    {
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
        Schema::create('stock_snapshot_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('snapshot_id')->constrained('stock_snapshots')->cascadeOnDelete();
            $table->string('sku', 100);
            $table->foreignId('warehouse_id')->constrained();
            $table->integer('qty');
            $table->unique(['snapshot_id', 'sku', 'warehouse_id']);
            $table->index('sku');
        });
        $latest = DB::table('stock_items')->max('updated_on');
        if ($latest) {
            $kinds = DB::table('warehouses')->pluck('kind', 'id');
            $levels = DB::table('stock_levels')->get(['sku', 'warehouse_id', 'qty']);
            $id = DB::table('stock_snapshots')->insertGetId([
                'as_of_date' => $latest, 'source' => 'manual_upload',
                'sku_count' => $levels->pluck('sku')->unique()->count(),
                'total_qty' => $levels->sum('qty'),
                'overseas_qty' => $levels->filter(fn ($l) => ($kinds[$l->warehouse_id] ?? null) === 'overseas')->sum('qty'),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($levels->chunk(1000) as $part) {
                DB::table('stock_snapshot_lines')->insert($part->map(fn ($l) => [
                    'snapshot_id' => $id, 'sku' => $l->sku, 'warehouse_id' => $l->warehouse_id, 'qty' => $l->qty,
                ])->values()->all());
            }
        }
        Schema::dropIfExists('stock_changes');
        Schema::dropIfExists('stock_levels');
        Schema::dropIfExists('stock_items');
    }
};
