<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 币种（表 currencies），主键是币种代码，如 USD、EUR。 */
class Currency extends Model
{
    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['code', 'name'];
}
