<?php

namespace App\Models;

use App\Models\Concerns\FechasConZona;
use App\Placsp\ClientePlacsp;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Expediente extends Model
{
    use FechasConZona;

    protected $table = 'expedientes';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'cpvs' => 'array',
            'fecha_primera_publicacion' => 'date',
            'fecha_cierre' => 'datetime',
            'actualizado_en_fuente' => 'datetime',
            'anulado_at' => 'datetime',
            // Los importes se mantienen como string decimal para no perder céntimos.
            'importe_sin_iva' => 'decimal:2',
            'importe_con_iva' => 'decimal:2',
            'valor_estimado' => 'decimal:2',
        ];
    }

    /** Enlace al anuncio original solo si apunta a la PLACSP; si no, null (no se enlaza en el correo). */
    public function enlaceSeguro(): ?string
    {
        return $this->enlace && app(ClientePlacsp::class)->permitida($this->enlace) ? $this->enlace : null;
    }

    public function organo(): BelongsTo
    {
        return $this->belongsTo(Organo::class);
    }

    public function versiones(): HasMany
    {
        return $this->hasMany(ExpedienteVersion::class)->orderBy('version');
    }
}
