<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/** 解析 Excel 里的日期：日期单元格、序列号、「2026/12/1-replace」这类文本 */
final class ExcelDate
{
    /**
     * 解析一个日期单元格，返回 [日期, 日期后面的附注]：
     * - 日期单元格直接取日期；
     * - 数字在 20000～80000 之间按 Excel 日期序号算（约 1954～2119 年），其他数字认不出；
     * - 文本认「年 分隔 月 分隔 日」，分隔可以是 / - . 或 年月日，后面多出的文字作为附注（如「2026/12/1-replace」的附注是 replace）；
     * - 不是真实日期（如 2/30）或认不出时返回 [null, '']。
     * 注意：商品「上架日期」的写法另有规定（需求说明 v1.12 3.4），用 parseLaunchDate。
     *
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
     * 解析商品「上架日期」（需求说明 v1.12 3.4、D-上架日期），认不出返回 null：
     * - Excel 日期单元格直接取日期；
     * - 文本 2025-06-18、2025/6/18、2025.6.18（补不补零都认）和 8 位数字 20250618；
     * - 单元格里是 8 位整数（如手打 20250618 被 Excel 存成数字）时按年月日认，不当成 Excel 日期序号；其他数字认不出；
     * - 「2025年6月18日」「6/18/2025」这类写法和不存在的日期（如 2025/2/30）认不出。
     */
    public static function parseLaunchDate(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->startOfDay();
        }
        if (is_int($value) || (is_float($value) && floor($value) === $value)) {
            $value = (string) (int) $value;
            if (strlen($value) !== 8) {
                return null;
            }
        }
        if (! is_string($value)) {
            return null;
        }
        $text = Normalize::squish($value);
        if (! preg_match('/^(\d{4})[\/\-.](\d{1,2})[\/\-.](\d{1,2})$/', $text, $m)
            && ! preg_match('/^(\d{4})(\d{2})(\d{2})$/', $text, $m)) {
            return null;
        }
        if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3]);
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
