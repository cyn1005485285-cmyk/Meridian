<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 商品（表 products）：公司 SKU 档案。发货表、库存表里的公司 SKU 要在这里有记录。
 * 提前期、安全天数为空时，补货计算用系统参数里的默认值。（v0.1.0 的字段；需求说明 v1 起商品字段更多，恢复商品清单时扩充。）
 *
 * @property int $id
 * @property string $sku
 * @property int|null $lead_days
 * @property int|null $safety_days
 */
class Product extends Model
{
    public const EDITABLE = ['name', 'category', 'tier', 'status', 'lead_days', 'safety_days', 'remark'];

    protected $fillable = ['sku', 'name', 'category', 'tier', 'status', 'lead_days', 'safety_days', 'remark'];

    /** 字段类型转换：提前期、安全天数是整数。 */
    protected function casts(): array
    {
        return ['lead_days' => 'integer', 'safety_days' => 'integer'];
    }
}
