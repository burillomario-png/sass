<?php

namespace App\Placsp;

use App\Support\Importe;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Convierte una página del feed Atom/CODICE de la PLACSP en registros normalizados.
 * Un registro por expediente sin lotes, o uno por lote si el expediente tiene lotes.
 */
final class FeedParser
{
    private const NS = [
        'atom' => 'http://www.w3.org/2005/Atom',
        'cbc' => 'urn:dgpe:names:draft:codice:schema:xsd:CommonBasicComponents-2',
        'cac' => 'urn:dgpe:names:draft:codice:schema:xsd:CommonAggregateComponents-2',
        'cacx' => 'urn:dgpe:names:draft:codice-place-ext:schema:xsd:CommonAggregateComponents-2',
        'cbcx' => 'urn:dgpe:names:draft:codice-place-ext:schema:xsd:CommonBasicComponents-2',
        'at' => 'http://purl.org/atompub/tombstones/1.0',
    ];

    private DOMXPath $xp;

    public function __construct(private readonly string $zonaHoraria = 'Europe/Madrid') {}

    public function parse(string $xml): PaginaFeed
    {
        $doc = new DOMDocument;
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        $errores = libxml_get_errors();
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if (! $ok || $doc->documentElement?->localName !== 'feed' || $doc->documentElement->namespaceURI !== self::NS['atom']) {
            $detalle = $errores ? trim($errores[0]->message) : 'la respuesta no es un feed Atom';
            throw new FuenteNoDisponible("Respuesta de la PLACSP no válida: {$detalle}");
        }

        $this->xp = new DOMXPath($doc);
        foreach (self::NS as $p => $uri) {
            $this->xp->registerNamespace($p, $uri);
        }

        $siguiente = $this->texto('/atom:feed/atom:link[@rel="next"]/@href');

        $registros = [];
        $fechas = [];
        $entradas = 0;
        foreach ($this->xp->query('/atom:feed/atom:entry') as $entry) {
            $entradas++;
            $actualizado = CarbonImmutable::parse($this->texto('atom:updated', $entry));
            $fechas[] = $actualizado;
            array_push($registros, ...$this->registrosDeEntrada($entry, $actualizado));
        }

        $anulaciones = [];
        foreach ($this->xp->query('/atom:feed/at:deleted-entry') as $del) {
            /** @var DOMElement $del */
            $when = CarbonImmutable::parse($del->getAttribute('when'));
            $fechas[] = $when;
            $anulaciones[] = ['ref' => $del->getAttribute('ref'), 'when' => $when];
        }

        usort($fechas, fn ($a, $b) => $a <=> $b);

        return new PaginaFeed(
            siguiente: $siguiente,
            registros: $registros,
            anulaciones: $anulaciones,
            entradas: $entradas,
            masAntigua: $fechas[0] ?? null,
            masReciente: $fechas ? end($fechas) : null,
        );
    }

    /** @return list<array<string,mixed>> */
    private function registrosDeEntrada(DOMElement $entry, CarbonImmutable $actualizado): array
    {
        $cfs = $this->xp->query('cacx:ContractFolderStatus', $entry)->item(0);
        if (! $cfs) {
            return [];
        }

        $party = $this->xp->query('cacx:LocatedContractingParty/cac:Party', $cfs)->item(0);
        $organo = [
            'id_plataforma' => $party ? $this->texto('cac:PartyIdentification/cbc:ID[@schemeName="ID_PLATAFORMA"]', $party) : null,
            'dir3' => $party ? $this->texto('cac:PartyIdentification/cbc:ID[@schemeName="DIR3"]', $party) : null,
            'nif' => $party ? $this->texto('cac:PartyIdentification/cbc:ID[@schemeName="NIF"]', $party) : null,
            'nombre' => ($party ? $this->texto('cac:PartyName/cbc:Name', $party) : null) ?? 'Órgano sin nombre',
        ];

        $proyecto = $this->xp->query('cac:ProcurementProject', $cfs)->item(0);
        $titulo = ($proyecto ? $this->texto('cbc:Name', $proyecto) : null) ?? $this->texto('atom:title', $entry) ?? '';
        $cpvsExpediente = $proyecto ? $this->cpvs($proyecto) : [];

        $base = [
            'id_original' => $this->texto('atom:id', $entry),
            'enlace' => $this->texto('atom:link/@href', $entry),
            'actualizado_en_fuente' => $actualizado,
            'numero' => $this->texto('cbc:ContractFolderID', $cfs) ?? '',
            'estado' => $this->texto('cbcx:ContractFolderStatusCode', $cfs),
            'organo' => $organo,
            'titulo' => $titulo,
            'fecha_primera_publicacion' => $this->primeraPublicacion($cfs),
            'fecha_cierre' => $this->cierre($cfs),
        ];

        $lotes = $this->xp->query('cac:ProcurementProjectLot', $cfs);
        if ($lotes->length === 0) {
            return [$base + [
                'lote' => '',
                'titulo_lote' => null,
                'cpvs' => $cpvsExpediente,
                ...$this->importes($proyecto),
            ]];
        }

        $out = [];
        foreach ($lotes as $lote) {
            $pl = $this->xp->query('cac:ProcurementProject', $lote)->item(0);
            $cpvsLote = $pl ? $this->cpvs($pl) : [];
            $out[] = $base + [
                'lote' => $this->texto('cbc:ID', $lote) ?? '',
                'titulo_lote' => $pl ? $this->texto('cbc:Name', $pl) : null,
                'cpvs' => $cpvsLote ?: $cpvsExpediente,
                // Importes del lote. El valor estimado suele venir solo a nivel de expediente:
                // si el lote no lo trae se deja null en lugar de atribuirle el total.
                ...$this->importes($pl),
            ];
        }

        return $out;
    }

    /** @return array{importe_sin_iva:?string, importe_con_iva:?string, valor_estimado:?string} */
    private function importes(?DOMElement $proyecto): array
    {
        if (! $proyecto) {
            return ['importe_sin_iva' => null, 'importe_con_iva' => null, 'valor_estimado' => null];
        }

        return [
            'importe_sin_iva' => Importe::normalizar($this->texto('cac:BudgetAmount/cbc:TaxExclusiveAmount', $proyecto)),
            'importe_con_iva' => Importe::normalizar($this->texto('cac:BudgetAmount/cbc:TotalAmount', $proyecto)),
            'valor_estimado' => Importe::normalizar($this->texto('cac:BudgetAmount/cbc:EstimatedOverallContractAmount', $proyecto)),
        ];
    }

    /** @return list<string> */
    private function cpvs(DOMElement $proyecto): array
    {
        $cpvs = [];
        foreach ($this->xp->query('cac:RequiredCommodityClassification/cbc:ItemClassificationCode', $proyecto) as $n) {
            $c = trim($n->textContent);
            if ($c !== '' && ! in_array($c, $cpvs, true)) {
                $cpvs[] = $c;
            }
        }

        return $cpvs;
    }

    private function primeraPublicacion(DOMElement $cfs): ?string
    {
        $fechas = [];
        foreach ($this->xp->query('cacx:ValidNoticeInfo/cacx:AdditionalPublicationStatus/cacx:AdditionalPublicationDocumentReference/cbc:IssueDate', $cfs) as $n) {
            $f = trim($n->textContent);
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $f)) {
                $fechas[] = substr($f, 0, 10);
            }
        }
        sort($fechas);

        return $fechas[0] ?? null;
    }

    private function cierre(DOMElement $cfs): ?string
    {
        $fecha = $this->texto('cac:TenderingProcess/cac:TenderSubmissionDeadlinePeriod/cbc:EndDate', $cfs);
        if (! $fecha) {
            return null;
        }
        $hora = $this->texto('cac:TenderingProcess/cac:TenderSubmissionDeadlinePeriod/cbc:EndTime', $cfs) ?? '23:59:59';

        return CarbonImmutable::parse(substr($fecha, 0, 10).' '.substr($hora, 0, 8), $this->zonaHoraria)->toIso8601String();
    }

    private function texto(string $expr, ?\DOMNode $ctx = null): ?string
    {
        $n = $this->xp->query($expr, $ctx)->item(0);
        if (! $n) {
            return null;
        }
        $t = trim($n->textContent);

        return $t === '' ? null : $t;
    }
}
