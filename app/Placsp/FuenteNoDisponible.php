<?php

namespace App\Placsp;

use RuntimeException;

/** La fuente no se pudo consultar. Nunca debe interpretarse como "no hay licitaciones". */
final class FuenteNoDisponible extends RuntimeException {}
