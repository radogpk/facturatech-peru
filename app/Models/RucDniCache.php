<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RucDniCache extends Model
{
    protected $table = 'ruc_dni_cache';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'fetched_at' => 'datetime',
        ];
    }
}
