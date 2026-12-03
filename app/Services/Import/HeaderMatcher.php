<?php

namespace App\Services\Import;

use App\Support\Normalize;

/** 在工作表前几行里按别名找表头 */
final class HeaderMatcher
{
    /**
     * @param  array<int, array<int, mixed>>  $rows  行号 => 值
     * @param  array<string, array<int, string>>  $aliases  字段 => 表头写法（会按 Normalize::header 归一）
     * @param  array<int, string>  $required
     * @return array{0: int|null, 1: array<string, int>} [表头行号, 字段 => 列下标]
     */
    public static function find(array $rows, array $aliases, array $required): array
    {
        $normAliases = [];
        foreach ($aliases as $field => $names) {
            $normAliases[$field] = array_map(fn ($n) => Normalize::header($n), $names);
        }
        foreach ($rows as $rowNo => $values) {
            $cols = [];
            foreach ($values as $idx => $v) {
                $h = Normalize::header($v);
                if ($h === '') {
                    continue;
                }
                foreach ($normAliases as $field => $names) {
                    if (! isset($cols[$field]) && in_array($h, $names, true)) {
                        $cols[$field] = $idx;
                        break;
                    }
                }
            }
            if (count(array_intersect($required, array_keys($cols))) === count($required)) {
                return [$rowNo, $cols];
            }
        }

        return [null, []];
    }

    public static function colLetter(int $idx): string
    {
        $s = '';
        $idx++;
        while ($idx > 0) {
            $r = ($idx - 1) % 26;
            $s = chr(65 + $r).$s;
            $idx = intdiv($idx - 1, 26);
        }

        return $s;
    }
}
