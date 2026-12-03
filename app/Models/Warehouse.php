<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $name
 * @property string $kind
 * @property array<int, string>|null $header_aliases
 */
class Warehouse extends Model
{
    protected $fillable = ['name', 'kind', 'header_aliases', 'stock_source', 'external_code', 'is_active', 'sort'];

    protected function casts(): array
    {
        return ['header_aliases' => 'array', 'is_active' => 'boolean', 'sort' => 'integer'];
    }
}
