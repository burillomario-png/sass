<?php

namespace App\Placsp;

use App\Models\Expediente;
use App\Models\Organo;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Guarda registros normalizados de forma idempotente:
 * - el expediente se identifica por órgano + número + lote;
 * - si el contenido no cambia, no se toca nada;
 * - si cambia, se guarda una nueva versión;
 * - información más antigua que la guardada se ignora (el feed puede repetir entradas).
 */
class Registrador
{
    public const NUEVO = 'nuevo';

    public const MODIFICADO = 'modificado';

    public const SIN_CAMBIOS = 'sin_cambios';

    /** @param array<string,mixed> $r */
    public function guardar(array $r, string $fuente): string
    {
        return DB::transaction(function () use ($r, $fuente) {
            $organo = $this->organo($r['organo']);

            /** @var Expediente|null $exp */
            $exp = Expediente::query()
                ->where('organo_id', $organo->id)
                ->where('numero', $r['numero'])
                ->where('lote', $r['lote'])
                ->lockForUpdate()
                ->first();

            /** @var CarbonImmutable $actualizado */
            $actualizado = $r['actualizado_en_fuente'];

            if ($exp && $actualizado->lt($exp->actualizado_en_fuente)) {
                return self::SIN_CAMBIOS;
            }
            // Si ya guardamos una versión más reciente de la misma entrada (por ejemplo, ya sin
            // este lote), esta foto antigua no puede crear ni reactivar lotes.
            $masNueva = Expediente::query()
                ->where('id_original', $r['id_original'])
                ->where('actualizado_en_fuente', '>', $actualizado->utc()->format('Y-m-d H:i:s.uP'))
                ->exists();
            if ($masNueva) {
                return self::SIN_CAMBIOS;
            }
            // Una anulación posterior manda: solo una actualización más reciente la revierte.
            if ($exp?->anulado_at && $actualizado->lte($exp->anulado_at)) {
                return self::SIN_CAMBIOS;
            }

            $primera = $r['fecha_primera_publicacion'];
            if ($exp?->fecha_primera_publicacion) {
                $guardada = $exp->fecha_primera_publicacion->toDateString();
                $primera = ($primera === null || $guardada < $primera) ? $guardada : $primera;
            }

            $datos = [
                'organo' => $r['organo'],
                'numero' => $r['numero'],
                'lote' => $r['lote'],
                'enlace' => $r['enlace'],
                'titulo' => $r['titulo'],
                'titulo_lote' => $r['titulo_lote'],
                'estado' => $r['estado'],
                'cpvs' => $r['cpvs'],
                'fecha_primera_publicacion' => $primera,
                'fecha_cierre' => $r['fecha_cierre'],
                'importe_sin_iva' => $r['importe_sin_iva'],
                'importe_con_iva' => $r['importe_con_iva'],
                'valor_estimado' => $r['valor_estimado'],
            ];
            $hash = hash('sha256', json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            // Un registro anulado que reaparece (aunque sea idéntico) pasa por la ruta normal y se reactiva.
            if ($exp && $exp->hash === $hash && $exp->anulado_at === null) {
                if ($actualizado->gt($exp->actualizado_en_fuente)) {
                    $exp->forceFill(['actualizado_en_fuente' => $actualizado])->saveQuietly();
                }

                return self::SIN_CAMBIOS;
            }

            $columnas = [
                'organo_id' => $organo->id,
                'numero' => $r['numero'],
                'lote' => $r['lote'],
                'fuente' => $fuente,
                'id_original' => $r['id_original'],
                'enlace' => $r['enlace'],
                'titulo' => $r['titulo'],
                'titulo_lote' => $r['titulo_lote'],
                'estado' => $r['estado'],
                'cpv' => $r['cpvs'][0] ?? null,
                'cpvs' => $r['cpvs'],
                'fecha_primera_publicacion' => $primera,
                'fecha_cierre' => $r['fecha_cierre'],
                'importe_sin_iva' => $r['importe_sin_iva'],
                'importe_con_iva' => $r['importe_con_iva'],
                'valor_estimado' => $r['valor_estimado'],
                'hash' => $hash,
                'actualizado_en_fuente' => $actualizado,
                'anulado_at' => null,
            ];

            $resultado = $exp ? self::MODIFICADO : self::NUEVO;
            $exp ??= new Expediente;
            $exp->fill($columnas);
            $exp->version = $resultado === self::NUEVO ? 1 : $exp->version + 1;
            $exp->save();

            $exp->versiones()->create([
                'version' => $exp->version,
                'hash' => $hash,
                'datos' => $datos + ['id_original' => $r['id_original']],
                'actualizado_en_fuente' => $actualizado,
            ]);

            return $resultado;
        });
    }

    /** Marca como anulados los expedientes de una entrada borrada del feed. Devuelve cuántos. */
    public function anular(string $idOriginal, CarbonImmutable $cuando): int
    {
        return $this->marcarAnulados(
            Expediente::query()->where('id_original', $idOriginal),
            $cuando,
            incluyeIgual: true,
        );
    }

    /**
     * Si una versión más reciente de la entrada publica menos lotes, los lotes que ya
     * no aparecen se marcan como anulados (no se borran: se conserva su historial).
     *
     * @param  list<string>  $lotesPresentes
     */
    public function anularLotesAusentes(string $idOriginal, array $lotesPresentes, CarbonImmutable $actualizado): int
    {
        $q = Expediente::query()->where('id_original', $idOriginal)->where('lote', '!=', '');
        if ($lotesPresentes !== []) {
            $q->whereNotIn('lote', $lotesPresentes);
        }

        return $this->marcarAnulados($q, $actualizado, incluyeIgual: false);
    }

    /**
     * Anula (o adelanta la fecha de anulación de) los registros cuya información es anterior
     * a $cuando. La fecha de anulación solo avanza: una anulación más antigua no la retrasa.
     * Las fechas se pasan como texto con microsegundos y zona para no perder precisión.
     */
    private function marcarAnulados(Builder $q, CarbonImmutable $cuando, bool $incluyeIgual): int
    {
        $ts = $cuando->utc()->format('Y-m-d H:i:s.uP');

        return $q
            ->where('actualizado_en_fuente', $incluyeIgual ? '<=' : '<', $ts)
            ->where(fn ($w) => $w->whereNull('anulado_at')->orWhere('anulado_at', '<', $ts))
            ->update(['anulado_at' => $ts, 'updated_at' => now()->format('Y-m-d H:i:s.uP')]);
    }

    /** @param array{id_plataforma:?string,dir3:?string,nif:?string,nombre:string} $o */
    private function organo(array $o): Organo
    {
        $clave = match (true) {
            ! empty($o['id_plataforma']) => 'PLATAFORMA:'.$o['id_plataforma'],
            ! empty($o['dir3']) => 'DIR3:'.$o['dir3'],
            ! empty($o['nif']) => 'NIF:'.$o['nif'],
            default => 'NOMBRE:'.mb_strtolower(trim($o['nombre'])),
        };

        $organo = Organo::firstOrCreate(['clave' => $clave], [
            'id_plataforma' => $o['id_plataforma'],
            'dir3' => $o['dir3'],
            'nif' => $o['nif'],
            'nombre' => $o['nombre'],
        ]);

        if ($organo->nombre !== $o['nombre']) {
            $organo->update(['nombre' => $o['nombre']]);
        }

        return $organo;
    }
}
