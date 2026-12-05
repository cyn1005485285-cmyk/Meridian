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
    /**
     * 按店铺计单规则算母单号。
     * last_dash（OS、HD）：取最后一个「-」前面的部分，没有「-」或「-」在开头时用整个单号，如 900100001-1 → 900100001；
     * strip_cx（其他店铺）：去掉末尾的 -C数字（不区分大小写），如 PO-211-0001-C1 → PO-211-0001。
     */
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

    /** 客户名的比较形式：去首尾空格、合并连续空格、转小写；为空时是空字符串。 */
    public static function nameKey(?string $customerName): string
    {
        return Normalize::key($customerName);
    }

    /** 订单键 = 母单号 + 归一后的客户名（取 sha1 定长存储）。同一店铺内订单键相同的行算一个订单。 */
    public static function orderKey(string $parentNo, ?string $customerName): string
    {
        return sha1($parentNo."\x1f".self::nameKey($customerName));
    }

    /** 出库行唯一键 = 店铺 ID + 完整订单号 + 归一后的客户名（取 sha1 定长存储）。重复上传时按它找到原来的行覆盖。 */
    public static function lineKey(int $storeId, string $orderNo, ?string $customerName): string
    {
        return sha1($storeId."\x1f".Normalize::squish($orderNo)."\x1f".self::nameKey($customerName));
    }
}
