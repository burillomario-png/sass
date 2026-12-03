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
}
