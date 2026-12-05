<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 发货表「仓库」列的写法登记（表 ship_warehouse_labels）：写法、规范的仓库名称、是不是真实发货。v0.1.0 的做法，v1 起改成按关键词判断非真实发货，恢复导入时调整。
 *
 * @property int $id
 * @property string $label
 * @property string $label_norm
 * @property string $warehouse_name
 * @property bool $is_real
 */
class ShipWarehouseLabel extends Model
{
    protected $fillable = ['label', 'label_norm', 'warehouse_name', 'is_real'];

    /** 字段类型转换：是否真实发货是布尔值。 */
    protected function casts(): array
    {
        return ['is_real' => 'boolean'];
    }
}
