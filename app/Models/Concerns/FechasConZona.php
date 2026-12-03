<?php

namespace App\Models\Concerns;

/**
 * Guarda las fechas con su desfase horario para que PostgreSQL (timestamptz) no las
 * reinterprete: 14:00 en Madrid se guarda como 14:00+01:00, no como 14:00 UTC.
 */
trait FechasConZona
{
    public function getDateFormat(): string
    {
        return 'Y-m-d H:i:sP';
    }
}
