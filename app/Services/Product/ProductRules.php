<?php

namespace App\Services\Product;

use App\Models\Product;
use App\Support\ExcelDate;
use App\Support\Normalize;

/**
 * 商品字段的格式和关系校验，商品清单页面的新增、编辑（ProductController）和商品清单导入（ProductImporter）共用，
 * 保证两边规则一致。口径见需求说明 v1.11 3.1「字段」、3.4「规则」、第四节模板。
 */
final class ProductRules
{
    /**
     * 字段清单，顺序就是导入模板的列顺序（需求说明第四节，共 24 列）。
     * 每项是 [模板列名, 类型, 参数]：text 参数是最多几个字；enum 参数是可选值；decimal 参数是最大值；int 参数是 [最小, 最大]；date 没有参数。
     *
     * @var array<string, array{0: string, 1: string, 2: mixed}>
     */
    public const FIELDS = [
        'sku' => ['公司SKU', 'text', 100],
        'main_sku' => ['所属主SKU', 'text', 100],
        'spu' => ['SPU', 'text', 100],
        'style' => ['款式', 'text', 100],
        'type' => ['类型', 'enum', Product::TYPES],
        'size_in' => ['尺寸(in)', 'decimal', 999999.99],
        'grade' => ['等级', 'enum', Product::GRADES],
        'status' => ['状态', 'enum', Product::STATUSES],
        'launch_date' => ['上架日期', 'date', null],
        'purchase_price' => ['最新采购价', 'decimal', 9999999999.99],
        'price_currency' => ['采购价币种', 'enum', Product::CURRENCIES],
        'factory' => ['最新工厂', 'text', 30],
        'has_light' => ['是否有灯', 'enum', Product::LIGHT_OPTIONS],
        'light_type' => ['光源类型', 'enum', Product::LIGHT_TYPES],
        'blade_material' => ['扇叶材质', 'enum', Product::BLADE_MATERIALS],
        'blade_count' => ['扇叶数量', 'int', [0, 999]],
        'box_length_cm' => ['外箱长(cm)', 'decimal', 999999.99],
        'box_width_cm' => ['外箱宽(cm)', 'decimal', 999999.99],
        'box_height_cm' => ['外箱高(cm)', 'decimal', 999999.99],
        'gross_weight_kg' => ['毛重(kg)', 'decimal', 999999.99],
        'net_weight_kg' => ['净重(kg)', 'decimal', 999999.99],
        'lead_days' => ['提前期(天)', 'int', [1, 3650]],
        'safety_days' => ['安全天数(天)', 'int', [0, 3650]],
        'remark' => ['备注', 'text', 500],
    ];

    /** 公司 SKU 和所属主 SKU 以外、可以编辑的资料字段（关系字段另外校验）。 */
    public const DATA_FIELDS = [
        'spu', 'style', 'type', 'size_in', 'grade', 'status', 'launch_date', 'purchase_price', 'price_currency', 'factory',
        'has_light', 'light_type', 'blade_material', 'blade_count', 'box_length_cm', 'box_width_cm', 'box_height_cm',
        'gross_weight_kg', 'net_weight_kg', 'lead_days', 'safety_days', 'remark',
    ];

    /** 字段的中文名（去掉单位括号），用在提示和「等级 B → A」这类更新说明里。 */
    public static function label(string $field): string
    {
        return preg_replace('/\(.*\)$/u', '', self::FIELDS[$field][0]) ?? $field;
    }

    /**
     * 解析一个字段的值（单元格或页面提交的值），返回 [归一后的值, 错误说明]。空值返回 [null, null]。
     * - 文本去首尾空格、合并连续空格，超长报错；
     * - 下拉项不区分大小写，存成标准写法（如 led → LED），不在可选值里报错；
     * - 数字不能是负数，保留 2 位小数（四舍五入），以字符串返回；整数不能有小数；
     * - 上架日期按 ExcelDate::parseLaunchDate（需求说明 3.4）；
     * - 3.1「来源」列里写明的原表写法照样认：尺寸「/」当空、等级「#N/A」当空、光源类型「/」当「无」。
     *
     * @return array{0: string|int|null, 1: string|null}
     */
    public static function parse(string $field, mixed $raw): array
    {
        [, $kind, $arg] = self::FIELDS[$field];
        $name = self::label($field);
        $text = Normalize::text($raw);
        if ($text === '' || ($field === 'size_in' && $text === '/') || ($field === 'grade' && strtoupper($text) === '#N/A')) {
            return [null, null];
        }
        if ($field === 'light_type' && $text === '/') {
            return ['无', null];
        }
        switch ($kind) {
            case 'text':
                return mb_strlen($text) > $arg ? [null, "{$name}超过 {$arg} 个字"] : [$text, null];
            case 'enum':
                foreach ($arg as $option) {
                    if (mb_strtolower($option) === mb_strtolower($text)) {
                        return [$option, null];
                    }
                }

                return [null, "{$name}只能填 ".implode('、', $arg)."：{$text}"];
            case 'decimal':
                [$n, $bad] = Normalize::number($raw);
                if ($bad || $n === null) {
                    return [null, "{$name}不是数字：{$text}"];
                }
                if ($n < 0) {
                    return [null, "{$name}不能是负数：{$text}"];
                }
                if ($n > $arg) {
                    return [null, "{$name}太大：{$text}"];
                }

                return [number_format(round((float) $n, 2), 2, '.', ''), null];
            case 'int':
                [$n, $bad] = Normalize::number($raw);
                [$min, $max] = $arg;
                if ($bad || $n === null || (float) $n !== floor((float) $n) || $n < $min || $n > $max) {
                    return [null, match ($field) {
                        'lead_days' => "提前期要填正整数：{$text}",
                        'safety_days' => "安全天数要填 0 或正整数：{$text}",
                        default => "{$name}要填 {$min}～{$max} 的整数：{$text}",
                    }];
                }

                return [(int) $n, null];
            default: // date：上架日期
                $date = ExcelDate::parseLaunchDate($raw);

                return $date ? [$date->format('Y-m-d'), null]
                    : [null, "上架日期写法不对：{$text}。可以写 2025-06-18、2025/6/18、2025.6.18、20250618，或用 Excel 日期"];
        }
    }

    /**
     * 组装分件写法的检查（v1.11）：序号从 1 开始、不大于总件数，总件数至少 2（如 -0OF2、-3OF2、-1OF1 不对）。没问题返回 null。
     * 同一个整套可以有总件数不同的两种包装（如 1OF3～3OF3 和 1OF2～2OF2，D-组装），所以不检查同一整套下总件数是否一致。
     *
     * @param  array{0: string, 1: int, 2: int}  $part  Product::parseSetPart 的结果
     */
    public static function setPartError(array $part): ?string
    {
        [, $idx, $total] = $part;
        if ($total < 2 || $idx < 1 || $idx > $total) {
            return '分件写法不对：序号要在 1 到总件数之间，总件数至少 2';
        }

        return null;
    }

    /**
     * 按商品的最终状态检查关系，返回 [关系字段, 出错的字段, 错误说明]（需求说明 v1.11 3.1「交互」、3.4「规则」）：
     * - 组装分件：写法要对；整套 SKU 要已建档（或在同一文件里）。所属主 SKU 由系统推出、不用填（填了也按推出的算）：
     *   整套是主 SKU 时就是整套本身，整套是其他用名（X-T）时取它的所属主 SKU（X）；组装所属整套仍记 X-T；
     * - 其他 SKU：所属主 SKU 不能是自己，要已建档（或在同一文件里），且本身是主 SKU（不能指向其他用名）；
     *   自己下面已经挂着其他用名的，不能再设所属主 SKU（否则变成两层）。只看其他用名、不看分件（v1.12 草稿，知识库 03 #61）：
     *   整套下面挂着分件时也能设所属主 SKU，分件的所属主 SKU 跟着整套变（Product::syncPartsMain）。
     *
     * @param  string|null  $main  要设的所属主 SKU（空表示自己是主 SKU）
     * @param  callable(string): (array{sku: string, main_sku: string|null}|null)  $find  按 SKU 查最终状态（不区分大小写），查不到返回 null
     * @param  callable(string): bool  $hasChildren  这个 SKU 下面是否挂着其他用名（分件不算）
     * @return array{0: array{main_sku: string|null, set_sku: string|null, set_index: int|null, set_total: int|null}, 1: string|null, 2: string|null}
     */
    public static function relations(string $sku, ?string $main, callable $find, callable $hasChildren): array
    {
        $none = ['main_sku' => null, 'set_sku' => null, 'set_index' => null, 'set_total' => null];
        $part = Product::parseSetPart($sku);
        if ($part) {
            if ($err = self::setPartError($part)) {
                return [$none, 'sku', $err];
            }
            $set = $find($part[0]);
            if (! $set) {
                return [$none, 'sku', "组装分件的整套 SKU「{$part[0]}」未建档"];
            }

            return [['main_sku' => self::partMain($set), 'set_sku' => $set['sku'], 'set_index' => $part[1], 'set_total' => $part[2]], null, null];
        }
        if ($main === null) {
            return [$none, null, null];
        }
        if (mb_strtoupper($main) === mb_strtoupper($sku)) {
            return [$none, 'main_sku', '所属主 SKU 不能是自己；自己是主 SKU 时留空'];
        }
        $target = $find($main);
        if (! $target) {
            return [$none, 'main_sku', "所属主 SKU「{$main}」未建档"];
        }
        if ($target['main_sku'] !== null) {
            return [$none, 'main_sku', "「{$target['sku']}」本身是其他用名（所属主 SKU 是 {$target['main_sku']}），所属主 SKU 只能指向主 SKU"];
        }
        if ($hasChildren($sku)) {
            return [$none, 'main_sku', "「{$sku}」下面还挂着其他用名，不能再设所属主 SKU"];
        }

        return [['main_sku' => $target['sku'], 'set_sku' => null, 'set_index' => null, 'set_total' => null], null, null];
    }

    /**
     * 分件的所属主 SKU（v1.11）：整套是主 SKU 时就是整套本身，整套是其他用名时取它的所属主 SKU。
     *
     * @param  array{sku: string, main_sku: string|null}  $set  整套 SKU 的最终状态
     */
    public static function partMain(array $set): string
    {
        return $set['main_sku'] ?? $set['sku'];
    }

    /**
     * 两个值是否相同（按字段类型比较：数字按 2 位小数，日期按 YYYY-MM-DD，其余按文本）。
     */
    public static function same(string $field, mixed $a, mixed $b): bool
    {
        return self::canonical($field, $a) === self::canonical($field, $b);
    }

    /**
     * 显示用的值，写进更新说明和操作日志：空写「空」；采购价保留 2 位小数；其他数字去掉末尾的 0（52.00 → 52）。
     */
    public static function display(string $field, mixed $value): string
    {
        $c = self::canonical($field, $value);
        if ($c === null) {
            return '空';
        }
        if (self::FIELDS[$field][1] === 'decimal' && $field !== 'purchase_price') {
            return rtrim(rtrim($c, '0'), '.');
        }

        return $c;
    }

    /**
     * 「等级 B → A；最新采购价 空 → 228.00」这样的更新说明。
     *
     * @param  array<string, mixed>  $before  字段 => 原值
     * @param  array<string, mixed>  $after  字段 => 新值（只含有变化的字段）
     */
    public static function describeChanges(array $before, array $after): string
    {
        $parts = [];
        foreach ($after as $f => $v) {
            $parts[] = self::label($f).' '.self::display($f, $before[$f] ?? null).' → '.self::display($f, $v);
        }

        return implode('；', $parts);
    }

    /** 比较用的标准写法：空 → null；数字 → 2 位小数；日期 → YYYY-MM-DD；其余 → 文本。 */
    private static function canonical(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $kind = self::FIELDS[$field][1] ?? 'text';
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return match ($kind) {
            'decimal' => number_format((float) $value, 2, '.', ''),
            'int' => (string) (int) $value,
            default => (string) $value,
        };
    }
}
