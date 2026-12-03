<?php

namespace App\Placsp;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Descarga páginas del feed. Cualquier fallo se convierte en FuenteNoDisponible. */
class ClientePlacsp
{
    /** URL efectiva de la última descarga (tras redirecciones), base para resolver enlaces relativos. */
    public ?string $urlEfectiva = null;

    public function descargar(string $url): string
    {
        $this->urlEfectiva = $url;
        // Ficheros locales (recargas manuales o pruebas con un volcado del feed).
        if (! preg_match('#^https?://#i', $url)) {
            $contenido = is_readable($url) ? file_get_contents($url) : false;
            if ($contenido === false) {
                throw new FuenteNoDisponible("No se pudo leer el fichero {$url}");
            }

            return $contenido;
        }

        // Las redirecciones se siguen a mano para validar cada salto contra la lista de hosts.
        $origen = $url;
        for ($saltos = 0; ; $saltos++) {
            if (! $this->permitida($url)) {
                throw new FuenteNoDisponible("URL no permitida (solo https a hosts de la PLACSP): {$url}");
            }
            try {
                $resp = Http::withHeaders(['Accept' => 'application/atom+xml, application/xml'])
                    ->withUserAgent('LicitacionesSync/1.0')
                    ->withoutRedirecting()
                    ->timeout(config('licitaciones.placsp.timeout'))
                    ->retry(config('licitaciones.placsp.reintentos'), 2000, throw: false)
                    ->get($url);
            } catch (ConnectionException $e) {
                throw new FuenteNoDisponible("No se pudo conectar con la PLACSP ({$url}): {$e->getMessage()}", 0, $e);
            }

            if (! $resp->redirect()) {
                break;
            }
            if ($saltos >= 5 || ! $resp->header('Location')) {
                throw new FuenteNoDisponible("Demasiadas redirecciones o redirección sin destino desde {$origen}");
            }
            $url = (string) UriResolver::resolve(new Uri($url), new Uri($resp->header('Location')));
        }
        $this->urlEfectiva = $url;

        if ($resp->status() !== 200) {
            throw new FuenteNoDisponible("La PLACSP respondió HTTP {$resp->status()} para {$url}");
        }

        $body = $resp->body();
        if (trim($body) === '') {
            throw new FuenteNoDisponible("La PLACSP devolvió una respuesta vacía para {$url}");
        }

        return $body;
    }

    /** Solo https y hosts de la PLACSP (config licitaciones.placsp.hosts_permitidos). */
    public function permitida(string $url): bool
    {
        // URLs ambiguas (barras invertidas, credenciales, espacios o caracteres de control) se
        // rechazan: un navegador podría interpretar otro host distinto del que ve parse_url().
        if (preg_match('/[\\\\\s\x00-\x1f\x7f]/', $url) || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null || str_contains((string) parse_url($url, PHP_URL_HOST), '@')) {
            return false;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $scheme === 'https' && in_array($host, config('licitaciones.placsp.hosts_permitidos'), true);
    }
}
