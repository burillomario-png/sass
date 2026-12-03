<?php

namespace App\Placsp;

use App\Models\Sincronizacion;
use App\Models\SincronizacionAvance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Recorre el feed de perfiles alojados desde la página más reciente hacia atrás
 * (enlaces rel="next") hasta cubrir la ventana [último avance - solape, ahora].
 *
 * El avance solo se mueve si la ejecución termina bien. Si la fuente falla,
 * la ejecución queda en estado "error" con el motivo: no se confunde con "0 licitaciones".
 */
class Sincronizador
{
    public const FUENTE = 'placsp_perfiles';

    public function __construct(
        private readonly ClientePlacsp $cliente,
        private readonly FeedParser $parser,
        private readonly Registrador $registrador,
    ) {}

    public function ejecutar(?CarbonImmutable $desdeForzado = null, ?int $maxPaginas = null, ?string $urlInicio = null): Sincronizacion
    {
        $avance = SincronizacionAvance::where('fuente', self::FUENTE)->first();
        $desde = $desdeForzado ?? ($avance
            ? CarbonImmutable::parse($avance->ultimo_avance)->subDays(config('licitaciones.solape_dias'))
            : CarbonImmutable::now()->subDays(config('licitaciones.dias_iniciales')));
        $maxPaginas ??= config('licitaciones.max_paginas');

        $sync = Sincronizacion::create([
            'fuente' => self::FUENTE,
            'estado' => 'en_curso',
            'iniciada_at' => now(),
            'desde' => $desde,
        ]);

        Log::info('licitaciones:sincronizar iniciada', ['fuente' => self::FUENTE, 'desde' => $desde->toIso8601String(), 'id' => $sync->id]);

        $contadores = ['nuevos' => 0, 'modificados' => 0, 'sin_cambios' => 0, 'anulados' => 0, 'entradas' => 0, 'paginas' => 0];
        $masReciente = null;

        try {
            $url = $urlInicio ?? config('licitaciones.placsp.perfiles_url');
            $visitadas = [];
            $ventanaCubierta = false;

            while ($url !== null) {
                if ($contadores['paginas'] >= $maxPaginas) {
                    throw new FuenteNoDisponible("Se alcanzó el máximo de {$maxPaginas} páginas sin llegar a {$desde->toIso8601String()}; el avance no se mueve.");
                }
                $visitadas[$url] = true;

                $pagina = $this->parser->parse($this->cliente->descargar($url));
                $contadores['paginas']++;

                foreach ($pagina->registros as $r) {
                    if ($r['actualizado_en_fuente']->lt($desde)) {
                        continue;
                    }
                    $contadores['entradas']++;
                    $res = $this->registrador->guardar($r, self::FUENTE);
                    $contadores[match ($res) {
                        Registrador::NUEVO => 'nuevos',
                        Registrador::MODIFICADO => 'modificados',
                        default => 'sin_cambios',
                    }]++;
                }

                foreach ($pagina->anulaciones as $a) {
                    if ($a['when']->gte($desde)) {
                        $contadores['anulados'] += $this->registrador->anular($a['ref'], $a['when']);
                    }
                }

                if ($pagina->masReciente && (! $masReciente || $pagina->masReciente->gt($masReciente))) {
                    $masReciente = $pagina->masReciente;
                }

                if ($pagina->masAntigua === null || $pagina->masAntigua->lt($desde)) {
                    $ventanaCubierta = true;
                    break;
                }

                $url = $pagina->siguiente;
                if ($url !== null && isset($visitadas[$url])) {
                    break; // enlace circular: no hay más páginas reales
                }
            }

            // Sin más páginas también significa que hemos leído todo lo disponible.
            $ventanaCubierta = $ventanaCubierta || $url === null || isset($visitadas[$url]);

            $nuevoAvance = $masReciente;
            if ($avance && (! $nuevoAvance || $nuevoAvance->lt($avance->ultimo_avance))) {
                $nuevoAvance = CarbonImmutable::parse($avance->ultimo_avance);
            }
            if ($ventanaCubierta && $nuevoAvance) {
                SincronizacionAvance::updateOrCreate(['fuente' => self::FUENTE], ['ultimo_avance' => $nuevoAvance]);
            }

            $sync->update($contadores + [
                'estado' => 'ok',
                'avance' => $nuevoAvance,
                'finalizada_at' => now(),
            ]);

            Log::info('licitaciones:sincronizar correcta', ['id' => $sync->id] + $contadores);
        } catch (Throwable $e) {
            $sync->update($contadores + [
                'estado' => 'error',
                'error' => mb_substr($e->getMessage(), 0, 2000),
                'finalizada_at' => now(),
            ]);

            Log::error('licitaciones:sincronizar FALLIDA: no se pudo consultar la fuente (no significa que no haya licitaciones)', [
                'id' => $sync->id,
                'fuente' => self::FUENTE,
                'error' => $e->getMessage(),
            ] + $contadores);
        }

        return $sync->refresh();
    }
}
