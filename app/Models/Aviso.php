<?php

namespace App\Models;

use App\Models\Concerns\FechasConZona;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Aviso extends Model
{
    use FechasConZona;

    protected $table = 'avisos';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['enviado_at' => 'datetime'];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function expediente(): BelongsTo
    {
        return $this->belongsTo(Expediente::class);
    }
}
