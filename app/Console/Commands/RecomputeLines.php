<?php

namespace App\Console\Commands;

use App\Models\ShipLine;
use App\Models\Store;
use App\Services\SettingsService;
use App\Services\Shipping\LineClassifier;
use App\Services\Shipping\OrderRules;
use Illuminate\Console\Command;

/**
 * 修改店铺计单规则、平台标签或发货仓写法后，重新计算已入库发货行的类别和订单键。
 * 唯一键（店铺 + 订单号 + 客户名）不变。
 */
class RecomputeLines extends Command
{
    protected $signature = 'meridian:recompute-lines {--dry-run : 只统计会变化的行数，不写库}';

    protected $description = '按当前店铺规则和标签重新计算发货行的类别与订单键';

    /**
     * 逐批（每批 2000 行）重算全部发货行的行类别、母单号和订单键，有变化才写库；--dry-run 只统计会变的行数。
     * 平台写法已经不在标签表里的行按正常行处理，最后提示有多少行。
     */
    public function handle(SettingsService $settings): int
    {
        $classifier = new LineClassifier($settings);
        $stores = Store::query()->get()->keyBy('id');
        $changed = 0;
        $unresolved = 0;
        ShipLine::query()->orderBy('id')->chunkById(2000, function ($lines) use ($classifier, $stores, &$changed, &$unresolved) {
            foreach ($lines as $line) {
                $store = $stores[$line->store_id];
                $resolved = $classifier->resolveLabel((string) $line->label_raw);
                if (! $resolved) {
                    $unresolved++;
                }
                $labelType = $resolved['label_type'] ?? 'normal';
                $wh = $classifier->warehouse((string) $line->wh_raw);
                $real = $wh['real'] && ! $classifier->isNotShippedMark((string) $line->mark);
                $type = LineClassifier::lineType($labelType, $real, $line->sku !== null);
                $parent = OrderRules::parentNo($line->order_no, $store->order_rule);
                $key = OrderRules::orderKey($parent, $line->customer_name);
                if ($type !== $line->line_type || $parent !== $line->parent_no || $key !== $line->order_key) {
                    $changed++;
                    if (! $this->option('dry-run')) {
                        ShipLine::query()->whereKey($line->id)->update([
                            'line_type' => $type, 'parent_no' => $parent, 'order_key' => $key,
                            'wh_name' => $wh['name'], 'updated_at' => now(),
                        ]);
                    }
                }
            }
        });
        $this->info(($this->option('dry-run') ? '将会变化' : '已更新')."：{$changed} 行");
        if ($unresolved) {
            $this->warn("{$unresolved} 行的平台写法已不在标签表里，类别按正常处理（店铺不变）");
        }

        return self::SUCCESS;
    }
}
