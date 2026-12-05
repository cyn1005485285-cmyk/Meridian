<?php

namespace App\Services\Import;

use DateTimeInterface;
use Generator;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;

/**
 * 流式读取 .xlsx：只读值，公式取 Excel 保存时的计算结果，空行跳过。
 * 行号与 Excel 一致（从 1 开始，中间有空行也不错位），列下标从 0 开始（A=0）。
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
     * 逐行读取。$sheets 为 null 时读全部工作表；$maxRowsPerSheet 用于只看表头；
     * $keepErrors 为 true 时 #N/A 这类错误值读成 CellError（库存表用），否则读成空。
     *
     * @param  array<int, string>|null  $sheets
     * @return Generator<int, array{sheet: string, visible: bool, row: int, values: array<int, mixed>}>
     */
    public function rows(?array $sheets = null, ?int $maxRowsPerSheet = null, bool $keepErrors = false): Generator
    {
        // 保留空行：OpenSpout 不保留空行时，行迭代器的 key 是「读到的第几个非空行」，表里有空行时行号会和 Excel 对不上
        // （测试 9f319e1 问题 1）；保留空行时 key 是 Excel 行号，空行在下面「全空就跳过」去掉
        $reader = new Reader(new Options(SHOULD_PRESERVE_EMPTY_ROWS: true));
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
                // 带公式、算出来是错误值的格子 OpenSpout 读成「没有结果」（和空格一样），丢了错误值；
                // 要错误值时先从这页的 XML 里把 t="e" 的格子找出来（测试 f8cb879 严重问题）
                $errors = $keepErrors ? $this->errorCells($name) : [];
                foreach ($sheet->getRowIterator() as $rowNo => $row) {
                    $values = [];
                    foreach ($row->cells as $col => $cell) {
                        $values[$col] = isset($errors[$rowNo][$col]) ? new CellError($errors[$rowNo][$col]) : self::cellValue($cell, $keepErrors);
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
     * 估算几个工作表一共有多少行（显示后台处理进度用）：读每个工作表 XML 开头的 dimension（如 A1:U1139 → 1139 行），
     * 不用把整页读一遍。有一页估不出来（没写 dimension）就返回 null。
     *
     * @param  array<int, string>  $names
     */
    public function estimateRows(array $names): ?int
    {
        $zip = new \ZipArchive;
        if ($zip->open($this->path) !== true) {
            return null;
        }
        try {
            $files = self::sheetFiles($zip);
            if ($files === null) {
                return null;
            }
            $total = 0;
            foreach ($names as $name) {
                $file = $files[$name] ?? null;
                $stream = $file ? $zip->getStream($file) : false;
                if (! $stream) {
                    return null;
                }
                $head = (string) fread($stream, 4096);
                fclose($stream);
                if (! preg_match('/<dimension ref="[A-Z]+\d+(?::[A-Z]+(\d+))?"/', $head, $d)) {
                    return null;
                }
                $total += (int) ($d[1] ?? 1);
            }

            return $total;
        } finally {
            $zip->close();
        }
    }

    /**
     * 工作簿里工作表名称 => 工作表 XML 在压缩包里的路径（读 workbook.xml 和它的关系文件）；读不出来返回 null。
     *
     * @return array<string, string|null>|null
     */
    private static function sheetFiles(\ZipArchive $zip): ?array
    {
        $wb = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if (! is_string($wb) || ! is_string($rels)) {
            return null;
        }
        // 关系 ID → 工作表文件路径
        $targets = [];
        preg_match_all('/<Relationship\b[^>]*>/', $rels, $rm);
        foreach ($rm[0] as $tag) {
            if (preg_match('/\bId="([^"]+)"/', $tag, $id) && preg_match('/\bTarget="([^"]+)"/', $tag, $tg)) {
                $t = $tg[1];
                $targets[$id[1]] = str_starts_with($t, '/') ? ltrim($t, '/') : 'xl/'.$t;
            }
        }
        // 工作表名称 → 文件路径
        $files = [];
        preg_match_all('/<sheet\b[^>]*>/', $wb, $sm);
        foreach ($sm[0] as $tag) {
            if (preg_match('/\bname="([^"]*)"/', $tag, $nm) && preg_match('/\br:id="([^"]+)"/', $tag, $rid)) {
                $files[html_entity_decode($nm[1], ENT_QUOTES | ENT_XML1)] = $targets[$rid[1]] ?? null;
            }
        }

        return $files;
    }

    /**
     * 一个工作表里所有错误值格子（XML 里 t="e"，含带公式的）：[Excel 行号][列下标（A=0）] => 错误值原文（如 #N/A）。
     * OpenSpout 对「带公式、算出来是错误值」的格子只给「没有结果」，读库存表时要靠这里把错误值补回来（D-库存校验：
     * 公式出错不能悄悄当 0）。用 XMLReader 流式扫一遍这页的 XML；格子没写 r 属性时按顺序推算行号、列号。
     *
     * @return array<int, array<int, string>>
     */
    private function errorCells(string $sheetName): array
    {
        $zip = new \ZipArchive;
        if ($zip->open($this->path) !== true) {
            return [];
        }
        $file = (self::sheetFiles($zip) ?? [])[$sheetName] ?? null;
        // 路径里有「#」时 zip:// 认不出，改成把这页 XML 读进内存再扫（库存表的主表一般不大）
        $inline = $file !== null && str_contains($this->path, '#') ? $zip->getFromName($file) : null;
        $zip->close();
        if ($file === null) {
            return [];
        }
        $xml = new \XMLReader;
        $ok = is_string($inline) ? $xml->XML($inline, null, LIBXML_NONET | LIBXML_COMPACT)
            : $xml->open('zip://'.$this->path.'#'.$file, null, LIBXML_NONET | LIBXML_COMPACT);
        if (! $ok) {
            return [];
        }
        $out = [];
        $row = 0;
        $col = -1;
        try {
            while (@$xml->read()) {
                if ($xml->nodeType !== \XMLReader::ELEMENT) {
                    continue;
                }
                if ($xml->localName === 'row') {
                    $r = $xml->getAttribute('r');
                    $row = $r !== null ? (int) $r : $row + 1;
                    $col = -1;
                } elseif ($xml->localName === 'c') {
                    $ref = $xml->getAttribute('r');
                    $col = $ref !== null && preg_match('/^([A-Z]+)/', $ref, $m) ? self::colIndex($m[1]) : $col + 1;
                    if ($xml->getAttribute('t') !== 'e' || $xml->isEmptyElement) {
                        continue;
                    }
                    // 往下读到这个格子的 <v>（中间可能有 <f>）
                    $depth = $xml->depth;
                    while (@$xml->read() && $xml->depth > $depth) {
                        if ($xml->nodeType === \XMLReader::ELEMENT && $xml->localName === 'v') {
                            $v = trim($xml->readString());
                            if ($v !== '') {
                                $out[$row][$col] = $v;
                            }
                            break;
                        }
                    }
                }
            }
        } finally {
            $xml->close();
        }

        return $out;
    }

    /** 列字母转列下标（A=0、Z=25、AA=26）。 */
    private static function colIndex(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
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
     * #N/A 这类真正的错误值返回 null；$keepErrors 为 true 时返回 CellError（库存表要把它判失败，不能当 0）。
     */
    private static function cellValue(Cell $cell, bool $keepErrors = false): mixed
    {
        if ($cell instanceof Cell\ErrorCell) {
            $raw = $cell->getRawValue();
            if (is_numeric($raw)) {
                return $raw + 0;
            }

            return $keepErrors ? new CellError((string) $raw) : null;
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
