<?php

namespace Tests\Unit;

use App\Models\Store;
use App\Services\Shipping\OrderRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** 计单规则：单号沿用各平台真实的格式，号码和客户名都是虚构的 */
class OrderRulesTest extends TestCase
{
    /**
     * 各店铺单号形态 → 母单号的对照表（单号都是虚构的，形态和真实单号一致）。
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function parents(): array
    {
        return [
            'OS 数字后缀 -1' => ['900100001-1', Store::RULE_LAST_DASH, '900100001'],
            'OS 数字后缀 -6' => ['900100001-6', Store::RULE_LAST_DASH, '900100001'],
            'OS -1-C1' => ['900100002-1-C1', Store::RULE_LAST_DASH, '900100002-1'],
            'OS -1-C2' => ['900100002-1-C2', Store::RULE_LAST_DASH, '900100002-1'],
            'HD 日期段 -C1' => ['37000001-20261130-C1', Store::RULE_LAST_DASH, '37000001-20261130'],
            'HD 无后缀' => ['33000001', Store::RULE_LAST_DASH, '33000001'],
            'HD 补发 -P' => ['71000001-P', Store::RULE_LAST_DASH, '71000001'],
            'Temu -C1' => ['PO-211-00000000000000001-C1', Store::RULE_STRIP_CX, 'PO-211-00000000000000001'],
            'Temu 无后缀' => ['PO-211-00000000000000002', Store::RULE_STRIP_CX, 'PO-211-00000000000000002'],
            'Amazon -C1' => ['113-0000001-0000001-C1', Store::RULE_STRIP_CX, '113-0000001-0000001'],
            'Amazon 原生单号不截断' => ['113-0000001-0000001', Store::RULE_STRIP_CX, '113-0000001-0000001'],
            'WF-MR -1 不截断' => ['CS000000001-1', Store::RULE_STRIP_CX, 'CS000000001-1'],
            'Lowes -A 不截断' => ['421000001-A', Store::RULE_STRIP_CX, '421000001-A'],
            'Lowes -A-C1' => ['421000002-A-C1', Store::RULE_STRIP_CX, '421000002-A'],
            '小写 -c2' => ['CS000000002-c2', Store::RULE_STRIP_CX, 'CS000000002'],
        ];
    }

    /** 按店铺计单规则算母单号，逐个核对 parents 里的例子。 */
    #[DataProvider('parents')]
    public function test_parent_no(string $orderNo, string $rule, string $expected): void
    {
        $this->assertSame($expected, OrderRules::parentNo($orderNo, $rule));
    }

    /** OS 店铺同一母单、同一客户的多个子单算一个订单。 */
    public function test_os_children_with_same_customer_are_one_order(): void
    {
        $keys = array_map(fn ($n) => OrderRules::orderKey(OrderRules::parentNo("900100001-$n", Store::RULE_LAST_DASH), 'Test Buyer'), range(1, 6));
        $this->assertCount(1, array_unique($keys));
    }

    /** 同一母单、不同客户算不同的订单。 */
    public function test_same_parent_different_customer_is_different_order(): void
    {
        $this->assertNotSame(OrderRules::orderKey('P1', '客户甲'), OrderRules::orderKey('P1', '客户乙'));
    }

    /** 客户名比较时不区分大小写、忽略首尾和多余的空格。 */
    public function test_customer_name_is_compared_loosely(): void
    {
        $this->assertSame(OrderRules::orderKey('P1', 'Test  Buyer '), OrderRules::orderKey('P1', 'test buyer'));
        $this->assertSame(OrderRules::orderKey('P1', null), OrderRules::orderKey('P1', ''));
    }

    /** WF-MR 的 -1/-2、Lowes 的 -A/-B 不截断，每个单号各算一单。 */
    public function test_wf_and_lowes_suffixes_count_separately(): void
    {
        $wf = array_map(fn ($n) => OrderRules::orderKey(OrderRules::parentNo("CS000000001-$n", Store::RULE_STRIP_CX), 'Buyer K'), [1, 2, 3]);
        $this->assertCount(3, array_unique($wf));
        $lowes = array_map(fn ($s) => OrderRules::orderKey(OrderRules::parentNo("421000001-$s", Store::RULE_STRIP_CX), 'Same Name'), ['A', 'B']);
        $this->assertCount(2, array_unique($lowes));
    }

    /** 出库行唯一键由店铺、完整订单号、客户名共同决定，任何一项不同就是不同的行。 */
    public function test_line_key_includes_store_order_and_customer(): void
    {
        $this->assertNotSame(OrderRules::lineKey(1, 'A-1', 'x'), OrderRules::lineKey(2, 'A-1', 'x'));
        $this->assertNotSame(OrderRules::lineKey(1, 'A-1', 'x'), OrderRules::lineKey(1, 'A-1', 'y'));
        $this->assertSame(OrderRules::lineKey(1, 'A-1 ', 'X'), OrderRules::lineKey(1, 'A-1', 'x'));
    }
}
