<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 店铺（表 stores）：店铺编码、名称、平台、币种和计单规则。
 * 计单规则 order_rule：strip_cx = 去掉单号末尾的 -C数字（大多数店铺）；last_dash = 取最后一个「-」前面的部分（OS、HD 店铺）。
 * 发货表「平台」列的各种写法登记在 store_labels（StoreLabel）。
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $currency
 * @property string $order_rule
 */
class Store extends Model
{
    public const RULE_STRIP_CX = 'strip_cx';

    public const RULE_LAST_DASH = 'last_dash';

    protected $fillable = ['code', 'name', 'platform', 'currency', 'order_rule', 'is_active', 'sort'];

    /** 字段类型转换：是否启用是布尔值，排序号是整数。 */
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort' => 'integer'];
    }

    /**
     * 这个店铺在发货表「平台」列里的各种写法。
     *
     * @return HasMany<StoreLabel, $this>
     */
    public function labels(): HasMany
    {
        return $this->hasMany(StoreLabel::class);
    }
}
