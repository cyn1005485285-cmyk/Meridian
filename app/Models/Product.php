<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $sku
 * @property int|null $lead_days
 * @property int|null $safety_days
 */
class Product extends Model
{
    public const EDITABLE = ['name', 'category', 'tier', 'status', 'lead_days', 'safety_days', 'remark'];

    protected $fillable = ['sku', 'name', 'category', 'tier', 'status', 'lead_days', 'safety_days', 'remark'];

    protected function casts(): array
    {
        return ['lead_days' => 'integer', 'safety_days' => 'integer'];
    }
}
