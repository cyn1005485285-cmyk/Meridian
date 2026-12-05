<?php

namespace App\Services\Analytics;

use App\Models\FxRate;

/** 汇率：按订单日期把 EUR 等折算成 USD；缺当天汇率时返回 null（显示缺项） */
class Fx
{
    /** @var array<string, float> */
    private array $cache = [];

    private bool $loaded = false;

    /**
     * 某币种某天兑 USD 的汇率：USD 和币种为空时是 1；第一次调用时把全部汇率读进内存，之后直接查。
     * 缺这一天的汇率返回 null，页面显示缺项（不取前后几天的汇率代替）。
     */
    public function rate(string $currency, string $date): ?float
    {
        if ($currency === '' || strtoupper($currency) === 'USD') {
            return 1.0;
        }
        if (! $this->loaded) {
            foreach (FxRate::query()->where('quote', 'USD')->get() as $r) {
                $this->cache[$r->base.'|'.$r->rate_date->format('Y-m-d')] = (float) $r->rate;
            }
            $this->loaded = true;
        }

        return $this->cache[strtoupper($currency).'|'.substr($date, 0, 10)] ?? null;
    }

    /** 把金额按订单日期的汇率折算成 USD，保留 4 位小数；金额为空或缺汇率时返回 null。 */
    public function toUsd(?float $amount, string $currency, string $date): ?float
    {
        if ($amount === null) {
            return null;
        }
        $r = $this->rate($currency, $date);

        return $r === null ? null : round($amount * $r, 4);
    }
}
