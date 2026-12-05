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
        // 非真实发货（D-非真实，不对照 Sheet2 的仓库写法）：仓库列「包含」这些词之一
        'not_shipped_wh_keywords' => ['缺货', '延迟', '延期', '刷单', '空包'],
        // 非真实发货：仓库列「等于」这些写法之一（不区分大小写，去掉前后空格后比较）
        'not_shipped_wh_values' => ['other', '/'],
        // 非真实发货：C 列标记「包含」这些词之一
        'not_shipped_marks' => ['待确认订单'],
        // 物流单号按空处理的值
        'blank_tracking_values' => ['0', '/'],
    ];

    private const CACHE_KEY = 'meridian.settings';

    /**
     * 全部系统参数：库里保存过的值覆盖默认值。从库里读的结果缓存 5 分钟，保存参数时清掉缓存。
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $stored = Cache::remember(self::CACHE_KEY, 300, fn () => Setting::query()->pluck('value', 'key')->all());

        return array_merge(self::DEFAULTS, $stored);
    }

    /** 取一个参数；库里和默认值都没有时返回 default。 */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->all()[$key] ?? $default;
    }

    /** 取一个整数参数（如提前期、锁定分钟数）。 */
    public function int(string $key): int
    {
        return (int) $this->get($key, 0);
    }

    /**
     * 取一个列表参数（如关键字），去掉空项，统一转成字符串。
     *
     * @return array<int, string>
     */
    public function list(string $key): array
    {
        $v = $this->get($key, []);

        return array_values(array_filter(array_map('strval', is_array($v) ? $v : []), fn ($s) => $s !== ''));
    }

    /**
     * 保存参数：只保存 DEFAULTS 里有的键，其他键忽略；记下修改人，清掉缓存让新值立刻生效。
     *
     * @param  array<string, mixed>  $values
     */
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
