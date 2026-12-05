<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * 发货行（表 ship_lines）：发货情况表里的一行就是一条记录。
 * 唯一键 line_key = 店铺 + 完整订单号 + 归一后的客户名（OrderRules::lineKey），重复上传时按它覆盖。
 * order_key 是按店铺计单规则算出的「母单号 + 客户名」，数下单订单数用。
 * 行类别（需求说明 v1.13 3.2、K-类别、D-多类别）：categories 记这一行的全部类别（逗号分隔，空表示正常），
 * line_type 是其中第一个（没有就是 normal），只有正常行计入出库、动销和下单数，其他类别只保留记录。
 * 地址、电话等客户资料单独存在 ship_line_contacts（ShipLineContact），按 orders.customer 权限查看。
 *
 * @property int $id
 * @property string $line_key
 * @property int $store_id
 * @property string $line_type
 * @property string $categories
 * @property string $order_no
 * @property string $parent_no
 * @property string|null $customer_name
 * @property string $order_key
 * @property Carbon|null $order_date
 * @property string|null $order_date_note
 * @property string|null $wh_raw
 * @property string|null $mark
 * @property string|null $label_raw
 * @property string|null $sku
 * @property int $qty
 * @property float|null $unit_cost
 * @property float $unit_price
 * @property bool $price_missing
 * @property bool $cost_missing
 * @property string $currency
 * @property int $created_batch_id
 * @property int|null $updated_batch_id
 * @property Carbon|null $manual_updated_at
 */
class ShipLine extends Model
{
    public const TYPE_NORMAL = 'normal';

    public const TYPE_REISSUE = 'reissue';

    public const TYPE_EXCHANGE = 'exchange';

    public const TYPE_SAMPLE = 'sample';

    public const TYPE_NOT_SHIPPED = 'not_shipped';

    public const TYPE_NO_SKU = 'no_sku';

    /**
     * 行类别的中文名（需求说明 v1.13 3.2「行类别」：正常 / 补发 / 换货 / 送测测评 / 非真实发货 / 公司 SKU 为空）。
     * 只有正常行计入出库、动销和下单数；其余只保留记录。顺序也是一行有多个类别时的显示顺序。
     */
    public const TYPE_NAMES = [
        self::TYPE_NORMAL => '正常',
        self::TYPE_REISSUE => '补发',
        self::TYPE_EXCHANGE => '换货',
        self::TYPE_SAMPLE => '送测测评',
        self::TYPE_NOT_SHIPPED => '非真实发货',
        self::TYPE_NO_SKU => '公司 SKU 为空',
    ];

    /** 导入时比较、覆盖的字段（不含唯一键字段） */
    public const DATA_FIELDS = [
        'label_raw', 'line_type', 'categories', 'parent_no', 'customer_name', 'order_key', 'order_date', 'order_date_note',
        'ship_date', 'ship_date_raw', 'tracking_no', 'platform_sku', 'sku', 'qty', 'unit_cost', 'unit_price',
        'price_missing', 'cost_missing', 'currency', 'wh_raw', 'wh_name', 'mark', 'order_count_raw',
        'source_sheet', 'source_row',
    ];

    protected $guarded = ['id'];

    /** 字段类型转换：日期按 Y-m-d；数量是整数；单价、成本是小数；「待补录」标记是布尔值。 */
    protected function casts(): array
    {
        return [
            'order_date' => 'date:Y-m-d',
            'ship_date' => 'date:Y-m-d',
            'qty' => 'integer',
            'unit_cost' => 'float',
            'unit_price' => 'float',
            'price_missing' => 'boolean',
            'cost_missing' => 'boolean',
            'manual_updated_at' => 'datetime',
        ];
    }

    /**
     * 这一行的全部类别（空数组表示正常行）。
     *
     * @return array<int, string>
     */
    public function categoryList(): array
    {
        return $this->categories === '' ? [] : explode(',', $this->categories);
    }

    /**
     * 所属店铺。
     *
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * 这一行的客户资料（地址、城市、州、邮编、电话）。
     *
     * @return HasOne<ShipLineContact, $this>
     */
    public function contact(): HasOne
    {
        return $this->hasOne(ShipLineContact::class, 'line_id');
    }

    /**
     * 只取正常发货行（计入出库、动销、下单数的行）。用法：ShipLine::query()->effective()。
     *
     * @param  Builder<ShipLine>  $query
     */
    public function scopeEffective(Builder $query): void
    {
        $query->where('line_type', self::TYPE_NORMAL);
    }
}
