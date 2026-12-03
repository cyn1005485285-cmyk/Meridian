<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property Carbon $rate_date
 * @property string $base
 * @property string $quote
 * @property float $rate
 */
class FxRate extends Model
{
    protected $fillable = ['rate_date', 'base', 'quote', 'rate', 'updated_by'];

    protected function casts(): array
    {
        return ['rate_date' => 'date:Y-m-d', 'rate' => 'float'];
    }
}
