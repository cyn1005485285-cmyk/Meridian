<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $store_id
 * @property string $label
 * @property string $label_norm
 * @property string $line_type
 */
class StoreLabel extends Model
{
    protected $fillable = ['store_id', 'label', 'label_norm', 'line_type'];

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
