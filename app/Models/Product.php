<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 商品（表 products）：公司 SKU 档案，需求说明 v1.11 3.1。发货表、库存表里的公司 SKU 要先在这里建档（K-未建档）。
 * - 其他用名（如 30010-AB-T）是独立的 SKU，main_sku 记所属主 SKU；main_sku 为空表示自己是主 SKU（D-独立SKU、D-对照表）。
 * - 组装分件按「整套SKU-序号OF总件数」自动识别，set_sku / set_index / set_total 由系统填（D-组装）。
 * - 提前期、安全天数为空时，补货计算用系统参数里的默认值（K-公式）。
 * - 商品不提供删除，停用就把状态改成「淘汰」或「不再合作」。
 *
 * @property int $id
 * @property string $sku
 * @property string|null $main_sku
 * @property string|null $set_sku
 * @property int|null $set_index
 * @property int|null $set_total
 * @property string|null $spu
 * @property string|null $style
 * @property string|null $size_in
 * @property string|null $grade
 * @property string $status
 * @property Carbon|null $launch_date
 * @property string|null $purchase_price
 * @property string|null $price_currency
 * @property string|null $factory
 * @property string|null $type
 * @property string|null $has_light
 * @property string|null $light_type
 * @property string|null $blade_material
 * @property int|null $blade_count
 * @property string|null $box_length_cm
 * @property string|null $box_width_cm
 * @property string|null $box_height_cm
 * @property string|null $gross_weight_kg
 * @property string|null $net_weight_kg
 * @property int|null $lead_days
 * @property int|null $safety_days
 * @property string|null $remark
 * @property string|null $image_path
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Product extends Model
{
    /** 状态（D-状态）：商品信息大全「备注」为空的算在售。 */
    public const STATUSES = ['在售', '不再合作', '淘汰'];

    /** 类型（3.1，以后可在系统参数里增加）。 */
    public const TYPES = ['吊扇', '笼子扇', '吸顶直叶扇', '灯', '抽油烟机', '镜子', '换气扇', '隐形扇'];

    /** 等级。 */
    public const GRADES = ['A', 'B', 'C', 'D', 'E', 'F', 'N', '未上架'];

    /** 采购价币种（D-币种）。 */
    public const CURRENCIES = ['CNY', 'USD'];

    /** 是否有灯。 */
    public const LIGHT_OPTIONS = ['有灯', '无灯'];

    /** 光源类型。 */
    public const LIGHT_TYPES = ['LED', '传统光源', '无'];

    /** 扇叶材质。 */
    public const BLADE_MATERIALS = ['ABS', '夹板', '铝叶', 'MDF', '实木', '无'];

    /** 组装分件的写法：整套SKU-序号OF总件数，不区分大小写（D-组装）。 */
    public const SET_PART_PATTERN = '/^(.+)-(\d+)OF(\d+)$/i';

    /** 最新采购价、币种：要 products.purchase_price 才能看和改（D-采购价权限）。 */
    public const PRICE_FIELDS = ['purchase_price', 'price_currency'];

    protected $fillable = [
        'sku', 'main_sku', 'set_sku', 'set_index', 'set_total', 'spu', 'style', 'size_in', 'grade', 'status', 'launch_date',
        'purchase_price', 'price_currency', 'factory', 'type', 'has_light', 'light_type', 'blade_material', 'blade_count',
        'box_length_cm', 'box_width_cm', 'box_height_cm', 'gross_weight_kg', 'net_weight_kg', 'lead_days', 'safety_days',
        'remark', 'image_path', 'created_by', 'updated_by',
    ];

    /** 字段类型转换：上架日期是日期；数字列保留 2 位小数（以字符串返回，避免浮点误差）；整数列转整数。 */
    protected function casts(): array
    {
        return [
            'launch_date' => 'date:Y-m-d',
            'size_in' => 'decimal:2', 'purchase_price' => 'decimal:2',
            'box_length_cm' => 'decimal:2', 'box_width_cm' => 'decimal:2', 'box_height_cm' => 'decimal:2',
            'gross_weight_kg' => 'decimal:2', 'net_weight_kg' => 'decimal:2',
            'set_index' => 'integer', 'set_total' => 'integer', 'blade_count' => 'integer',
            'lead_days' => 'integer', 'safety_days' => 'integer',
        ];
    }

    /**
     * 按 SKU 写法识别组装分件：42005-BK-1OF2 → ['42005-BK', 1, 2]；不是分件写法返回 null。
     * 只看写法，不判断序号是否合理（序号、总件数的检查在 ProductRules::setPartError）。
     *
     * @return array{0: string, 1: int, 2: int}|null [整套 SKU, 分件序号, 分件总数]
     */
    public static function parseSetPart(string $sku): ?array
    {
        if (! preg_match(self::SET_PART_PATTERN, $sku, $m)) {
            return null;
        }

        return [$m[1], (int) $m[2], (int) $m[3]];
    }

    /**
     * 整套 SKU 的所属主 SKU 变了以后，让它的分件跟着走（v1.11：分件的所属主 SKU 由系统推出，
     * 整套是主 SKU 时是整套本身，整套是其他用名时取整套的所属主 SKU）。返回改了几个分件。
     */
    public static function syncPartsMain(string $setSku, ?string $setMain, ?int $userId): int
    {
        $target = $setMain ?? $setSku;

        return self::query()->where('set_sku', $setSku)->where('main_sku', '!=', $target)
            ->update(['main_sku' => $target, 'updated_by' => $userId, 'updated_at' => now()]);
    }

    /** 是不是组装分件（建档时已按写法识别并记下整套 SKU）。 */
    public function isSetPart(): bool
    {
        return $this->set_sku !== null;
    }

    /**
     * 创建人。
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * 最后修改人。
     *
     * @return BelongsTo<User, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
