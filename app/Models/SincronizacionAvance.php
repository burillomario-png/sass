<?php

namespace App\Models;

use App\Models\Concerns\FechasConZona;
use Illuminate\Database\Eloquent\Model;

class SincronizacionAvance extends Model
{
    use FechasConZona;

    protected $table = 'sincronizacion_avances';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['ultimo_avance' => 'datetime'];
    }
}
