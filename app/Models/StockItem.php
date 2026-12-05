<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 有库存记录的 SKU（表 stock_items，需求说明 v1.14 3.3、3.7，D-库存覆盖）：出现过在库存导入里的 SKU 一行，
 * 记库存更新日期（最近一次导入里出现它的上传日期，北京时间）和最后一次覆盖它的批次。
 * 没有这一行的 SKU 就是「没有库存记录」（D-无库存记录，动销与补货里可售数量显示缺项）。
 *
 * @property int $id
 * @property string $sku
 * @property Carbon $updated_on
 * @property int|null $batch_id
 */
class StockItem extends Model
{
    protected $fillable = ['sku', 'updated_on', 'batch_id'];

    /** 字段类型转换：库存更新日期按 Y-m-d。 */
    protected function casts(): array
    {
        return ['updated_on' => 'date:Y-m-d'];
    }
}
