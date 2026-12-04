<?php

namespace Tests\Unit;

use App\Services\Analytics\SalesAnalytics;
use PHPUnit\Framework\TestCase;

/** 动销与补货公式（调研资料里的核对例子） */
class ReplenishmentFormulaTest extends TestCase
{
    /** 调研资料里的例子：近 7/15/30 天 14/30/120 件、可售 24、提前期 35、安全 14 → 加权日销 2.4、补货点 118、建议补货 94、可售 10 天。 */
    public function test_example_from_research_doc(): void
    {
        // 加权日销 = 14/7×0.5 + 30/15×0.3 + 120/30×0.2 = 1.0 + 0.6 + 0.8 = 2.4
        $row = SalesAnalytics::replenishRow(['s7' => 14, 's15' => 30, 's30' => 120, 's60' => 200], 24, 90, 35, 14);
        $this->assertEqualsWithDelta(2.4, $row['weighted_daily'], 1e-9);
        $this->assertEqualsWithDelta(72.0, $row['weighted_monthly'], 1e-9);
        $this->assertSame(118, $row['reorder_point']);   // 2.4 × 49 = 117.6 → 118
        $this->assertSame(94, $row['suggest_qty']);      // ceil(117.6 − 24) = 94
        $this->assertSame(10.0, $row['cover_days']);     // 24 ÷ 2.4
        $this->assertSame('需补货', $row['status']);
    }

    /** 近期没有销量时可售天数显示「该期间无销量」，建议补货量为 0，状态「无销量」。 */
    public function test_no_sales_shows_note(): void
    {
        $row = SalesAnalytics::replenishRow(null, 50, 90, 35, 14);
        $this->assertSame('该期间无销量', $row['cover_note']);
        $this->assertSame(0, $row['suggest_qty']);
        $this->assertSame('无销量', $row['status']);
    }

    /** 系统里的数据不足 30 天时显示「缺项」，不给加权日销和建议补货量。 */
    public function test_short_history_is_missing(): void
    {
        $row = SalesAnalytics::replenishRow(['s7' => 7, 's15' => 15, 's30' => 20], 5, 12, 35, 14);
        $this->assertSame('缺项', $row['status']);
        $this->assertNull($row['weighted_daily']);
        $this->assertNull($row['suggest_qty']);
    }

    /** 可售数量够覆盖补货点时，建议补货量为 0，状态「正常」。 */
    public function test_stock_covers_reorder_point(): void
    {
        $row = SalesAnalytics::replenishRow(['s7' => 7, 's15' => 15, 's30' => 30], 100, 60, 35, 14);
        // 加权日销 1.0，补货点 49，库存 100 → 不需补货
        $this->assertSame(49, $row['reorder_point']);
        $this->assertSame(0, $row['suggest_qty']);
        $this->assertSame('正常', $row['status']);
    }

    /** 测试提供的例子：浮点误差不能让补货点多算 1（应为 28）。 */
    public function test_float_noise_does_not_round_up(): void
    {
        // 测试提供的例子：近 7/15/30 天 1/3/66 件，精确补货点 28，浮点直接算是 28.000000000000004
        $row = SalesAnalytics::replenishRow(['s7' => 1, 's15' => 3, 's30' => 66], 0, 90, 35, 14);
        $this->assertSame(28, $row['reorder_point']);
        $this->assertSame(28, $row['suggest_qty']);
    }

    /** ceilClean 去掉浮点尾差后再向上取整。 */
    public function test_ceil_clean_removes_float_noise(): void
    {
        $this->assertSame(118, SalesAnalytics::ceilClean(2.4 * 49));
        $this->assertSame(100, SalesAnalytics::ceilClean(100.00000000001));
    }
}
