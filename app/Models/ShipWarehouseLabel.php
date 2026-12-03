<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $label
 * @property string $label_norm
 * @property string $warehouse_name
 * @property bool $is_real
 */
class ShipWarehouseLabel extends Model
{
    protected $fillable = ['label', 'label_norm', 'warehouse_name', 'is_real'];

    protected function casts(): array
    {
        return ['is_real' => 'boolean'];
    }
}
