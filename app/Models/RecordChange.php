<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * 数据修改记录（表 record_changes）：导入覆盖、手工补录、编辑商品时，记下改之前和改之后的值。
 * entity 是被改的表（如 ship_line、product），entity_id 是那一行的 ID，batch_id 是导入批次（手工修改时为空）。
 *
 * @property int $id
 * @property int|null $batch_id
 * @property int $entity_id
 * @property string $action
 * @property array<string, mixed>|null $before
 * @property array<string, mixed>|null $after
 * @property Carbon|null $created_at
 */
class RecordChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['batch_id', 'user_id', 'entity', 'entity_id', 'action', 'before', 'after'];

    /** 字段类型转换：改前、改后的值存 JSON。 */
    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array'];
    }
}
