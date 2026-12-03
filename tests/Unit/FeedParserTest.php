<?php

namespace Tests\Unit;

use App\Placsp\FeedParser;
use App\Placsp\FuenteNoDisponible;
use PHPUnit\Framework\TestCase;

class FeedParserTest extends TestCase
{
    public function test_lee_un_extracto_real_del_feed_de_perfiles_alojados(): void
    {
        $pagina = (new FeedParser)->parse(file_get_contents(__DIR__.'/../Fixtures/placsp_muestra_real.atom'));

        $this->assertSame(3, $pagina->entradas);
        $this->assertSame(5, count($pagina->registros)); // 1 + 3 lotes + 1
        $this->assertStringEndsWith('Completo3_20261130_201526.atom', $pagina->siguiente);
        $this->assertSame('2026-11-30T19:55:35+01:00', $pagina->masAntigua->toIso8601String());

        $xirivella = $pagina->registros[0];
        $this->assertSame('3038056Y', $xirivella['numero']);
        $this->assertSame('RES', $xirivella['estado']);
        $this->assertSame('30989340142694', $xirivella['organo']['id_plataforma']);
        $this->assertSame(['10029.15', '12135.27', '10029.15'], [$xirivella['importe_sin_iva'], $xirivella['importe_con_iva'], $xirivella['valor_estimado']]);
        $this->assertSame('', $xirivella['lote']);
        $this->assertNull($xirivella['fecha_cierre']);

        $lote1 = $pagina->registros[1];
        $this->assertSame('2026/00088S', $lote1['numero']);
        $this->assertSame('1', $lote1['lote']);
        $this->assertSame('122473.52', $lote1['importe_sin_iva']);
        $this->assertSame('148192.95', $lote1['importe_con_iva']);
        $this->assertNull($lote1['valor_estimado']);
        $this->assertSame('45259000', $lote1['cpvs'][0]);
        $this->assertSame('2026-12-15T09:00:00+01:00', $lote1['fecha_cierre']);
        $this->assertSame('2026-11-30', $lote1['fecha_primera_publicacion']);

        $sanFernando = $pagina->registros[4];
        $this->assertSame('SC 70/2026', $sanFernando['numero']);
        $this->assertSame('393727.91', $sanFernando['importe_sin_iva']);
        $this->assertSame('2026-11-11', $sanFernando['fecha_primera_publicacion']);
    }

    public function test_un_feed_en_otro_espacio_de_nombres_no_es_valido(): void
    {
        $this->expectException(FuenteNoDisponible::class);
        (new FeedParser)->parse('<feed xmlns="urn:not-atom"/>');
    }

    public function test_html_o_respuesta_vacia_lanzan_fuente_no_disponible(): void
    {
        $this->expectException(FuenteNoDisponible::class);
        (new FeedParser)->parse('<html><body>Error</body></html>');
    }
}
