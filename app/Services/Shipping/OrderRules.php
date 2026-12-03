<?php

namespace App\Services\Shipping;

use App\Models\Store;
use App\Support\Normalize;

/**
 * 计单与行唯一键规则（2026-12-03 与业务确认）：
 *
 * - 下单订单数：同一店铺内「母单号 + 客户名称」相同算一个订单。
 *   - OS、HD 店铺（计单规则 last_dash）：母单号 = 订单号最后一个「-」前面的部分，没有「-」就是整个单号。
 *   - 其他店铺（计单规则 strip_cx）：母单号 = 订单号去掉末尾的 -C数字（出库子单后缀）。
 * - 出库行唯一键：店铺 + 完整订单号 + 客户名称；同键再次上传时以最新上传为准。
 * - 客户名称比较时去首尾空格、合并连续空格、不区分大小写；可以为空。
 */
final class OrderRules
{
    public static function parentNo(string $orderNo, string $rule): string
    {
        $orderNo = Normalize::squish($orderNo);
        if ($rule === Store::RULE_LAST_DASH) {
            $pos = strrpos($orderNo, '-');
            if ($pos === false || $pos === 0) {
                return $orderNo;
            }

            return rtrim(substr($orderNo, 0, $pos)) ?: $orderNo;
        }
        $stripped = preg_replace('/-C\d+$/i', '', $orderNo);

        return ($stripped === null || $stripped === '') ? $orderNo : $stripped;
    }

    public static function nameKey(?string $customerName): string
    {
        return Normalize::key($customerName);
    }

    public static function orderKey(string $parentNo, ?string $customerName): string
    {
        return sha1($parentNo."\x1f".self::nameKey($customerName));
    }

    public static function lineKey(int $storeId, string $orderNo, ?string $customerName): string
    {
        return sha1($storeId."\x1f".Normalize::squish($orderNo)."\x1f".self::nameKey($customerName));
    }
}
