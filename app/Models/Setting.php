<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 系统参数（表 settings）：一行一个参数，值存 JSON。读写和默认值见 SettingsService。 */
class Setting extends Model
{
    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value', 'updated_by'];

    /** 字段类型转换：参数值存 JSON（可以是数字、文字或列表）。 */
    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
