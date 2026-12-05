<?php

namespace App\Services\Shipping;

use App\Models\ShipLine;
use App\Models\Store;
use App\Models\StoreLabel;
use App\Services\SettingsService;
use App\Support\Normalize;

/**
 * 识别发货行的店铺和类别（需求说明 v1.13 3.2、K-类别、D-非真实、D-换货、D-多类别）。
 * 只有没有任何类别的「正常」行计入出库、动销和下单数；补发、换货、送测测评、非真实发货、公司 SKU 为空的行只保留记录。
 * 一行可以同时属于多个类别（如补发 + 公司 SKU 为空），全部记下。
 * 非真实发货只看仓库列和 C 列标记，不对照 Sheet2 的仓库写法；关键词放在系统参数里（以后在主数据页面维护）。
 */
class LineClassifier
{
    /** @var array<string, array{store_id: int, line_type: string}> */
    private array $labels = [];

    /** @var array<int, Store> */
    private array $stores = [];

    /** @var array<int, string> */
    private array $reissueWords;

    /** @var array<int, string> */
    private array $sampleWords;

    /** @var array<int, string> 仓库列包含这些词算非真实发货（已归一成小写） */
    private array $notShippedWords;

    /** @var array<int, string> 仓库列等于这些写法算非真实发货（已归一成小写） */
    private array $notShippedValues;

    /** @var array<int, string> C 列标记包含这些词算非真实发货（已归一成小写） */
    private array $notShippedMarks;

    /** @var array<int, string> */
    private array $blankTracking;

    /** 一次性读入店铺的平台写法，以及系统参数里的补发、送测、非真实发货关键词和物流单号空值写法，之后逐行判断时不再查库。 */
    public function __construct(SettingsService $settings)
    {
        foreach (StoreLabel::query()->get() as $l) {
            $this->labels[$l->label_norm] = ['store_id' => $l->store_id, 'line_type' => $l->line_type];
        }
        $this->stores = Store::query()->get()->keyBy('id')->all();
        $norm = fn (string $key) => array_values(array_filter(array_map(fn ($s) => Normalize::key($s), $settings->list($key)), fn ($s) => $s !== ''));
        $this->reissueWords = $settings->list('reissue_keywords');
        $this->sampleWords = $settings->list('sample_keywords');
        $this->notShippedWords = $norm('not_shipped_wh_keywords');
        $this->notShippedValues = $norm('not_shipped_wh_values');
        $this->notShippedMarks = $norm('not_shipped_marks');
        $this->blankTracking = $settings->list('blank_tracking_values');
    }

    /**
     * 平台标签 → 店铺和标签类别（normal / reissue / sample）。先精确匹配已登记写法，再去掉「补发」「送测」等后缀后匹配。
     *
     * @return array{store: Store, label_type: string}|null
     */
    public function resolveLabel(string $label): ?array
    {
        $norm = Normalize::key($label);
        if ($norm === '') {
            return null;
        }
        if (isset($this->labels[$norm])) {
            $hit = $this->labels[$norm];
            $store = $this->stores[$hit['store_id']] ?? null;

            return $store ? ['store' => $store, 'label_type' => $hit['line_type']] : null;
        }
        foreach ([ShipLine::TYPE_REISSUE => $this->reissueWords, ShipLine::TYPE_SAMPLE => $this->sampleWords] as $type => $words) {
            foreach ($words as $word) {
                $w = Normalize::key($word);
                if ($w !== '' && str_ends_with($norm, $w)) {
                    $base = Normalize::key(rtrim(mb_substr($norm, 0, mb_strlen($norm) - mb_strlen($w)), ' -_'));
                    if (isset($this->labels[$base])) {
                        $store = $this->stores[$this->labels[$base]['store_id']] ?? null;
                        if ($store) {
                            return ['store' => $store, 'label_type' => $type];
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * 是不是非真实发货（D-非真实）：仓库列包含「缺货」「延迟」「延期」「刷单」「空包」任一词，或等于 other、「/」
     * （不区分大小写，去掉前后空格后比较），或 C 列标记包含「待确认订单」。仓库列其他写法（包括没见过的）都算真实发货。
     */
    public function isNotShipped(string $warehouse, string $mark): bool
    {
        $wh = Normalize::key($warehouse);
        if ($wh !== '') {
            if (in_array($wh, $this->notShippedValues, true)) {
                return true;
            }
            foreach ($this->notShippedWords as $word) {
                if (str_contains($wh, $word)) {
                    return true;
                }
            }
        }
        $m = Normalize::key($mark);
        if ($m !== '') {
            foreach ($this->notShippedMarks as $word) {
                if (str_contains($m, $word)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 订单日期后面的附注是不是换货（D-换货：「2026/12/1-replace」这类，replace 不区分大小写）。 */
    public static function isExchange(string $dateNote): bool
    {
        return $dateNote !== '' && str_contains(mb_strtolower($dateNote), 'replace');
    }

    /** 物流单号：去掉多余空格；空的、或是系统参数里当作空的写法（如 0、/）时返回 null（K-物流号）。 */
    public function tracking(string $raw): ?string
    {
        $raw = Normalize::squish($raw);

        return ($raw === '' || in_array($raw, $this->blankTracking, true)) ? null : $raw;
    }

    /**
     * 一行的全部类别，按 ShipLine::TYPE_NAMES 的顺序：标签带补发 / 送测、订单日期带 replace（换货）、非真实发货、公司 SKU 为空。
     * 返回空数组表示正常行。
     *
     * @return array<int, string>
     */
    public static function categories(string $labelType, bool $exchange, bool $notShipped, bool $hasSku): array
    {
        $out = [];
        if ($labelType === ShipLine::TYPE_REISSUE) {
            $out[] = ShipLine::TYPE_REISSUE;
        }
        if ($exchange) {
            $out[] = ShipLine::TYPE_EXCHANGE;
        }
        if ($labelType === ShipLine::TYPE_SAMPLE) {
            $out[] = ShipLine::TYPE_SAMPLE;
        }
        if ($notShipped) {
            $out[] = ShipLine::TYPE_NOT_SHIPPED;
        }
        if (! $hasSku) {
            $out[] = ShipLine::TYPE_NO_SKU;
        }

        return $out;
    }
}
