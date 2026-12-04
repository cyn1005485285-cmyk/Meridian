<?php

namespace App\Support;

use DateTimeInterface;

/** 文本归一：用于匹配平台标签、客户名、表头等 */
final class Normalize
{
    /** 单元格值转成去首尾空格的字符串；整数型浮点数去掉 .0 */
    public static function text(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }
        if (is_float($value)) {
            if (is_finite($value) && floor($value) === $value && abs($value) < 1e15) {
                return (string) (int) $value;
            }

            return rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
        }

        return self::squish((string) $value);
    }

    /** 去首尾空白（含全角空格、不换行空格），中间连续空白合并成一个空格 */
    public static function squish(string $value): string
    {
        $value = preg_replace('/[\s\x{00A0}\x{3000}]+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    /** 平台标签、仓库写法、客户名的匹配键：去空白合并 + 小写 */
    public static function key(?string $value): string
    {
        return mb_strtolower(self::squish((string) $value));
    }

    /** 表头匹配键：去掉所有空白和常见标点、小写 */
    public static function header(mixed $value): string
    {
        $s = mb_strtolower(self::text($value));

        return preg_replace('/[\s\x{00A0}\x{3000}*：:（）()\/_\-]+/u', '', $s) ?? $s;
    }

    /** 单元格是不是空的（去掉空白后什么都没有）。 */
    public static function isBlank(mixed $value): bool
    {
        return self::text($value) === '';
    }

    /**
     * 数值解析。返回 [数值或 null, 是否为无法识别的非空值]。
     * 例如 "#N/A"、"abc" 返回 [null, true]；空白返回 [null, false]。
     *
     * @return array{0: float|int|null, 1: bool}
     */
    public static function number(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [null, false];
        }
        if (is_int($value) || is_float($value)) {
            return [$value, false];
        }
        $s = str_replace([',', '，', '$', '€', ' '], '', self::text($value));
        if ($s === '') {
            return [null, false];
        }
        if (is_numeric($s)) {
            return [str_contains($s, '.') || stripos($s, 'e') !== false ? (float) $s : (int) $s, false];
        }

        return [null, true];
    }
}
