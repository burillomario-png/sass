<?php

namespace App\Avisos;

use App\Mail\AvisosLicitaciones;
use App\Models\Aviso;
use App\Models\Cliente;
use App\Models\Expediente;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Genera avisos por cliente y evento y los envía en un único correo por cliente.
 *
 * Idempotente: la restricción única (cliente, expediente, evento) impide crear dos veces
 * el mismo aviso, y solo se envían los avisos sin "enviado_at". Si el envío falla,
 * quedan pendientes para la siguiente ejecución.
 */
class Notificador
{
    /** @return array{creados:int, enviados:int} */
    public function procesar(): array
    {
        $creados = $this->generar();
        $enviados = $this->enviarPendientes();

        return ['creados' => $creados, 'enviados' => $enviados];
    }

    public function generar(): int
    {
        $clientes = Cliente::query()->where('activo', true)
            ->with(['filtros' => fn ($q) => $q->where('activo', true)])
            ->get()
            ->filter(fn (Cliente $c) => $c->filtros->isNotEmpty());

        if ($clientes->isEmpty()) {
            return 0;
        }

        $creados = 0;

        Expediente::query()
            ->whereNull('anulado_at')
            ->where('estado', 'PUB')
            ->where(fn ($q) => $q->whereNull('fecha_cierre')->orWhere('fecha_cierre', '>', now()))
            ->orderBy('id')
            ->chunkById(500, function ($expedientes) use ($clientes, &$creados) {
                foreach ($clientes as $cliente) {
                    $ultimas = Aviso::query()
                        ->where('cliente_id', $cliente->id)
                        ->whereIn('expediente_id', $expedientes->pluck('id'))
                        ->groupBy('expediente_id')
                        ->selectRaw('expediente_id, max(version) as ultima')
                        ->pluck('ultima', 'expediente_id');

                    foreach ($expedientes as $exp) {
                        $filtro = $cliente->filtros->first(fn ($f) => $f->cumple($exp));
                        if (! $filtro) {
                            continue;
                        }

                        $ultima = $ultimas[$exp->id] ?? null;
                        if ($ultima !== null && (int) $ultima >= $exp->version) {
                            continue;
                        }
                        $evento = $ultima === null ? 'nueva' : 'modificada:v'.$exp->version;

                        $creados += Aviso::query()->insertOrIgnore([
                            'cliente_id' => $cliente->id,
                            'expediente_id' => $exp->id,
                            'filtro_id' => $filtro->id,
                            'evento' => $evento,
                            'version' => $exp->version,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                }
            });

        return $creados;
    }

    public function enviarPendientes(): int
    {
        // Bloqueo propio y recién adquirido para la fase de envío (corta). Así, aunque el
        // bloqueo largo del comando caducase en una importación muy lenta, dos procesos
        // nunca envían los mismos avisos a la vez.
        $lock = Cache::lock('licitaciones:enviar-avisos', 30 * 60);
        if (! $lock->get()) {
            Log::warning('Otro proceso está enviando avisos; este no envía nada.');

            return 0;
        }

        try {
            return $this->enviarConBloqueo();
        } finally {
            $lock->release();
        }
    }

    private function enviarConBloqueo(): int
    {
        $enviados = 0;

        // Se revalida en el momento del envío: si el expediente se anuló, cerró o dejó de estar
        // publicado, o el cliente está inactivo, el aviso no se envía (queda sin marcar).
        $porCliente = Aviso::query()->whereNull('enviado_at')
            ->whereHas('cliente', fn ($q) => $q->where('activo', true))
            ->whereHas('expediente', fn ($q) => $q->whereNull('anulado_at')
                ->where('estado', 'PUB')
                ->where(fn ($q) => $q->whereNull('fecha_cierre')->orWhere('fecha_cierre', '>', now())))
            ->with(['expediente.organo', 'cliente.filtros' => fn ($q) => $q->where('activo', true)])
            ->orderBy('id')
            ->get()
            // El expediente debe seguir cumpliendo algún filtro activo del cliente (pudo cambiar).
            ->filter(fn (Aviso $a) => $a->cliente->filtros->contains(fn ($f) => $f->cumple($a->expediente)))
            ->groupBy('cliente_id');

        foreach ($porCliente as $avisos) {
            $cliente = $avisos->first()->cliente;
            try {
                Mail::to($cliente->email)->send(new AvisosLicitaciones($cliente, $avisos));
                Aviso::query()->whereIn('id', $avisos->pluck('id'))->update(['enviado_at' => now()]);
                $enviados += $avisos->count();
            } catch (Throwable $e) {
                Log::error('No se pudo enviar el correo de avisos; quedan pendientes', [
                    'cliente_id' => $cliente->id,
                    'avisos' => $avisos->count(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $enviados;
    }
}
