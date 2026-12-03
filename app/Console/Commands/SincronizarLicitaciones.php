<?php

namespace App\Console\Commands;

use App\Avisos\Notificador;
use App\Placsp\Sincronizador;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

#[Signature('licitaciones:sincronizar
    {--desde= : Fecha/hora desde la que releer (ignora el último avance), p. ej. 2026-11-25}
    {--max-paginas= : Máximo de páginas del feed a recorrer}
    {--url= : URL (o ruta local) de la primera página, para pruebas o recargas}
    {--sin-avisos : Solo importa, no genera ni envía avisos}')]
#[Description('Importa las licitaciones de los perfiles alojados en la PLACSP y envía los avisos')]
class SincronizarLicitaciones extends Command
{
    public function handle(Sincronizador $sincronizador, Notificador $notificador): int
    {
        // Un único proceso a la vez, tanto programado como manual: evita importar en paralelo
        // y que dos ejecuciones envíen el mismo aviso antes de marcarlo como enviado.
        $lock = Cache::lock('licitaciones:sincronizar', 3 * 3600);
        if (! $lock->get()) {
            $this->error('Ya hay una sincronización en curso; no se lanza otra.');

            return self::FAILURE;
        }

        try {
            return $this->ejecutar($sincronizador, $notificador);
        } finally {
            $lock->release();
        }
    }

    private function ejecutar(Sincronizador $sincronizador, Notificador $notificador): int
    {
        $desde = $this->option('desde') ? CarbonImmutable::parse($this->option('desde'), config('licitaciones.zona_horaria')) : null;
        $max = $this->option('max-paginas') !== null ? (int) $this->option('max-paginas') : null;

        $sync = $sincronizador->ejecutar($desde, $max, $this->option('url'));

        $this->table(
            ['Estado', 'Desde', 'Páginas', 'Entradas', 'Nuevos', 'Modificados', 'Sin cambios', 'Anulados'],
            [[$sync->estado, $sync->desde?->timezone(config('licitaciones.zona_horaria'))->toDateTimeString(), $sync->paginas, $sync->entradas, $sync->nuevos, $sync->modificados, $sync->sin_cambios, $sync->anulados]]
        );

        if ($sync->estado !== 'ok') {
            $this->error('No se pudo consultar la fuente (esto NO significa que no haya licitaciones): '.$sync->error);

            return self::FAILURE;
        }

        if (! $this->option('sin-avisos')) {
            $r = $notificador->procesar();
            $sync->update(['avisos' => $r['creados']]);
            $this->info("Avisos nuevos: {$r['creados']} · enviados: {$r['enviados']}");
        }

        return self::SUCCESS;
    }
}
