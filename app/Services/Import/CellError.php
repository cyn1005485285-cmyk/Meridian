<?php

namespace App\Services\Import;

/**
 * Excel 里的错误值单元格（#N/A、#REF!、#VALUE! 这类公式出错）。
 * 只有读库存表时让 SpreadsheetReader 原样交出来（D-库存校验：仓库格非数字判失败，公式出错不能悄悄当 0）；
 * 其他导入仍把错误值读成空（如发货表单价 #N/A 按待补录）。
 */
final class CellError implements \Stringable
{
    /** @param  string  $raw  错误值原文，如「#N/A」 */
    public function __construct(public readonly string $raw) {}

    /** 显示、写失败原因时用错误值原文。 */
    public function __toString(): string
    {
        return $this->raw;
    }
}
