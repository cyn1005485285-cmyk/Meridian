<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockSnapshotLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['snapshot_id', 'sku', 'warehouse_id', 'qty'];
}
