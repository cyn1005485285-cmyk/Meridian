<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 每日汇率（表 fx_rates）：某天 1 单位 base 币种折合多少 quote 币种（quote 固定是 USD）。
 *
 * @property int $id
 * @property Carbon $rate_date
 * @property string $base
 * @property string $quote
 * @property float $rate
 */
class FxRate extends Model
{
    protected $fillable = ['rate_date', 'base', 'quote', 'rate', 'updated_by'];

    /** 字段类型转换：日期按 Y-m-d，汇率按小数。 */
    protected function casts(): array
    {
        return ['rate_date' => 'date:Y-m-d', 'rate' => 'float'];
    }
}
