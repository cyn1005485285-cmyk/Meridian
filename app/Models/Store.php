<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string $currency
 * @property string $order_rule
 */
class Store extends Model
{
    public const RULE_STRIP_CX = 'strip_cx';

    public const RULE_LAST_DASH = 'last_dash';

    protected $fillable = ['code', 'name', 'platform', 'currency', 'order_rule', 'is_active', 'sort'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort' => 'integer'];
    }

    /** @return HasMany<StoreLabel, $this> */
    public function labels(): HasMany
    {
        return $this->hasMany(StoreLabel::class);
    }
}
