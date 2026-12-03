<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property Carbon $as_of_date
 * @property string $source
 */
class StockSnapshot extends Model
{
    protected $fillable = ['as_of_date', 'source', 'batch_id', 'sku_count', 'total_qty', 'overseas_qty', 'created_by'];

    protected function casts(): array
    {
        return ['as_of_date' => 'date:Y-m-d'];
    }

    /** @return HasMany<StockSnapshotLine, $this> */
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
