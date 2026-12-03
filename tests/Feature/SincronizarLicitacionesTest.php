<?php

namespace Tests\Feature;

use App\Avisos\Notificador;
use App\Mail\AvisosLicitaciones;
use App\Models\Aviso;
use App\Models\Cliente;
use App\Models\Expediente;
use App\Models\Sincronizacion;
use App\Models\SincronizacionAvance;
use App\Support\Importe;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FeedPlacsp;
use Tests\TestCase;

class SincronizarLicitacionesTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array{0:string,1:int,2?:array<string,string>}> */
    private array $respuestas = [];

    private const PAGINA2 = 'https://contrataciondelestado.es/sindicacion/sindicacion_643/licitacionesPerfilesContratanteCompleto3_20261201_120000.atom';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-03 08:00:00');
        Mail::fake();

        // Un único fake que consulta $this->respuestas, para poder cambiar el feed entre ejecuciones.
        Http::fake(function ($request) {
            $r = $this->respuestas[$request->url()] ?? $this->respuestas['*'] ?? ['no debería pedirse', 500];

            return Http::response($r[0], $r[1], $r[2] ?? []);
        });

        $cliente = Cliente::create(['nombre' => 'Piloto', 'email' => 'piloto@example.com']);
        $cliente->filtros()->create(['nombre' => '< 70.000 € sin IVA', 'importe_max_sin_iva' => '70000.00']);
    }

    private function feed(array $pagina1Extra = [], array $borrados = []): void
    {
        $this->respuestas = [
            FeedPlacsp::URL => [FeedPlacsp::pagina([
                FeedPlacsp::reus(),
                FeedPlacsp::barcelona(),
                FeedPlacsp::entrada([
                    'id' => '30000003', 'updated' => '2026-12-01T19:55:35.630+01:00',
                    'numero' => '2026/00088S', 'organo' => 'Dirección Gerente del CRMF (IMSERSO) Cádiz', 'id_plataforma' => '10000370040801',
                    'titulo' => 'Varios mantenimientos en tres lotes', 'sin_iva' => '139302.52', 'con_iva' => '168556.04', 'estimado' => '139302.52',
                    'cpvs' => ['50000000'], 'cierre' => '2026-12-15 09:00:00', 'publicaciones' => ['2026-11-30'],
                    'lotes' => [
                        ['id' => '1', 'titulo' => 'Mantenimiento general', 'sin_iva' => '122473.52', 'con_iva' => '148192.95', 'cpvs' => ['45259000', '50000000']],
                        ['id' => '2', 'titulo' => 'Ascensores', 'sin_iva' => '6469.78', 'con_iva' => '7828.43', 'cpvs' => ['50750000']],
                        ['id' => '3', 'titulo' => 'Legionela', 'sin_iva' => '10359.22', 'con_iva' => '12534.66'],
                    ],
                ]),
                ...$pagina1Extra,
            ], self::PAGINA2, $borrados), 200],
            self::PAGINA2 => [FeedPlacsp::pagina([
                FeedPlacsp::entrada([
                    'id' => '30000004', 'updated' => '2026-11-30T12:00:00.000+01:00',
                    'numero' => 'OBRA-9', 'organo' => 'Ayuntamiento de Ejemplo', 'dir3' => 'L00000009',
                    'titulo' => 'Obra grande', 'sin_iva' => '150000.00', 'con_iva' => '181500.00', 'estimado' => '150000.00',
                    'cpvs' => ['45000000'], 'cierre' => '2026-12-20 14:00:00', 'publicaciones' => ['2026-11-30'],
                ]),
                FeedPlacsp::entrada([
                    'id' => '29999999', 'updated' => '2026-11-20T12:00:00.000+01:00',
                    'numero' => 'VIEJO-1', 'organo' => 'Ayuntamiento de Ejemplo', 'dir3' => 'L00000009',
                    'titulo' => 'Fuera de la ventana', 'sin_iva' => '1000.00', 'con_iva' => '1210.00',
                ]),
            ], 'https://contrataciondelestado.es/no-debe-pedirse.atom'), 200],
        ];
    }

    public function test_importa_campos_e_importes_por_separado(): void
    {
        $this->feed();
        $this->artisan('licitaciones:sincronizar')->assertSuccessful();

        // 1 Reus + 1 Barcelona + 3 lotes + 1 obra; la entrada de 2026-11-20 queda fuera de la ventana.
        $this->assertSame(6, Expediente::count());
        $this->assertDatabaseMissing('expedientes', ['numero' => 'VIEJO-1']);

        $reus = Expediente::where('numero', 'REUS-2026-001')->firstOrFail();
        $this->assertSame('28181.76', $reus->importe_sin_iva);
        $this->assertSame('34099.93', $reus->importe_con_iva);
        $this->assertSame('28181.76', $reus->valor_estimado);
        $this->assertSame('Ajuntament de Reus', $reus->organo->nombre);
        $this->assertSame('', $reus->lote);
        $this->assertSame('50000000', $reus->cpv);
        $this->assertSame('2026-12-01', $reus->fecha_primera_publicacion->toDateString());
        $this->assertSame('2026-12-15 14:00', $reus->fecha_cierre->timezone('Europe/Madrid')->format('Y-m-d H:i'));
        $this->assertSame('https://contrataciondelestado.es/sindicacion/licitacionesPerfilContratante/30000001', $reus->id_original);
        $this->assertStringContainsString('deeplink:detalle_licitacion', $reus->enlace);

        $bcn = Expediente::where('numero', 'BCN-2026-042')->firstOrFail();
        $this->assertSame('57953.80', $bcn->importe_sin_iva);
        $this->assertSame('70124.10', $bcn->importe_con_iva);
        // Primera publicación = la más antigua de todos los anuncios (anuncio previo).
        $this->assertSame('2026-11-28', $bcn->fecha_primera_publicacion->toDateString());

        $lote2 = Expediente::where('numero', '2026/00088S')->where('lote', '2')->firstOrFail();
        $this->assertSame('6469.78', $lote2->importe_sin_iva);
        $this->assertSame('7828.43', $lote2->importe_con_iva);
        $this->assertNull($lote2->valor_estimado, 'el valor estimado del expediente no se atribuye a un lote');
        $this->assertSame(['50750000'], $lote2->cpvs);
        $lote3 = Expediente::where('numero', '2026/00088S')->where('lote', '3')->firstOrFail();
        $this->assertSame(['50000000'], $lote3->cpvs, 'sin CPV propio, el lote hereda el del expediente');

        $sync = Sincronizacion::sole();
        $this->assertSame('ok', $sync->estado);
        $this->assertSame(2, $sync->paginas);
        $this->assertSame(6, $sync->nuevos);
        $this->assertSame('2026-12-02 10:00:00', SincronizacionAvance::sole()->ultimo_avance->timezone('Europe/Madrid')->toDateTimeString());
    }

    public function test_importar_dos_veces_no_duplica_expedientes_ni_avisos(): void
    {
        $this->feed();

        $this->artisan('licitaciones:sincronizar')->assertSuccessful();
        $avisos = Aviso::count();
        $expedientes = Expediente::count();
        Mail::assertSent(AvisosLicitaciones::class, 1);

        $this->artisan('licitaciones:sincronizar')->assertSuccessful();

        $this->assertSame($expedientes, Expediente::count());
        $this->assertSame($avisos, Aviso::count(), 'la segunda ejecución no debe crear avisos');
        $this->assertSame(0, Sincronizacion::latest('id')->first()->avisos);
        $this->assertSame(0, Sincronizacion::latest('id')->first()->nuevos);
        $this->assertSame(0, Sincronizacion::latest('id')->first()->modificados);
        $this->assertDatabaseCount('expediente_versiones', $expedientes);
        Mail::assertSent(AvisosLicitaciones::class, 1); // sigue habiendo un solo correo
    }

    public function test_filtro_sin_iva_reus_y_barcelona_entran_y_los_grandes_no(): void
    {
        $this->feed();
        $this->artisan('licitaciones:sincronizar')->assertSuccessful();

        $avisados = Aviso::with('expediente')->get()->map(fn ($a) => $a->expediente->numero.'#'.$a->expediente->lote)->sort()->values()->all();

        // Barcelona entra: 57.953,80 € sin IVA < 70.000 €, aunque con IVA sean 70.124,10 €.
        $this->assertSame(['2026/00088S#2', '2026/00088S#3', 'BCN-2026-042#', 'REUS-2026-001#'], $avisados);

        Mail::assertSent(AvisosLicitaciones::class, fn ($m) => $m->hasTo('piloto@example.com') && $m->avisos->count() === 4);
    }

    public function test_un_filtro_con_iva_dejaria_fuera_a_barcelona(): void
    {
        // Comprobación del límite: si comparásemos con IVA, Barcelona (70.124,10 €) no entraría.
        $this->feed();
        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();
        $bcn = Expediente::where('numero', 'BCN-2026-042')->firstOrFail();

        $this->assertTrue(Cliente::first()->filtros->first()->cumple($bcn));
        $this->assertTrue(bccomp_like($bcn->importe_con_iva, '70000.00') > 0);
    }

    public function test_cambio_en_el_anuncio_crea_version_y_un_solo_aviso_de_modificacion(): void
    {
        $this->feed();
        $this->artisan('licitaciones:sincronizar')->assertSuccessful();

        $this->respuestas = [FeedPlacsp::URL => [FeedPlacsp::pagina([
            FeedPlacsp::reus(['updated' => '2026-12-03T07:30:00.000+01:00', 'cierre' => '2026-12-22 14:00:00']),
        ]), 200]];

        $this->artisan('licitaciones:sincronizar')->assertSuccessful();
        $this->artisan('licitaciones:sincronizar')->assertSuccessful();

        $reus = Expediente::where('numero', 'REUS-2026-001')->firstOrFail();
        $this->assertSame(2, $reus->version);
        $this->assertSame([1, 2], $reus->versiones->pluck('version')->all());
        $this->assertSame('2026-12-15T14:00:00+01:00', $reus->versiones[0]->datos['fecha_cierre']);
        $this->assertSame(['modificada:v2', 'nueva'], Aviso::where('expediente_id', $reus->id)->orderBy('evento')->pluck('evento')->all());
        Mail::assertSent(AvisosLicitaciones::class, 2);
    }

    public function test_una_entrada_antigua_repetida_no_pisa_la_version_mas_reciente(): void
    {
        $this->respuestas = [FeedPlacsp::URL => [FeedPlacsp::pagina([
            FeedPlacsp::reus(['updated' => '2026-12-02T12:00:00.000+01:00', 'sin_iva' => '30000.00']),
            FeedPlacsp::reus(), // misma licitación, entrada anterior (10:00) que aparece después en el feed
        ]), 200]];

        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();

        $reus = Expediente::where('numero', 'REUS-2026-001')->firstOrFail();
        $this->assertSame('30000.00', $reus->importe_sin_iva);
        $this->assertSame(1, $reus->version);
    }

    public function test_si_la_fuente_falla_se_registra_el_error_y_no_avanza(): void
    {
        $this->feed();
        $this->artisan('licitaciones:sincronizar')->assertSuccessful();
        $avance = SincronizacionAvance::sole()->ultimo_avance;

        $this->respuestas = ['*' => ['Service Unavailable', 503]];
        config(['licitaciones.placsp.reintentos' => 1]);

        $this->artisan('licitaciones:sincronizar')
            ->expectsOutputToContain('No se pudo consultar la fuente')
            ->assertFailed();

        $fallida = Sincronizacion::latest('id')->first();
        $this->assertSame('error', $fallida->estado);
        $this->assertStringContainsString('HTTP 503', $fallida->error);
        $this->assertEquals($avance, SincronizacionAvance::sole()->ultimo_avance, 'el último avance correcto no se mueve');
        $this->assertSame(6, Expediente::count(), 'un fallo no borra ni anula nada');
    }

    public function test_respuesta_que_no_es_un_feed_es_un_error_no_cero_licitaciones(): void
    {
        $this->respuestas = [FeedPlacsp::URL => ['<html>Mantenimiento</html>', 200]];

        $this->artisan('licitaciones:sincronizar')->assertFailed();

        $this->assertSame('error', Sincronizacion::sole()->estado);
        $this->assertDatabaseCount('sincronizacion_avances', 0);
    }

    public function test_tras_un_fallo_la_siguiente_ejecucion_relee_desde_el_ultimo_avance_con_solape(): void
    {
        SincronizacionAvance::create(['fuente' => 'placsp_perfiles', 'ultimo_avance' => '2026-11-28 10:00:00+01']);
        $this->feed();

        $this->artisan('licitaciones:sincronizar')->assertSuccessful();

        $sync = Sincronizacion::sole();
        // Solape de 3 días: relee desde 2026-11-25 10:00 (la entrada del 20 sigue fuera).
        $this->assertSame('2026-11-25 10:00:00', $sync->desde->timezone('Europe/Madrid')->toDateTimeString());
        $this->assertDatabaseMissing('expedientes', ['numero' => 'VIEJO-1']);
        $this->assertSame(6, Expediente::count());
    }

    public function test_las_entradas_borradas_se_marcan_como_anuladas(): void
    {
        $this->feed();
        $this->artisan('licitaciones:sincronizar')->assertSuccessful();

        $this->feed(borrados: [[
            'ref' => 'https://contrataciondelestado.es/sindicacion/licitacionesPerfilContratante/30000001',
            'when' => '2026-12-03T07:00:00.000+01:00',
        ]]);
        $this->artisan('licitaciones:sincronizar')->assertSuccessful();

        $this->assertNotNull(Expediente::where('numero', 'REUS-2026-001')->first()->anulado_at);
        $this->assertSame(1, Sincronizacion::latest('id')->first()->anulados);
    }

    public function test_pagina_intermedia_vacia_sigue_el_enlace_next(): void
    {
        $p2 = 'https://contrataciondelestado.es/sindicacion/sindicacion_643/vacia.atom';
        $this->respuestas = [
            FeedPlacsp::URL => [FeedPlacsp::pagina([], $p2), 200],
            $p2 => [FeedPlacsp::pagina([FeedPlacsp::reus()]), 200],
        ];

        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();

        $this->assertSame(2, Sincronizacion::sole()->paginas);
        $this->assertDatabaseHas('expedientes', ['numero' => 'REUS-2026-001']);
    }

    public function test_enlace_next_relativo_se_resuelve_contra_la_pagina_actual(): void
    {
        $this->respuestas = [
            FeedPlacsp::URL => [FeedPlacsp::pagina([FeedPlacsp::reus()], 'pagina2.atom'), 200],
            'https://contrataciondelsectorpublico.gob.es/sindicacion/sindicacion_643/pagina2.atom' => [FeedPlacsp::pagina([FeedPlacsp::barcelona()]), 200],
        ];

        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();

        $this->assertSame(2, Expediente::count());
    }

    public function test_paginacion_circular_o_a_otro_host_es_un_error_y_no_avanza(): void
    {
        foreach ([FeedPlacsp::URL, 'https://otro-sitio.example/feed.atom', 'file:///etc/passwd'] as $next) {
            $this->respuestas = [FeedPlacsp::URL => [FeedPlacsp::pagina([FeedPlacsp::reus()], $next), 200]];
            $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertFailed();
            $this->assertSame('error', Sincronizacion::latest('id')->first()->estado, $next);
        }
        $this->assertDatabaseCount('sincronizacion_avances', 0);
    }

    public function test_un_http_206_no_se_acepta(): void
    {
        $this->respuestas = [FeedPlacsp::URL => [FeedPlacsp::pagina([FeedPlacsp::reus()]), 206]];

        $this->artisan('licitaciones:sincronizar')->assertFailed();

        $this->assertStringContainsString('HTTP 206', Sincronizacion::sole()->error);
    }

    public function test_una_entrada_anterior_a_la_anulacion_no_la_revierte(): void
    {
        $ref = 'https://contrataciondelestado.es/sindicacion/licitacionesPerfilContratante/30000001';
        $this->respuestas = [FeedPlacsp::URL => [FeedPlacsp::pagina([
            FeedPlacsp::reus(['updated' => '2026-12-01T10:00:00.000+01:00']),
        ]), 200]];
        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();

        // Anulación del día 3 y, en la misma página, una versión modificada del día 2.
        $this->respuestas = [FeedPlacsp::URL => [FeedPlacsp::pagina([
            FeedPlacsp::reus(['updated' => '2026-12-02T10:00:00.000+01:00', 'sin_iva' => '29000.00']),
        ], null, [['ref' => $ref, 'when' => '2026-12-03T07:00:00.000+01:00']]), 200]];
        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();
        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();

        $this->assertNotNull(Expediente::where('numero', 'REUS-2026-001')->sole()->anulado_at);
    }

    public function test_los_lotes_que_desaparecen_en_una_version_nueva_se_anulan(): void
    {
        $base = [
            'id' => '30000003', 'numero' => '2026/00088S', 'organo' => 'IMSERSO Cádiz', 'id_plataforma' => '10000370040801',
            'titulo' => 'Tres lotes', 'cierre' => '2026-12-15 09:00:00', 'publicaciones' => ['2026-11-30'],
        ];
        $lotes = [
            ['id' => '1', 'titulo' => 'A', 'sin_iva' => '1000.00', 'con_iva' => '1210.00'],
            ['id' => '2', 'titulo' => 'B', 'sin_iva' => '2000.00', 'con_iva' => '2420.00'],
        ];
        $this->respuestas = [FeedPlacsp::URL => [FeedPlacsp::pagina([
            FeedPlacsp::entrada($base + ['updated' => '2026-12-01T10:00:00.000+01:00', 'lotes' => $lotes]),
        ]), 200]];
        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();

        $this->respuestas = [FeedPlacsp::URL => [FeedPlacsp::pagina([
            FeedPlacsp::entrada($base + ['updated' => '2026-12-02T10:00:00.000+01:00', 'lotes' => [$lotes[0]]]),
        ]), 200]];
        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();

        $this->assertNull(Expediente::where('lote', '1')->sole()->anulado_at);
        $this->assertNotNull(Expediente::where('lote', '2')->sole()->anulado_at);
    }

    public function test_se_conservan_las_fracciones_de_segundo_de_la_fuente(): void
    {
        $this->respuestas = [FeedPlacsp::URL => [FeedPlacsp::pagina([
            FeedPlacsp::reus(['updated' => '2026-12-02T12:00:00.600+01:00', 'sin_iva' => '30000.00']),
            FeedPlacsp::reus(['updated' => '2026-12-02T12:00:00.500+01:00']),
        ]), 200]];

        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();

        $reus = Expediente::where('numero', 'REUS-2026-001')->sole();
        $this->assertSame('30000.00', $reus->importe_sin_iva);
        $this->assertSame(600, (int) $reus->actualizado_en_fuente->format('v'));
    }

    public function test_un_aviso_pendiente_de_un_expediente_anulado_no_se_envia(): void
    {
        // Simula un envío fallido: los avisos se generan pero quedan sin enviar.
        $this->feed();
        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();
        app(Notificador::class)->generar();
        $this->assertSame(4, Aviso::whereNull('enviado_at')->count());

        Expediente::where('numero', 'REUS-2026-001')->update(['anulado_at' => now()]);
        $this->artisan('licitaciones:sincronizar')->assertSuccessful();

        Mail::assertSent(AvisosLicitaciones::class, fn ($m) => $m->avisos->count() === 3
            && ! $m->avisos->contains(fn ($a) => $a->expediente->numero === 'REUS-2026-001'));
    }

    public function test_no_se_lanzan_dos_sincronizaciones_a_la_vez(): void
    {
        $this->feed();
        $lock = Cache::lock('licitaciones:sincronizar', 60);
        $lock->get();

        $this->artisan('licitaciones:sincronizar')
            ->expectsOutputToContain('Ya hay una sincronización en curso')
            ->assertFailed();

        $lock->release();
        $this->assertDatabaseCount('sincronizaciones', 0);
    }

    public function test_las_redirecciones_solo_se_siguen_a_hosts_de_la_placsp(): void
    {
        $nuevo = 'https://contrataciondelestado.es/sindicacion/sindicacion_643/licitacionesPerfilesContratanteCompleto3.atom';
        $this->respuestas = [
            FeedPlacsp::URL => ['', 301, ['Location' => $nuevo]],
            $nuevo => [FeedPlacsp::pagina([FeedPlacsp::reus()]), 200],
        ];
        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();

        $this->respuestas = [FeedPlacsp::URL => ['', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']]];
        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertFailed();
        $this->assertStringContainsString('no permitida', Sincronizacion::latest('id')->first()->error);
    }

    public function test_enlace_next_solo_con_consulta_conserva_la_ruta(): void
    {
        $this->respuestas = [
            FeedPlacsp::URL => [FeedPlacsp::pagina([FeedPlacsp::reus()], '?pagina=2'), 200],
            FeedPlacsp::URL.'?pagina=2' => [FeedPlacsp::pagina([FeedPlacsp::barcelona()]), 200],
        ];

        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();

        $this->assertSame(2, Expediente::count());
    }

    public function test_si_la_entrada_pasa_a_no_tener_lotes_se_anulan_los_anteriores_y_un_lote_que_reaparece_se_reactiva(): void
    {
        $base = [
            'id' => '30000003', 'numero' => '2026/00088S', 'organo' => 'IMSERSO Cádiz', 'id_plataforma' => '10000370040801',
            'titulo' => 'Lotes', 'cierre' => '2026-12-15 09:00:00', 'publicaciones' => ['2026-11-30'],
        ];
        $lotes = [
            ['id' => '1', 'titulo' => 'A', 'sin_iva' => '1000.00', 'con_iva' => '1210.00'],
            ['id' => '2', 'titulo' => 'B', 'sin_iva' => '2000.00', 'con_iva' => '2420.00'],
        ];
        $paso = function (string $updated, array $extra) use ($base) {
            $this->respuestas = [FeedPlacsp::URL => [FeedPlacsp::pagina([FeedPlacsp::entrada($base + ['updated' => $updated] + $extra)]), 200]];
            $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();
        };

        $paso('2026-12-01T10:00:00.100+01:00', ['lotes' => $lotes]);
        $paso('2026-12-01T10:00:00.900+01:00', ['lotes' => [$lotes[0]]]); // misma hora, distinto milisegundo
        $this->assertNotNull(Expediente::where('lote', '2')->sole()->anulado_at);

        $paso('2026-12-02T10:00:00.000+01:00', ['lotes' => $lotes]); // el lote 2 reaparece idéntico
        $lote2 = Expediente::where('lote', '2')->sole();
        $this->assertNull($lote2->anulado_at);
        $this->assertSame(2, $lote2->version);

        $paso('2026-12-03T07:00:00.000+01:00', ['sin_iva' => '3000.00', 'con_iva' => '3630.00']); // ya sin lotes
        $this->assertSame(0, Expediente::where('lote', '!=', '')->whereNull('anulado_at')->count());
        $this->assertNull(Expediente::where('lote', '')->sole()->anulado_at);
    }

    public function test_un_aviso_pendiente_que_ya_no_cumple_el_filtro_no_se_envia(): void
    {
        $this->feed();
        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();
        app(Notificador::class)->generar();

        Expediente::where('numero', 'REUS-2026-001')->update(['importe_sin_iva' => '100000.00']);
        $this->artisan('licitaciones:sincronizar')->assertSuccessful();

        Mail::assertSent(AvisosLicitaciones::class, fn ($m) => $m->avisos->count() === 3);
    }

    public function test_si_otro_proceso_esta_enviando_no_se_envia_dos_veces(): void
    {
        // Caso del bloqueo largo caducado: el envío tiene su propio bloqueo.
        $this->feed();
        $envio = Cache::lock('licitaciones:enviar-avisos', 60);
        $envio->get();

        $this->artisan('licitaciones:sincronizar')->assertSuccessful();
        Mail::assertNothingSent();
        $this->assertSame(4, Aviso::whereNull('enviado_at')->count());

        $envio->release();
        $this->artisan('licitaciones:sincronizar')->assertSuccessful();
        Mail::assertSent(AvisosLicitaciones::class, 1);
    }

    public function test_una_recarga_parcial_o_desde_fichero_no_mueve_el_avance_diario(): void
    {
        SincronizacionAvance::create(['fuente' => 'placsp_perfiles', 'ultimo_avance' => Carbon::parse('2026-11-28 10:00:00', 'Europe/Madrid')]);
        $antes = SincronizacionAvance::sole()->ultimo_avance;
        $this->feed();

        $this->artisan('licitaciones:sincronizar', ['--desde' => '2026-12-02', '--sin-avisos' => true])->assertSuccessful();
        $this->artisan('licitaciones:sincronizar', ['--url' => base_path('tests/Fixtures/placsp_muestra_real.atom'), '--max-paginas' => 1, '--sin-avisos' => true]);

        $this->assertEquals($antes, SincronizacionAvance::sole()->ultimo_avance);
    }

    public function test_una_fecha_futura_en_el_feed_no_adelanta_el_avance_mas_alla_de_ahora(): void
    {
        $this->respuestas = [FeedPlacsp::URL => [FeedPlacsp::pagina([
            FeedPlacsp::reus(['updated' => '2027-06-01T10:00:00.000+02:00']),
        ]), 200]];

        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();

        $this->assertTrue(SincronizacionAvance::sole()->ultimo_avance->lte(now()));
    }

    public function test_tras_una_redireccion_el_next_se_resuelve_contra_la_url_final(): void
    {
        $nueva = 'https://contrataciondelsectorpublico.gob.es/nuevo/feed.atom';
        $this->respuestas = [
            FeedPlacsp::URL => ['', 301, ['Location' => '/nuevo/feed.atom']],
            $nueva => [FeedPlacsp::pagina([FeedPlacsp::reus()], '?pagina=2'), 200],
            $nueva.'?pagina=2' => [FeedPlacsp::pagina([FeedPlacsp::barcelona()]), 200],
        ];

        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();

        $this->assertSame(2, Expediente::count());
    }

    public function test_el_avance_nunca_retrocede(): void
    {
        $posterior = Carbon::parse('2026-12-03 07:00:00', 'Europe/Madrid');
        SincronizacionAvance::create(['fuente' => 'placsp_perfiles', 'ultimo_avance' => $posterior]);
        $this->feed();

        $this->artisan('licitaciones:sincronizar', ['--desde' => '2026-11-25', '--sin-avisos' => true])->assertSuccessful();

        $this->assertEquals($posterior, SincronizacionAvance::sole()->ultimo_avance);
    }

    public function test_una_foto_antigua_de_la_entrada_no_crea_lotes_ya_retirados(): void
    {
        $base = [
            'id' => '30000003', 'numero' => '2026/00088S', 'organo' => 'IMSERSO Cádiz', 'id_plataforma' => '10000370040801',
            'titulo' => 'Lotes', 'cierre' => '2026-12-15 09:00:00', 'publicaciones' => ['2026-11-30'],
        ];
        $p2 = 'https://contrataciondelestado.es/sindicacion/sindicacion_643/p2.atom';
        $this->respuestas = [
            FeedPlacsp::URL => [FeedPlacsp::pagina([
                FeedPlacsp::entrada($base + ['updated' => '2026-12-03T07:00:00.000+01:00', 'sin_iva' => '3000.00', 'con_iva' => '3630.00']),
            ], $p2), 200],
            $p2 => [FeedPlacsp::pagina([
                FeedPlacsp::entrada($base + ['updated' => '2026-12-02T07:00:00.000+01:00', 'lotes' => [
                    ['id' => '2', 'titulo' => 'B', 'sin_iva' => '2000.00', 'con_iva' => '2420.00'],
                ]]),
            ]), 200],
        ];

        $this->artisan('licitaciones:sincronizar', ['--sin-avisos' => true])->assertSuccessful();

        $this->assertSame([''], Expediente::pluck('lote')->all());
    }

    public function test_el_scheduler_lanza_la_sincronizacion_cada_dia(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('licitaciones:sincronizar')
            ->assertSuccessful();

        $evento = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'licitaciones:sincronizar'));
        $this->assertSame('0 7 * * *', $evento->expression);
        $this->assertSame('Europe/Madrid', $evento->timezone);
    }
}

function bccomp_like(string $a, string $b): int
{
    return Importe::aCentimos($a) <=> Importe::aCentimos($b);
}
