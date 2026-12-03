<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Importes en euros tratados como enteros de céntimos para que las comparaciones
 * de límites (p. ej. < 70.000,00 €) no dependan de errores de coma flotante.
 */
final class Importe
{
    /** Normaliza "57953.8", "57953.80" o "57.953,80" a "57953.80". */
    public static function normalizar(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $v = trim($valor);
        if ($v === '') {
            return null;
        }
        if (str_contains($v, ',')) {
            $v = str_replace(['.', ','], ['', '.'], $v);
        }
        if (! preg_match('/^-?\d+(\.\d+)?$/', $v)) {
            throw new InvalidArgumentException("Importe no válido: {$valor}");
        }

        return self::desdeCentimos(self::aCentimos($v));
    }

    public static function aCentimos(string $valor): int
    {
        $neg = str_starts_with($valor, '-');
        $v = ltrim($valor, '-');
        [$ent, $dec] = array_pad(explode('.', $v, 2), 2, '');
        $dec = str_pad($dec, 3, '0');
        $cent = ((int) $ent) * 100 + (int) substr($dec, 0, 2);
        if ((int) $dec[2] >= 5) {
            $cent++; // redondeo half-up al céntimo
        }

        return $neg ? -$cent : $cent;
    }

    public static function desdeCentimos(int $cent): string
    {
        $neg = $cent < 0;
        $cent = abs($cent);

        return ($neg ? '-' : '').intdiv($cent, 100).'.'.str_pad((string) ($cent % 100), 2, '0', STR_PAD_LEFT);
    }
}
