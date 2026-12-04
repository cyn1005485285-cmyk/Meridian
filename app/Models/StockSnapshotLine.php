<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 库存快照明细（表 stock_snapshot_lines）：某份快照里，某个 SKU 在某个仓库的可用数量。 */
class StockSnapshotLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['snapshot_id', 'sku', 'warehouse_id', 'qty'];
}
