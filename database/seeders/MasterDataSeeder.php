<?php

namespace Database\Seeders;

use App\Models\Currency;
use App\Models\ShipWarehouseLabel;
use App\Models\Store;
use App\Models\StoreLabel;
use App\Models\Warehouse;
use App\Support\Normalize;
use Illuminate\Database\Seeder;

/**
 * 初始主数据，取自 2026-12 的发货情况表与可用库存表，上线后在系统里维护。
 * 只补缺，不覆盖已有记录。
 */
class MasterDataSeeder extends Seeder
{
    /** 店铺：编码（发货表「平台」列写法）、名称、平台、币种 */
    private const STORES = [
        ['amazon', 'Amazon 主店', 'Amazon', 'USD'],
        ['Amazon-SZ', 'Amazon-SZ', 'Amazon', 'USD'],
        ['amazon-CA', 'Amazon-CA', 'Amazon', 'USD'],
        ['HD-MR', 'Home Depot MR', 'Home Depot', 'USD'],
        ['HD-ZY', 'Home Depot ZY', 'Home Depot', 'USD'],
        ['HD DA', 'Home Depot DA', 'Home Depot', 'USD'],
        ['HD LR', 'Home Depot LR', 'Home Depot', 'USD'],
        ['HD LW', 'Home Depot LW', 'Home Depot', 'USD'],
        ['Lowes', "Lowe's 主店", "Lowe's", 'USD'],
        ['Lowes Airsurfer', "Lowe's Airsurfer", "Lowe's", 'USD'],
        ['Lowes Flashwind', "Lowe's Flashwind", "Lowe's", 'USD'],
        ['Lowes WindPhoto', "Lowe's WindPhoto", "Lowe's", 'USD'],
        ['LS-分销', 'LS 分销', '分销', 'USD'],
        ['WF-MR', 'Wayfair MR', 'Wayfair', 'USD'],
        ['WF-LM', 'Wayfair LM', 'Wayfair', 'USD'],
        ['WF-GA', 'Wayfair GA', 'Wayfair', 'USD'],
        ['WF-SH', 'Wayfair SH', 'Wayfair', 'USD'],
        ['OS-MR', 'OS MR', 'OS', 'USD'],
        ['OS-ZY', 'OS ZY', 'OS', 'USD'],
        ['OS-IN', 'OS IN', 'OS', 'USD'],
        ['TEMU-HK', 'Temu HK', 'Temu', 'USD'],
        ['TEMU-HK2 Y', 'Temu HK2 Y', 'Temu', 'USD'],
        ['bestbuy', 'Best Buy', 'Best Buy', 'USD'],
        ['OTTO', 'OTTO', 'OTTO', 'EUR'],
        ['独立站-Breezary', '独立站 Breezary', '独立站', 'USD'],
    ];

    /** 额外的标签写法：写法、店铺编码、类别 */
    private const EXTRA_LABELS = [
        ['WF-补发', 'WF-MR', 'reissue'],
    ];

    /** 可用库存表 C:M 的 11 个仓，顺序即列顺序 */
    private const WAREHOUSES = [
        ['大健云美西', 'overseas', []],
        ['大健云美东', 'overseas', []],
        ['基石海外仓', 'overseas', ['基石']],
        ['商仓美西', 'overseas', []],
        ['商仓美东', 'overseas', []],
        ['一诺美西', 'overseas', []],
        ['mayson', 'overseas', []],
        ['诺亚美西', 'overseas', []],
        ['FBA -breezary', 'platform', []],
        ['FBA- ZYD', 'platform', []],
        ['CG', 'platform', []],
    ];

    /** 发货表「海外仓」列写法 → 规范名称、是否真实发货（来自发货表 Sheet2 对照；other、/、缺货、延迟、刷单空包为非真实发货） */
    private const SHIP_WAREHOUSES = [
        ['CA001', '一诺美西', true], ['NJ4', '大健云美东', true], ['NJ2', '大健云美东', true], ['CA4', '大健云美西', true],
        ['FBA仓库', 'FBA仓库', true], ['FBA', 'FBA仓库', true], ['EOS-CA', '商仓美西', true], ['LA0004', '基石', true],
        ['TYCA1-1', '天运', true], ['TYCA2-1', '天运', true], ['USPA001', '诺亚PA', true], ['CA5', '大健云美西', true],
        ['INNO', '一诺美东', true], ['mayson.', 'mayson', true], ['CG', 'CG', true], ['CG发', 'CG', true], ['SOFS', 'SOFS', true],
        ['CA9', '大健云美西', true], ['CA3', '大健云美西', true], ['CA7', '大健云美西', true], ['CA8', '大健云美西', true],
        ['CA10', '大健云美西', true], ['CA11', '大健云美西', true], ['USGA30529', '诺亚GA', true],
        ['大健云分销', '大健云分销', true], ['大建云分销', '大健云分销', true], ['大件云分销', '大健云分销', true],
        ['大件云仓分销', '大健云分销', true], ['WFS', 'WFS', true], ['WFS官方', 'WFS', true], ['CATO', '乐歌', true],
        ['AT3', '大健云美东', true], ['AT4', '大健云美东', true], ['NJ3', '大健云美东', true], ['NJ5', '大健云美东', true],
        ['TX-30ESP', '商仓美南', true], ['CA-11310CAN', '商仓美西', true], ['CA-2090ETI', '商仓美西', true],
        ['NJ-1IND', '商仓美东', true], ['USCA001-1', '诺亚美西', true], ['win', 'Vacaville Warehouse', true],
        ['Vacaville Warehouse', 'Vacaville Warehouse', true], ['商仓退件', '商仓退货仓', true],
        ['一诺美西', '一诺美西', true], ['大健云美西', '大健云美西', true], ['大健云美东', '大健云美东', true],
        ['商仓美西', '商仓美西', true], ['商仓美东', '商仓美东', true], ['商仓美南', '商仓美南', true], ['mayson', 'mayson', true],
        ['诺亚美西', '诺亚美西', true], ['基石', '基石', true], ['天运', '天运', true],
        ['other', 'other', false], ['/', '/', false],
        ['缺货', '缺货', false], ['缺货待发', '缺货', false], ['缺货沟通', '缺货沟通', false], ['缺货延期', '缺货延期', false],
        ['缺货延期发', '缺货延期', false], ['延迟发货', '延迟发货', false], ['延期发货', '延迟发货', false],
        ['mayson刷单发空包', '刷单空包', false], ['一诺刷单发空包', '刷单空包', false], ['一诺刷单空包', '刷单空包', false],
    ];

    /**
     * 补初始主数据，已有的不改（firstOrCreate）：
     * 币种 USD、EUR；店铺（编码以 OS 或 HD 开头的用 last_dash 计单规则，其余用 strip_cx），每个店铺编码同时登记为它的平台写法；
     * 额外的平台写法（补发、送测等）；11 个仓库（顺序即库存表的列顺序）；发货表仓库写法。
     */
    public function run(): void
    {
        foreach ([['USD', '美元'], ['EUR', '欧元']] as [$code, $name]) {
            Currency::query()->firstOrCreate(['code' => $code], ['name' => $name]);
        }

        foreach (self::STORES as $i => [$code, $name, $platform, $currency]) {
            $rule = preg_match('/^(OS[\s\-]|HD[\s\-])/i', $code) ? Store::RULE_LAST_DASH : Store::RULE_STRIP_CX;
            $store = Store::query()->firstOrCreate(['code' => $code], [
                'name' => $name, 'platform' => $platform, 'currency' => $currency, 'order_rule' => $rule, 'sort' => $i + 1,
            ]);
            StoreLabel::query()->firstOrCreate(['label_norm' => Normalize::key($code)], [
                'store_id' => $store->id, 'label' => $code, 'line_type' => 'normal',
            ]);
        }
        foreach (self::EXTRA_LABELS as [$label, $code, $type]) {
            $store = Store::query()->where('code', $code)->first();
            if ($store) {
                StoreLabel::query()->firstOrCreate(['label_norm' => Normalize::key($label)], [
                    'store_id' => $store->id, 'label' => $label, 'line_type' => $type,
                ]);
            }
        }

        foreach (self::WAREHOUSES as $i => [$name, $kind, $aliases]) {
            Warehouse::query()->firstOrCreate(['name' => $name], [
                'kind' => $kind, 'header_aliases' => $aliases, 'sort' => $i + 1,
            ]);
        }

        foreach (self::SHIP_WAREHOUSES as [$label, $name, $real]) {
            ShipWarehouseLabel::query()->firstOrCreate(['label_norm' => Normalize::key($label)], [
                'label' => $label, 'warehouse_name' => $name, 'is_real' => $real,
            ]);
        }
    }
}
