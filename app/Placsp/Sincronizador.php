<?php

namespace App\Placsp;

use App\Models\Sincronizacion;
use App\Models\SincronizacionAvance;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\DB;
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
        $desdeProgramado = $avance
            ? CarbonImmutable::parse($avance->ultimo_avance)->subDays(config('licitaciones.solape_dias'))
            : CarbonImmutable::now()->subDays(config('licitaciones.dias_iniciales'));
        $desde = $desdeForzado ?? $desdeProgramado;
        // Una recarga desde otro fichero o desde una fecha posterior a la que usaría la
        // ejecución diaria no demuestra que se haya cubierto su ventana: no mueve el avance.
        $puedeAvanzar = $urlInicio === null && $desde->lte($desdeProgramado);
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

                foreach ($pagina->lotesPorEntrada() as $idOriginal => [$lotes, $actualizado]) {
                    if ($actualizado->gte($desde)) {
                        $contadores['anulados'] += $this->registrador->anularLotesAusentes($idOriginal, $lotes, $actualizado);
                    }
                }

                foreach ($pagina->anulaciones as $a) {
                    if ($a['when']->gte($desde)) {
                        $contadores['anulados'] += $this->registrador->anular($a['ref'], $a['when']);
                    }
                }

                if ($pagina->masReciente && (! $masReciente || $pagina->masReciente->gt($masReciente))) {
                    $masReciente = $pagina->masReciente;
                }

                // Una página vacía no demuestra nada: se sigue su enlace "next" si lo tiene.
                if ($pagina->masAntigua !== null && $pagina->masAntigua->lt($desde)) {
                    $ventanaCubierta = true;
                    break;
                }

                $efectiva = $this->cliente->urlEfectiva ?? $url;
                $visitadas[$efectiva] = true;
                $url = $pagina->siguiente === null ? null : $this->siguienteUrl($pagina->siguiente, $efectiva);
                if ($url !== null && isset($visitadas[$url])) {
                    throw new FuenteNoDisponible("Paginación circular: {$url} ya se había leído; el avance no se mueve.");
                }
            }

            // Sin más páginas también significa que hemos leído todo lo disponible.
            $ventanaCubierta = $ventanaCubierta || $url === null;

            // Una fecha futura en el feed no puede adelantar el avance más allá de ahora.
            if ($masReciente && $masReciente->gt(CarbonImmutable::now())) {
                $masReciente = CarbonImmutable::now();
            }

            // Avance y estado de la ejecución se guardan juntos. El avance solo crece:
            // se relee bajo bloqueo por si otro proceso lo movió mientras tanto.
            DB::transaction(function () use ($sync, $contadores, $masReciente, $ventanaCubierta, $puedeAvanzar) {
                if ($ventanaCubierta && $puedeAvanzar && $masReciente) {
                    // Upsert condicional: crea la fila o la adelanta, nunca la retrasa
                    // (también si dos primeras ejecuciones compiten por crearla).
                    $ts = $masReciente->utc()->format('Y-m-d H:i:s.uP');
                    DB::statement(
                        'insert into sincronizacion_avances (fuente, ultimo_avance, created_at, updated_at) values (?, ?, now(), now())
                         on conflict (fuente) do update set ultimo_avance = excluded.ultimo_avance, updated_at = now()
                         where sincronizacion_avances.ultimo_avance < excluded.ultimo_avance',
                        [self::FUENTE, $ts]
                    );
                }
                $actual = SincronizacionAvance::where('fuente', self::FUENTE)->first();
                $nuevoAvance = $actual ? CarbonImmutable::parse($actual->ultimo_avance) : null;

                $sync->update($contadores + [
                    'estado' => 'ok',
                    'avance' => $nuevoAvance,
                    'finalizada_at' => now(),
                ]);
            });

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

    /**
     * Resuelve el enlace "next" contra la página actual y solo admite hosts de la PLACSP:
     * el contenido del feed no puede hacer que leamos ficheros locales ni otras URL.
     */
    private function siguienteUrl(string $href, string $actual): string
    {
        if (! preg_match('#^https?://#i', $actual) && ! preg_match('#^https?://#i', $href)) {
            throw new FuenteNoDisponible("Enlace next relativo ({$href}) en un fichero local: no se puede resolver.");
        }

        // Resolución RFC 3986 (rutas relativas, solo consulta, //host...).
        $url = preg_match('#^https?://#i', $actual)
            ? (string) UriResolver::resolve(new Uri($actual), new Uri($href))
            : $href;

        if (! $this->cliente->permitida($url)) {
            throw new FuenteNoDisponible("Enlace next no permitido: {$url}");
        }

        return $url;
    }
}
