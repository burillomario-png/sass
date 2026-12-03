<?php

namespace App\Models;

use App\Models\Concerns\FechasConZona;
use Illuminate\Database\Eloquent\Model;

class ExpedienteVersion extends Model
{
    use FechasConZona;

    public const UPDATED_AT = null;

    protected $table = 'expediente_versiones';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'datos' => 'array',
            'actualizado_en_fuente' => 'datetime',
        ];
    }
}
