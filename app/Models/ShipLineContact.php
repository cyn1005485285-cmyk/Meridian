<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShipLineContact extends Model
{
    public const FIELDS = ['address1', 'address2', 'city', 'state', 'zip', 'phone'];

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'line_id';

    protected $fillable = ['line_id', 'address1', 'address2', 'city', 'state', 'zip', 'phone'];
}
