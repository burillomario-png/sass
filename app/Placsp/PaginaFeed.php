<?php

namespace App\Placsp;

use Carbon\CarbonImmutable;

final class PaginaFeed
{
    /**
     * @param  list<array<string,mixed>>  $registros  un registro por expediente+lote, ya normalizado
     * @param  list<array{ref:string, when:CarbonImmutable}>  $anulaciones
     */
    public function __construct(
        public readonly ?string $siguiente,
        public readonly array $registros,
        public readonly array $anulaciones,
        public readonly int $entradas,
        public readonly ?CarbonImmutable $masAntigua,
        public readonly ?CarbonImmutable $masReciente,
    ) {}

    /**
     * Lotes publicados en cada entrada (vacío si ya no tiene lotes), para anular los que desaparecen.
     *
     * @return array<string, array{0: list<string>, 1: CarbonImmutable}>
     */
    public function lotesPorEntrada(): array
    {
        $out = [];
        foreach ($this->registros as $r) {
            // Una entrada sin lotes también cuenta: su lista vacía anula los lotes anteriores.
            $id = $r['id_original'];
            if (! isset($out[$id]) || $r['actualizado_en_fuente']->gt($out[$id][1])) {
                $out[$id] = [[], $r['actualizado_en_fuente']];
            }
            if ($r['lote'] !== '' && $r['actualizado_en_fuente']->eq($out[$id][1])) {
                $out[$id][0][] = $r['lote'];
            }
        }

        return $out;
    }
}
