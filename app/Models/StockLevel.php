<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 当前库存（表 stock_levels，D-库存覆盖）：某个 SKU 在某个仓库的可售数，每次导入按 SKU 覆盖。
 * 有库存记录的 SKU 在每个仓库都有一行（文件里没填的按 0）。
 *
 * @property int $id
 * @property string $sku
 * @property int $warehouse_id
 * @property int $qty
 */
class StockLevel extends Model
{
    public $timestamps = false;

    protected $fillable = ['sku', 'warehouse_id', 'qty'];
}
