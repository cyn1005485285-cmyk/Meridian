<?php

namespace App\Services\Analytics;

use App\Models\FxRate;

/** 汇率：按订单日期把 EUR 等折算成 USD；缺当天汇率时返回 null（显示缺项） */
class Fx
{
    /** @var array<string, float> */
    private array $cache = [];

    private bool $loaded = false;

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

    public function toUsd(?float $amount, string $currency, string $date): ?float
    {
        if ($amount === null) {
            return null;
        }
        $r = $this->rate($currency, $date);

        return $r === null ? null : round($amount * $r, 4);
    }
}
