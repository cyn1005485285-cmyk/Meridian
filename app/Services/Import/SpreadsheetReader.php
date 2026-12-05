<?php

namespace App\Services\Import;

use DateTimeInterface;
use Generator;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;

/**
 * 流式读取 .xlsx：只读值，公式取 Excel 保存时的计算结果，空行跳过。
 * 行号与 Excel 一致（从 1 开始），列下标从 0 开始（A=0）。
 */
class SpreadsheetReader
{
    public const MAX_ROWS = 500_000;

    /** 打开前先看文件头：旧版 .xls 提示另存为 .xlsx；不是 xlsx（zip）格式的直接报错。 */
    public function __construct(private readonly string $path)
    {
        $head = (string) @file_get_contents($path, false, null, 0, 8);
        if (str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            throw new ImportProblem('这是旧版 .xls 文件，请在 Excel 或 WPS 里另存为 .xlsx 后再上传');
        }
        if (! str_starts_with($head, "PK\x03\x04")) {
            throw new ImportProblem('文件不是有效的 .xlsx 工作簿');
        }
    }

    /**
     * 逐行读取。$sheets 为 null 时读全部工作表；$maxRowsPerSheet 用于只看表头。
     *
     * @param  array<int, string>|null  $sheets
     * @return Generator<int, array{sheet: string, visible: bool, row: int, values: array<int, mixed>}>
     */
    public function rows(?array $sheets = null, ?int $maxRowsPerSheet = null): Generator
    {
        $reader = new Reader(new Options);
        try {
            $reader->open($this->path);
        } catch (\Throwable $e) {
            throw new ImportProblem('工作簿无法打开：'.$e->getMessage());
        }
        $total = 0;
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $name = $sheet->getName();
                if ($sheets !== null && ! in_array($name, $sheets, true)) {
                    continue;
                }
                $count = 0;
                foreach ($sheet->getRowIterator() as $rowNo => $row) {
                    $values = [];
                    foreach ($row->cells as $col => $cell) {
                        $values[$col] = self::cellValue($cell);
                    }
                    if (! array_filter($values, fn ($v) => $v !== null && $v !== '')) {
                        continue;
                    }
                    $max = max(array_keys($values));
                    $filled = [];
                    for ($i = 0; $i <= $max; $i++) {
                        $filled[$i] = $values[$i] ?? null;
                    }
                    yield ['sheet' => $name, 'visible' => $sheet->isVisible(), 'row' => (int) $rowNo, 'values' => $filled];
                    $count++;
                    if (++$total > self::MAX_ROWS) {
                        throw new ImportProblem('文件超过 '.number_format(self::MAX_ROWS).' 行，请拆分后再上传');
                    }
                    if ($maxRowsPerSheet !== null && $count >= $maxRowsPerSheet) {
                        break;
                    }
                }
            }
        } finally {
            $reader->close();
        }
    }

    /**
     * 列出全部工作表的名称和是否可见（隐藏的工作表默认不导入）。
     *
     * @return array<int, array{name: string, visible: bool}>
     */
    public function sheetList(): array
    {
        $reader = new Reader(new Options);
        $reader->open($this->path);
        $out = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            $out[] = ['name' => $sheet->getName(), 'visible' => $sheet->isVisible()];
        }
        $reader->close();

        return $out;
    }

    /**
     * 每个工作表的前 N 行，用于找表头。
     *
     * @return array<string, array{visible: bool, rows: array<int, array<int, mixed>>}>
     */
    public function heads(int $n = 10): array
    {
        $out = [];
        foreach ($this->rows(null, $n) as $r) {
            $out[$r['sheet']] ??= ['visible' => $r['visible'], 'rows' => []];
            $out[$r['sheet']]['rows'][$r['row']] = $r['values'];
        }

        return $out;
    }

    /**
     * 取单元格的值：公式取 Excel 保存时算好的结果，空单元格和空字符串返回 null，日期单元格返回日期对象；时长等其他类型不认，返回 null。
     * 日期格式的单元格里存的数字超出日期范围时（如在 yyyy-mm-dd 格式的格子里手打 20250618，Excel 显示 ####），
     * OpenSpout 转不成日期、给的是错误单元格，这时按原来的数字返回，由各导入自己判断（商品上架日期按 8 位年月日认，需求说明 3.4）。
     * #N/A 这类真正的错误值仍返回 null。
     */
    private static function cellValue(Cell $cell): mixed
    {
        if ($cell instanceof Cell\ErrorCell) {
            $raw = $cell->getRawValue();

            return is_numeric($raw) ? $raw + 0 : null;
        }
        if ($cell instanceof Cell\FormulaCell) {
            $v = $cell->getComputedValue();
        } elseif ($cell instanceof Cell\EmptyCell) {
            return null;
        } else {
            $v = $cell->getValue();
        }
        if ($v instanceof \DateInterval) {
            return null;
        }
        if (is_string($v)) {
            return $v === '' ? null : $v;
        }

        return $v instanceof DateTimeInterface || is_scalar($v) ? $v : null;
    }
}
