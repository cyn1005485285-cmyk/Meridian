<?php

namespace App\Services\Shipping;

use App\Models\ShipLine;
use App\Models\ShipWarehouseLabel;
use App\Models\Store;
use App\Models\StoreLabel;
use App\Services\SettingsService;
use App\Support\Normalize;

/**
 * 识别发货行的店铺和类别。只有「正常发货」计入出库、动销和下单数；
 * 补发、送测/测评、非真实发货、无公司 SKU 的行只保留记录。
 */
class LineClassifier
{
    /** @var array<string, array{store_id: int, line_type: string}> */
    private array $labels = [];

    /** @var array<int, Store> */
    private array $stores = [];

    /** @var array<string, array{name: string, real: bool}> */
    private array $shipWarehouses = [];

    /** @var array<int, string> */
    private array $reissueWords;

    /** @var array<int, string> */
    private array $sampleWords;

    /** @var array<int, string> */
    private array $notShippedWords;

    /** @var array<int, string> */
    private array $notShippedMarks;

    /** @var array<int, string> */
    private array $blankTracking;

    /** 一次性读入店铺的平台写法、发货表仓库写法，以及系统参数里的补发、送测、非真实发货关键字和物流单号空值写法，之后逐行判断时不再查库。 */
    public function __construct(SettingsService $settings)
    {
        foreach (StoreLabel::query()->get() as $l) {
            $this->labels[$l->label_norm] = ['store_id' => $l->store_id, 'line_type' => $l->line_type];
        }
        $this->stores = Store::query()->get()->keyBy('id')->all();
        foreach (ShipWarehouseLabel::query()->get() as $w) {
            $this->shipWarehouses[$w->label_norm] = ['name' => $w->warehouse_name, 'real' => $w->is_real];
        }
        $this->reissueWords = $settings->list('reissue_keywords');
        $this->sampleWords = $settings->list('sample_keywords');
        $this->notShippedWords = $settings->list('not_shipped_wh_keywords');
        $this->notShippedMarks = array_map(fn ($s) => Normalize::key($s), $settings->list('not_shipped_marks'));
        $this->blankTracking = $settings->list('blank_tracking_values');
    }

    /**
     * 平台标签 → 店铺和标签类别。先精确匹配已登记写法，再去掉「补发」「送测」等后缀后匹配。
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
     * 发货表「海外仓」列 → 规范名称、是否真实发货、是否已登记。
     *
     * @return array{name: string|null, real: bool, known: bool}
     */
    public function warehouse(string $raw): array
    {
        $norm = Normalize::key($raw);
        if ($norm === '') {
            return ['name' => null, 'real' => true, 'known' => true];
        }
        if (isset($this->shipWarehouses[$norm])) {
            return ['name' => $this->shipWarehouses[$norm]['name'], 'real' => $this->shipWarehouses[$norm]['real'], 'known' => true];
        }
        foreach ($this->notShippedWords as $word) {
            if ($word !== '' && str_contains($norm, Normalize::key($word))) {
                return ['name' => $raw, 'real' => false, 'known' => false];
            }
        }

        return ['name' => $raw, 'real' => true, 'known' => false];
    }

    /** 标记列（如 C 列）的值是不是「待确认订单」这类非真实发货标记（不区分大小写和多余空格）。 */
    public function isNotShippedMark(string $mark): bool
    {
        return $mark !== '' && in_array(Normalize::key($mark), $this->notShippedMarks, true);
    }

    /** 物流单号：去掉多余空格；空的、或是系统参数里当作空的写法（如 0、/）时返回 null。 */
    public function tracking(string $raw): ?string
    {
        $raw = Normalize::squish($raw);

        return ($raw === '' || in_array($raw, $this->blankTracking, true)) ? null : $raw;
    }

    /** 行类别：标签上的补发/送测优先，其次非真实发货，再次无公司 SKU */
    public static function lineType(string $labelType, bool $realShipment, bool $hasSku): string
    {
        if ($labelType !== ShipLine::TYPE_NORMAL) {
            return $labelType;
        }
        if (! $realShipment) {
            return ShipLine::TYPE_NOT_SHIPPED;
        }
        if (! $hasSku) {
            return ShipLine::TYPE_NO_SKU;
        }

        return ShipLine::TYPE_NORMAL;
    }
}
