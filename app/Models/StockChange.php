<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 库存变更记录（表 stock_changes，D-变更记录，需求说明 v1.14 3.7、3.14）：一次导入里新增或有变化的 SKU 一行，
 * changes 是有变化的仓库「原值 → 新值」，形如 [{w: 仓库 ID, from: 原值, to: 新值}]。无变化的 SKU 不记。
 *
 * @property int $id
 * @property int|null $batch_id
 * @property string $sku
 * @property Carbon $stock_date
 * @property bool $is_new
 * @property array<int, array{w: int, from: int, to: int}> $changes
 * @property int|null $user_id
 * @property Carbon|null $created_at
 */
class StockChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['batch_id', 'sku', 'stock_date', 'is_new', 'changes', 'user_id'];

    /** 字段类型转换：库存日期按 Y-m-d，是否新增为布尔，变化列表存 JSON。 */
    protected function casts(): array
    {
        return ['stock_date' => 'date:Y-m-d', 'is_new' => 'boolean', 'changes' => 'array'];
    }

    /**
     * 这次变更来自哪个导入批次（批次号在详情里显示）。
     *
     * @return BelongsTo<ImportBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'batch_id');
    }

    /**
     * 导入人。
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
