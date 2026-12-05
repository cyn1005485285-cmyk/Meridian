<?php

namespace Tests\Support;

use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * 测试用工作簿：在测试里现场生成，内容全部是虚构的（不使用任何真实客户资料）。
 */
final class XlsxFixture
{
    /**
     * 按「工作表名 => 行」在临时目录生成一个 xlsx，包装成上传文件给接口测试用。
     *
     * 行里可以直接放 OpenSpout 的 Cell（如 new Cell\ErrorCell('#N/A') 模拟公式错误值）；$hidden 里的工作表设为隐藏。
     *
     * @param  array<string, array<int, array<int, mixed>>>  $sheets  工作表名 => 行（第一行是表头）
     * @param  array<int, string>  $hidden  要隐藏的工作表名
     */
    public static function upload(array $sheets, string $filename = 'fixture.xlsx', array $hidden = []): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'mx').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $first = true;
        foreach ($sheets as $name => $rows) {
            if (! $first) {
                $writer->addNewSheetAndMakeItCurrent();
            }
            $writer->getCurrentSheet()->setName($name)->setIsVisible(! in_array($name, $hidden, true));
            foreach ($rows as $row) {
                // 日期值写成带日期格式的单元格，和 Excel 里的日期单元格一样（读回来是日期对象）
                $writer->addRow(new Row(array_map(fn ($v) => $v instanceof Cell ? $v : ($v instanceof DateTimeInterface
                    ? Cell::fromValue($v, new Style(format: 'yyyy-mm-dd')) : Cell::fromValue($v)), array_values($row))));
            }
            $first = false;
        }
        $writer->close();

        return new UploadedFile($path, $filename, null, null, true);
    }

    /** 发货情况表表头（与真实模板一致，C 列表头为空） */
    public const SHIP_HEADER = ['序号', '海外仓', null, '发货日期', '平台', '订单日期', '订单号', '物流单号', '平台sku', '公司sku', '单量', '数量', 'cost', 'price', '客户名称', '地址', '地址2', '城市', '州', '邮编', '联系电话'];

    /**
     * 一行发货数据。
     *
     * @param  array<string, mixed>  $o
     * @return array<int, mixed>
     */
    public static function ship(array $o): array
    {
        $d = ['wh' => '一诺美西', 'mark' => null, 'ship_date' => null, 'label' => 'OS-MR', 'date' => '2026-11-30', 'order' => 'X1',
            'tracking' => '1ZTEST0001', 'psku' => 'P-1', 'sku' => 'SKU-A', 'k' => 1, 'qty' => 1, 'cost' => 10.5, 'price' => 20,
            'name' => '测试客户', 'addr' => '1 Test St', 'city' => 'Testville', 'state' => 'CA', 'zip' => '90000', 'phone' => '000-000'];
        $o += $d;

        // 订单日期：YYYY-MM-DD 写成日期单元格；其他文本（如 2026/12/1-replace、12/32）原样写成文本；null 是空格子
        $date = is_string($o['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $o['date']) ? new \DateTimeImmutable($o['date']) : $o['date'];

        return [1, $o['wh'], $o['mark'], $o['ship_date'], $o['label'], $date,
            $o['order'], $o['tracking'], $o['psku'], $o['sku'], $o['k'], $o['qty'], $o['cost'], $o['price'], $o['name'], $o['addr'], null,
            $o['city'], $o['state'], $o['zip'], $o['phone']];
    }
}
