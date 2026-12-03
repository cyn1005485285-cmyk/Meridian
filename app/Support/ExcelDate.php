<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/** 解析 Excel 里的日期：日期单元格、序列号、「2026/12/1-replace」这类文本 */
final class ExcelDate
{
    /**
     * @return array{0: CarbonImmutable|null, 1: string} [日期, 日期后面的附注]
     */
    public static function parse(mixed $value, bool $date1904 = false): array
    {
        if ($value === null || $value === '') {
            return [null, ''];
        }
        if ($value instanceof DateTimeInterface) {
            return [CarbonImmutable::instance($value)->startOfDay(), ''];
        }
        if (is_int($value) || is_float($value)) {
            if ($value > 20000 && $value < 80000) {
                $base = $date1904 ? CarbonImmutable::create(1904, 1, 1) : CarbonImmutable::create(1899, 12, 30);

                return [$base->addDays((int) floor($value))->startOfDay(), ''];
            }

            return [null, ''];
        }
        $text = Normalize::squish((string) $value);
        if (preg_match('/^(\d{4})\s*[\/\-.年]\s*(\d{1,2})\s*[\/\-.月]\s*(\d{1,2})\s*日?(.*)$/u', $text, $m)) {
            if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return [null, ''];
            }
            $note = trim(ltrim(trim($m[4]), '-_ '));

            return [CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3]), $note];
        }

        return [null, ''];
    }

    /**
     * 从文件名猜库存日期，如「12.1可用库存.xlsx」→ 今年 12 月 1 日（若比今天晚则取去年）。
     */
    public static function guessFromFilename(string $filename, ?CarbonImmutable $today = null): ?CarbonImmutable
    {
        $today ??= CarbonImmutable::today();
        if (preg_match('/(20\d{2})[.\-_年](\d{1,2})[.\-_月](\d{1,2})/u', $filename, $m)
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3]);
        }
        if (preg_match('/(?<!\d)(\d{1,2})[.\-_月](\d{1,2})(?!\d)/u', $filename, $m)
            && checkdate((int) $m[1], (int) $m[2], $today->year)) {
            $d = CarbonImmutable::create($today->year, (int) $m[1], (int) $m[2]);

            return $d->greaterThan($today) ? $d->subYear() : $d;
        }

        return null;
    }
}
