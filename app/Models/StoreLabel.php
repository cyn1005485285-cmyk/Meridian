<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 店铺的平台写法（表 store_labels）：发货表「平台」列的一种写法对应哪个店铺、这种写法的行类别（正常、补发、送测）。
 * label_norm 是归一后的写法（去首尾空格、合并空格、不分大小写），用来匹配。
 *
 * @property int $id
 * @property int $store_id
 * @property string $label
 * @property string $label_norm
 * @property string $line_type
 */
class StoreLabel extends Model
{
    protected $fillable = ['store_id', 'label', 'label_norm', 'line_type'];

    /**
     * 这个写法属于哪个店铺。
     *
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
