<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 发货行的客户资料（表 ship_line_contacts）：地址、城市、州、邮编、电话。和发货行一对一，主键就是发货行 ID；只有有 orders.customer 权限的人能看。 */
class ShipLineContact extends Model
{
    public const FIELDS = ['address1', 'address2', 'city', 'state', 'zip', 'phone'];

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'line_id';

    protected $fillable = ['line_id', 'address1', 'address2', 'city', 'state', 'zip', 'phone'];
}
