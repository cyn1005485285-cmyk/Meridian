<?php

namespace App\Services\Product;

use App\Models\Product;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Validation\Rules\ListValidationRule;
use OpenSpout\Writer\XLSX\Writer;
use ZipArchive;

/**
 * 生成「商品清单导入模板.xlsx」（需求说明 v1.12 第四节；内容和产品提供的模板文件一致）。
 * xlsx 文件不能进 Git，所以由程序生成：
 * - 「商品清单」页：24 列表头 + 3 行灰色斜体示例（导入前删除）；公司SKU、所属主SKU 两列是文本格式（保留前导零）；下拉列带数据验证。
 * - 「填写说明」页：逐列说明和导入规则。
 */
final class ProductTemplate
{
    /** 带格式（文本格式、下拉）的行数：第 2～2001 行，和产品的模板一致。 */
    private const ROWS = 2001;

    /**
     * 示例行（第 2～4 行，灰色斜体），按模板列顺序：主 SKU、其他用名、组装分件各一行。
     * 和产品的模板文件一致（需求说明 v1.12 第四节）；采购价、包装尺寸、重量、等级、上架日期都是编的（产品 12-05 确认，知识库 03 #59）。
     *
     * @var array<int, array<int, string|int|float|null>>
     */
    private const EXAMPLES = [
        ['30010-AB', null, '30010系列', '30010', '吊扇', 52, 'D', '在售', '2024-06-12', 107.14, 'USD', 'A29', '有灯', 'LED', '夹板', 5, 64, 29.5, 19, 6.12, 5.44, null, null, null],
        ['30010-AB-T', '30010-AB', '30010系列', '30010', '吊扇', 52, 'D', '在售', '2025-02-20', null, null, 'A37', '有灯', 'LED', '夹板', 5, null, null, null, null, null, null, null, '示例：其他用名，由另一工厂供货'],
        ['42005-BK-1OF2', null, '42005系列', '42005', '吊扇', 100, 'D', '在售', null, null, null, 'A42', '无灯', '无', '铝叶', 8, 126.5, 37, 20.5, 18, 15.9, null, null, '示例：组装分件，整套 SKU 42005-BK 须先建档'],
    ];

    /**
     * 「填写说明」页每一列的说明：[列名, 必填, 说明]。
     *
     * @var array<int, array{0: string, 1: string|null, 2: string}>
     */
    private const GUIDE = [
        ['公司SKU', '必填', '文本，唯一，保留前导零。组装分件写成「整套SKU-序号OF总件数」，如 42005-BK-1OF2，系统自动识别'],
        ['所属主SKU', null, '为空表示自己就是主 SKU；填了必须是已建档的主 SKU，或本文件里的主 SKU 行'],
        ['SPU', null, '系列，如 23012系列'],
        ['款式', null, '文本'],
        ['类型', null, '吊扇、笼子扇、吸顶直叶扇、灯、抽油烟机、镜子、换气扇、隐形扇'],
        ['尺寸(in)', null, '数字'],
        ['等级', null, 'A、B、C、D、E、F、N、未上架'],
        ['状态', null, '在售、不再合作、淘汰；新商品为空按在售'],
        ['上架日期', null, '日期，如 2025-06-18；也认 2025/6/18、2025.6.18、20250618 和 Excel 日期；可以填未来日期（计划上架）。在售商品判断无动销用，不填就不判断。旧模板没有这一列也能导入'],
        ['最新采购价', null, '数字，2 位小数；没有「查看采购价」权限的人导入时此列忽略'],
        ['采购价币种', null, 'CNY、USD；有采购价但币种为空时可以导入，采购价显示缺项'],
        ['最新工厂', null, '供应商编号，如 A29'],
        ['是否有灯', null, '有灯、无灯'],
        ['光源类型', null, 'LED、传统光源、无'],
        ['扇叶材质', null, 'ABS、夹板、铝叶、MDF、实木、无'],
        ['扇叶数量', null, '整数'],
        ['外箱长(cm)', null, '数字'],
        ['外箱宽(cm)', null, '数字'],
        ['外箱高(cm)', null, '数字'],
        ['毛重(kg)', null, '数字'],
        ['净重(kg)', null, '数字'],
        ['提前期(天)', null, '正整数，为空用系统默认值 35'],
        ['安全天数(天)', null, '0 或正整数，为空用系统默认值 14'],
        ['备注', null, '文本'],
    ];

    /** 「填写说明」页末尾的导入规则。 */
    private const RULES = [
        '1. 按公司SKU匹配：库里没有就新增，库里有就更新。',
        '2. 更新时，模板里留空的列保留原值；要清空某个字段，请到商品清单页面上编辑。',
        '3. 同一文件里同一个公司SKU出现两次，两行都失败。',
        '4. 第 2–4 行是示例（灰色斜体），导入前请删除。',
        '5. 图片不在模板里，到商品清单页面上传。',
        '6. CBM、英寸、磅由系统计算，模板里没有这几列。',
    ];

    /** 下拉列：字段 => 可选值（列位置按 ProductRules::FIELDS 的顺序算）。 */
    private const LISTS = [
        'type' => Product::TYPES, 'grade' => Product::GRADES, 'status' => Product::STATUSES, 'price_currency' => Product::CURRENCIES,
        'has_light' => Product::LIGHT_OPTIONS, 'light_type' => Product::LIGHT_TYPES, 'blade_material' => Product::BLADE_MATERIALS,
    ];

    /** 模板的表头（24 列）。 */
    public static function headers(): array
    {
        return array_values(array_map(fn ($f) => $f[0], ProductRules::FIELDS));
    }

    /** 把模板写到指定的本地文件（要写完再改文件里的列格式，所以不能直接写到 php://output）。 */
    public static function write(string $path): void
    {
        $fields = array_keys(ProductRules::FIELDS);
        $options = new Options;
        foreach (self::LISTS as $field => $values) {
            $col = (int) array_search($field, $fields, true);
            $options->addValidation($col, 2, $col, self::ROWS, new ListValidationRule($values));
        }
        // 列宽的列号从 1 开始：公司SKU、所属主SKU 宽一些
        $options->setColumnWidth(16, 1, 2);
        $options->setColumnWidthForRange(12, 3, count($fields));

        $writer = new Writer($options);
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName('商品清单');

        $bold = new Style(fontBold: true);
        $example = new Style(fontItalic: true, fontColor: '808080');
        $exampleText = new Style(fontItalic: true, fontColor: '808080', format: '@');
        $writer->addRow(self::row(self::headers(), $bold));
        foreach (self::EXAMPLES as $values) {
            $cells = [];
            foreach ($values as $i => $v) {
                $cells[] = Cell::fromValue($v, $i < 2 ? $exampleText : $example);
            }
            $writer->addRow(new Row($cells));
        }

        $guide = $writer->addNewSheetAndMakeItCurrent();
        $guide->setName('填写说明');
        $guide->setColumnWidth(16, 1);
        $guide->setColumnWidth(8, 2);
        $guide->setColumnWidth(90, 3);
        $writer->addRow(self::row(['列名', '必填', '说明'], $bold));
        foreach (self::GUIDE as $line) {
            $writer->addRow(Row::fromValues($line));
        }
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(self::row(['导入规则'], $bold));
        foreach (self::RULES as $line) {
            $writer->addRow(Row::fromValues([$line]));
        }
        $writer->close();
        self::textColumns($path);
    }

    /**
     * 把「商品清单」页的公司SKU、所属主SKU 两列整列设成文本格式，手打 00123 不会丢掉前导零。
     * OpenSpout 不写空行、也不能设整列格式，所以写完后直接改文件：加一个文本格式（numFmtId 49 即「@」），挂到 A、B 两列的列设置上。
     */
    private static function textColumns(string $path): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return;
        }
        $styles = (string) $zip->getFromName('xl/styles.xml');
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        if (preg_match('/<cellXfs count="(\d+)">/', $styles, $m)) {
            $idx = (int) $m[1];
            $styles = (string) preg_replace('/<cellXfs count="\d+">(.*?)<\/cellXfs>/s',
                '<cellXfs count="'.($idx + 1).'">$1<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>', $styles, 1);
            $sheet = (string) preg_replace('/<col min="1" max="2" ([^>]*?)\/>/', '<col min="1" max="2" $1 style="'.$idx.'"/>', $sheet, 1);
            $zip->addFromString('xl/styles.xml', $styles);
            $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        }
        $zip->close();
    }

    /**
     * 一行里每个单元格都用同一个样式（OpenSpout 5 只能给单元格设样式）。
     *
     * @param  array<int, string|int|float|null>  $values
     */
    private static function row(array $values, Style $style): Row
    {
        return new Row(array_map(fn ($v) => Cell::fromValue($v, $style), $values));
    }
}
