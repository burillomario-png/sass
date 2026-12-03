<?php

namespace App\Models;

use App\Models\Concerns\FechasConZona;
use App\Support\Importe;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Filtro extends Model
{
    use FechasConZona;

    protected $table = 'filtros';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'cpv_prefijos' => 'array',
            'palabras_clave' => 'array',
            'activo' => 'boolean',
            'importe_max_sin_iva' => 'decimal:2',
            'importe_min_sin_iva' => 'decimal:2',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /**
     * Decide en código (no con IA) si un expediente cumple el filtro.
     * El importe se compara siempre contra la base SIN IVA, en céntimos.
     * Un expediente sin importe sin IVA no pasa un filtro de importe.
     */
    public function cumple(Expediente $e): bool
    {
        if ($this->importe_max_sin_iva !== null || $this->importe_min_sin_iva !== null) {
            if ($e->importe_sin_iva === null) {
                return false;
            }
            $importe = Importe::aCentimos($e->importe_sin_iva);
            if ($this->importe_max_sin_iva !== null && $importe >= Importe::aCentimos($this->importe_max_sin_iva)) {
                return false;
            }
            if ($this->importe_min_sin_iva !== null && $importe < Importe::aCentimos($this->importe_min_sin_iva)) {
                return false;
            }
        }

        $prefijos = $this->cpv_prefijos ?? [];
        if ($prefijos !== []) {
            $cpvs = $e->cpvs ?? [];
            $ok = collect($cpvs)->contains(fn ($cpv) => collect($prefijos)->contains(fn ($p) => str_starts_with($cpv, (string) $p)));
            if (! $ok) {
                return false;
            }
        }

        $palabras = $this->palabras_clave ?? [];
        if ($palabras !== []) {
            $texto = Str::lower(Str::ascii($e->titulo.' '.$e->titulo_lote));
            $ok = collect($palabras)->contains(fn ($p) => str_contains($texto, Str::lower(Str::ascii($p))));
            if (! $ok) {
                return false;
            }
        }

        return true;
    }
}
