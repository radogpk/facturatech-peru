<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $hidden = [
        'sunat_sol_pass_enc',
        'cdt_pem_path',
    ];

    protected function casts(): array
    {
        return [
            'sunat_sol_pass_enc' => 'encrypted',
            'cdt_expires_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function series(): HasMany
    {
        return $this->hasMany(Series::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
