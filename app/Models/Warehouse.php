<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 仓库（表 warehouses）：库存表里的各仓。kind 是类型：overseas 海外仓、platform 平台仓。
 * header_aliases 是这个仓在库存表表头里的其他写法；stock_source、external_code 为以后对接三方海外仓预留。
 *
 * @property int $id
 * @property string $name
 * @property string $kind
 * @property array<int, string>|null $header_aliases
 */
class Warehouse extends Model
{
    protected $fillable = ['name', 'kind', 'header_aliases', 'stock_source', 'external_code', 'is_active', 'sort'];

    /** 字段类型转换：表头其他写法存 JSON 列表；是否启用是布尔值；排序号是整数。 */
    protected function casts(): array
    {
        return ['header_aliases' => 'array', 'is_active' => 'boolean', 'sort' => 'integer'];
    }
}
