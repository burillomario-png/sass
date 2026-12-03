<?php

namespace App\Console\Commands;

use App\Models\Sincronizacion;
use App\Models\SincronizacionAvance;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('licitaciones:estado {--n=10 : Número de ejecuciones a mostrar}')]
#[Description('Muestra las últimas ejecuciones y el último avance correcto (para comprobar las ejecuciones diarias)')]
class EstadoLicitaciones extends Command
{
    public function handle(): int
    {
        $tz = config('licitaciones.zona_horaria');

        foreach (SincronizacionAvance::all() as $a) {
            $this->line("Último avance correcto [{$a->fuente}]: ".$a->ultimo_avance->timezone($tz)->toDateTimeString());
        }

        $this->table(
            ['#', 'Iniciada', 'Estado', 'Págs', 'Entradas', 'Nuevos', 'Modif.', 'Avisos', 'Error'],
            Sincronizacion::query()->latest('iniciada_at')->limit((int) $this->option('n'))->get()
                ->map(fn ($s) => [
                    $s->id, $s->iniciada_at->timezone($tz)->toDateTimeString(), $s->estado, $s->paginas,
                    $s->entradas, $s->nuevos, $s->modificados, $s->avisos, mb_strimwidth((string) $s->error, 0, 60, '…'),
                ])->all()
        );

        return self::SUCCESS;
    }
}
