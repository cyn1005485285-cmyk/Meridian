<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ImportRow extends Model
{
    public $timestamps = false;

    protected $fillable = ['batch_id', 'sheet', 'row_no', 'status', 'field', 'message', 'ref', 'data'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }
}
