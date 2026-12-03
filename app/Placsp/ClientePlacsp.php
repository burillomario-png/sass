<?php

namespace App\Placsp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Descarga páginas del feed. Cualquier fallo se convierte en FuenteNoDisponible. */
class ClientePlacsp
{
    public function descargar(string $url): string
    {
        // Ficheros locales (recargas manuales o pruebas con un volcado del feed).
        if (! preg_match('#^https?://#i', $url)) {
            $contenido = is_readable($url) ? file_get_contents($url) : false;
            if ($contenido === false) {
                throw new FuenteNoDisponible("No se pudo leer el fichero {$url}");
            }

            return $contenido;
        }

        try {
            $resp = Http::withHeaders(['Accept' => 'application/atom+xml, application/xml'])
                ->withUserAgent('LicitacionesSync/1.0')
                ->timeout(config('licitaciones.placsp.timeout'))
                ->retry(config('licitaciones.placsp.reintentos'), 2000, throw: false)
                ->get($url);
        } catch (ConnectionException $e) {
            throw new FuenteNoDisponible("No se pudo conectar con la PLACSP ({$url}): {$e->getMessage()}", 0, $e);
        }

        if ($resp->status() !== 200) {
            throw new FuenteNoDisponible("La PLACSP respondió HTTP {$resp->status()} para {$url}");
        }

        $body = $resp->body();
        if (trim($body) === '') {
            throw new FuenteNoDisponible("La PLACSP devolvió una respuesta vacía para {$url}");
        }

        return $body;
    }
}
