<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/** 系统参数：数据库 settings 表，缺省值见 DEFAULTS */
class SettingsService
{
    public const DEFAULTS = [
        'lead_days' => 35,
        'safety_days' => 14,
        'low_cover_days' => 30,
        'login_max_failures' => 5,
        'login_lock_minutes' => 15,
        // 平台标签后缀：带这些字的行只保留记录，不计出库、动销、下单数
        'reissue_keywords' => ['补发'],
        'sample_keywords' => ['送测', '官方测评', '测评'],
        // 发货表「海外仓」列未登记时，含这些字也按非真实发货处理
        'not_shipped_wh_keywords' => ['缺货', '延迟', '延期', '刷单', '空包'],
        // C 列标记为这些值的行按非真实发货处理
        'not_shipped_marks' => ['待确认订单'],
        // 物流单号按空处理的值
        'blank_tracking_values' => ['0', '/'],
    ];

    private const CACHE_KEY = 'meridian.settings';

    /** @return array<string, mixed> */
    public function all(): array
    {
        $stored = Cache::remember(self::CACHE_KEY, 300, fn () => Setting::query()->pluck('value', 'key')->all());

        return array_merge(self::DEFAULTS, $stored);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->all()[$key] ?? $default;
    }

    public function int(string $key): int
    {
        return (int) $this->get($key, 0);
    }

    /** @return array<int, string> */
    public function list(string $key): array
    {
        $v = $this->get($key, []);

        return array_values(array_filter(array_map('strval', is_array($v) ? $v : []), fn ($s) => $s !== ''));
    }

    /** @param array<string, mixed> $values */
    public function put(array $values, ?int $userId = null): void
    {
        foreach ($values as $key => $value) {
            if (! array_key_exists($key, self::DEFAULTS)) {
                continue;
            }
            Setting::query()->updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $userId]);
        }
        Cache::forget(self::CACHE_KEY);
    }
}
