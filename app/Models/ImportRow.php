<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 导入的问题行（表 import_rows）：所在页、行号、状态、出问题的字段和原因，ref 是给人看的定位信息（如店铺 + 单号）。
 * 只存有问题的行，正常的行不存，避免表太大。
 */
class ImportRow extends Model
{
    public $timestamps = false;

    protected $fillable = ['batch_id', 'sheet', 'row_no', 'status', 'field', 'message', 'ref', 'data'];

    /** 字段类型转换：data（这一行的原始内容）存 JSON。 */
    protected function casts(): array
    {
        return ['data' => 'array'];
    }
}
