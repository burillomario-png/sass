<?php

namespace Tests\Unit;

use App\Placsp\ClientePlacsp;
use Tests\TestCase;

class ClientePlacspTest extends TestCase
{
    public function test_solo_permite_urls_https_inequivocas_de_la_placsp(): void
    {
        $c = new ClientePlacsp;

        $this->assertTrue($c->permitida('https://contrataciondelestado.es/wps/poc?uri=deeplink:detalle_licitacion&idEvl=abc'));
        $this->assertFalse($c->permitida('http://contrataciondelestado.es/'));
        $this->assertFalse($c->permitida('https://attacker.example\\@contrataciondelestado.es/'));
        $this->assertFalse($c->permitida('https://user@contrataciondelestado.es/'));
        $this->assertFalse($c->permitida('https://contrataciondelestado.es.attacker.example/'));
        $this->assertFalse($c->permitida("https://contrataciondelestado.es/\tx"));
    }
}
