<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * 库存快照（表 stock_snapshots）：一次库存导入（或以后从三方仓拉取）生成一份，记库存日期、来源、SKU 数和合计。各仓各 SKU 的数量在 StockSnapshotLine。
 *
 * @property int $id
 * @property Carbon $as_of_date
 * @property string $source
 */
class StockSnapshot extends Model
{
    protected $fillable = ['as_of_date', 'source', 'batch_id', 'sku_count', 'total_qty', 'overseas_qty', 'created_by'];

    /** 字段类型转换：库存日期按 Y-m-d。 */
    protected function casts(): array
    {
        return ['as_of_date' => 'date:Y-m-d'];
    }

    /**
     * 这份快照里各 SKU 在各仓的数量。
     *
     * @return HasMany<StockSnapshotLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(StockSnapshotLine::class, 'snapshot_id');
    }

    /** 当前库存 = 最后写入的一份快照 */
    public static function current(): ?self
    {
        return static::query()->orderByDesc('id')->first();
    }
}
