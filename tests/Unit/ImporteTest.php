<?php

namespace Tests\Unit;

use App\Support\Importe;
use PHPUnit\Framework\TestCase;

class ImporteTest extends TestCase
{
    public function test_normaliza_formatos(): void
    {
        $this->assertSame('57953.80', Importe::normalizar('57953.8'));
        $this->assertSame('57953.80', Importe::normalizar('57.953,80'));
        $this->assertSame('28181.76', Importe::normalizar('28181.76'));
        $this->assertSame('100.01', Importe::normalizar('100.005'));
        $this->assertNull(Importe::normalizar(''));
        $this->assertNull(Importe::normalizar(null));
    }

    public function test_centimos(): void
    {
        $this->assertSame(5795380, Importe::aCentimos('57953.80'));
        $this->assertSame(7012410, Importe::aCentimos('70124.10'));
        $this->assertTrue(Importe::aCentimos('69999.99') < Importe::aCentimos('70000'));
    }
}
