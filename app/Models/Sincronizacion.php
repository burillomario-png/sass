<?php

namespace App\Models;

use App\Models\Concerns\FechasConZona;
use Illuminate\Database\Eloquent\Model;

class Sincronizacion extends Model
{
    use FechasConZona;

    protected $table = 'sincronizaciones';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'iniciada_at' => 'datetime',
            'finalizada_at' => 'datetime',
            'desde' => 'datetime',
            'avance' => 'datetime',
        ];
    }
}
