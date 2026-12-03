<?php

namespace Tests\Support;

/**
 * Genera páginas del feed con la misma estructura Atom/CODICE que publica la PLACSP
 * (licitacionesPerfilesContratanteCompleto3.atom). Solo incluye los nodos que leemos.
 */
final class FeedPlacsp
{
    public const URL = 'https://contrataciondelsectorpublico.gob.es/sindicacion/sindicacion_643/licitacionesPerfilesContratanteCompleto3.atom';

    /** @param list<string> $entradas */
    public static function pagina(array $entradas, ?string $siguiente = null, array $borrados = []): string
    {
        $next = $siguiente ? '<link href="'.htmlspecialchars($siguiente).'" rel="next"/>' : '';
        $entradasXml = implode("\n", $entradas);
        $del = implode("\n", array_map(
            fn ($b) => '<at:deleted-entry ref="'.$b['ref'].'" when="'.$b['when'].'"><at:comment type="ANULADA"/></at:deleted-entry>',
            $borrados
        ));

        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<feed xmlns="http://www.w3.org/2005/Atom" xmlns:cbc="urn:dgpe:names:draft:codice:schema:xsd:CommonBasicComponents-2" xmlns:cac="urn:dgpe:names:draft:codice:schema:xsd:CommonAggregateComponents-2" xmlns:cac-place-ext="urn:dgpe:names:draft:codice-place-ext:schema:xsd:CommonAggregateComponents-2" xmlns:cbc-place-ext="urn:dgpe:names:draft:codice-place-ext:schema:xsd:CommonBasicComponents-2" xmlns:at="http://purl.org/atompub/tombstones/1.0">
    <id>https://contrataciondelestado.es/sindicacion/sindicacion_643/licitacionesPerfilesContratanteCompleto3.atom</id>
    <link href="https://contrataciondelestado.es/sindicacion/sindicacion_643/licitacionesPerfilesContratanteCompleto3.atom" rel="self"/>
    {$next}
    <title>Licitaciones publicadas en la Plataforma de Contratación del Sector Público</title>
    <updated>2026-12-02T10:00:00.000+01:00</updated>
    {$del}
    {$entradasXml}
</feed>
XML;
    }

    /**
     * @param array{
     *   id:string, updated:string, numero:string, organo:string, id_plataforma?:string, dir3?:string,
     *   titulo:string, estado?:string, sin_iva?:?string, con_iva?:?string, estimado?:?string,
     *   cpvs?:list<string>, cierre?:?string, publicaciones?:list<string>, lotes?:list<array>
     * } $d
     */
    public static function entrada(array $d): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_XML1);
        $estado = $d['estado'] ?? 'PUB';
        $budget = self::budget($d['sin_iva'] ?? null, $d['con_iva'] ?? null, $d['estimado'] ?? null);
        $cpvs = self::cpvs($d['cpvs'] ?? []);
        $ids = '';
        if (! empty($d['dir3'])) {
            $ids .= '<cac:PartyIdentification><cbc:ID schemeName="DIR3">'.$e($d['dir3']).'</cbc:ID></cac:PartyIdentification>';
        }
        if (! empty($d['id_plataforma'])) {
            $ids .= '<cac:PartyIdentification><cbc:ID schemeName="ID_PLATAFORMA">'.$e($d['id_plataforma']).'</cbc:ID></cac:PartyIdentification>';
        }
        $lotes = '';
        foreach ($d['lotes'] ?? [] as $l) {
            $lotes .= '<cac:ProcurementProjectLot><cbc:ID schemeName="ID_LOTE">'.$e($l['id']).'</cbc:ID><cac:ProcurementProject><cbc:Name>'.$e($l['titulo']).'</cbc:Name>'
                .self::budget($l['sin_iva'] ?? null, $l['con_iva'] ?? null, $l['estimado'] ?? null).self::cpvs($l['cpvs'] ?? []).'</cac:ProcurementProject></cac:ProcurementProjectLot>';
        }
        $cierre = '';
        if (! empty($d['cierre'])) {
            [$f, $h] = explode(' ', $d['cierre']);
            $cierre = "<cac:TenderSubmissionDeadlinePeriod><cbc:EndDate>{$f}</cbc:EndDate><cbc:EndTime>{$h}</cbc:EndTime></cac:TenderSubmissionDeadlinePeriod>";
        }
        $avisos = '';
        foreach ($d['publicaciones'] ?? [] as $tipo => $fecha) {
            $tipo = is_int($tipo) ? 'DOC_CN' : $tipo;
            $avisos .= "<cac-place-ext:ValidNoticeInfo><cbc-place-ext:NoticeTypeCode>{$tipo}</cbc-place-ext:NoticeTypeCode><cac-place-ext:AdditionalPublicationStatus><cbc-place-ext:PublicationMediaName>Perfil del contratante</cbc-place-ext:PublicationMediaName><cac-place-ext:AdditionalPublicationDocumentReference><cbc:IssueDate>{$fecha}</cbc:IssueDate></cac-place-ext:AdditionalPublicationDocumentReference></cac-place-ext:AdditionalPublicationStatus></cac-place-ext:ValidNoticeInfo>";
        }

        return <<<XML
<entry>
    <id>https://contrataciondelestado.es/sindicacion/licitacionesPerfilContratante/{$e($d['id'])}</id>
    <link href="https://contrataciondelestado.es/wps/poc?uri=deeplink:detalle_licitacion&amp;idEvl={$e($d['id'])}"/>
    <summary type="text">Id licitación: {$e($d['numero'])}; Órgano de Contratación: {$e($d['organo'])}; Estado: {$estado}</summary>
    <title>{$e($d['titulo'])}</title>
    <updated>{$d['updated']}</updated>
    <cac-place-ext:ContractFolderStatus>
        <cbc:ContractFolderID>{$e($d['numero'])}</cbc:ContractFolderID>
        <cbc-place-ext:ContractFolderStatusCode languageID="es">{$estado}</cbc-place-ext:ContractFolderStatusCode>
        <cac-place-ext:LocatedContractingParty>
            <cac:Party>{$ids}<cac:PartyName><cbc:Name>{$e($d['organo'])}</cbc:Name></cac:PartyName></cac:Party>
        </cac-place-ext:LocatedContractingParty>
        <cac:ProcurementProject>
            <cbc:Name>{$e($d['titulo'])}</cbc:Name>
            {$budget}
            {$cpvs}
        </cac:ProcurementProject>
        {$lotes}
        <cac:TenderingProcess><cbc:ProcedureCode>1</cbc:ProcedureCode>{$cierre}</cac:TenderingProcess>
        {$avisos}
    </cac-place-ext:ContractFolderStatus>
</entry>
XML;
    }

    private static function budget(?string $sin, ?string $con, ?string $est): string
    {
        $x = '';
        if ($est !== null) {
            $x .= '<cbc:EstimatedOverallContractAmount currencyID="EUR">'.$est.'</cbc:EstimatedOverallContractAmount>';
        }
        if ($con !== null) {
            $x .= '<cbc:TotalAmount currencyID="EUR">'.$con.'</cbc:TotalAmount>';
        }
        if ($sin !== null) {
            $x .= '<cbc:TaxExclusiveAmount currencyID="EUR">'.$sin.'</cbc:TaxExclusiveAmount>';
        }

        return $x === '' ? '' : "<cac:BudgetAmount>{$x}</cac:BudgetAmount>";
    }

    private static function cpvs(array $cpvs): string
    {
        return implode('', array_map(fn ($c) => '<cac:RequiredCommodityClassification><cbc:ItemClassificationCode>'.$c.'</cbc:ItemClassificationCode></cac:RequiredCommodityClassification>', $cpvs));
    }

    // ---- Casos de referencia del proyecto ----

    public static function reus(array $cambios = []): string
    {
        return self::entrada($cambios + [
            'id' => '30000001', 'updated' => '2026-12-02T10:00:00.000+01:00',
            'numero' => 'REUS-2026-001', 'organo' => 'Ajuntament de Reus', 'dir3' => 'L01431233', 'id_plataforma' => '10000000000001',
            'titulo' => 'Servei de manteniment (cas de prova Reus)',
            'sin_iva' => '28181.76', 'con_iva' => '34099.93', 'estimado' => '28181.76',
            'cpvs' => ['50000000'], 'cierre' => '2026-12-15 14:00:00', 'publicaciones' => ['2026-12-01'],
        ]);
    }

    public static function barcelona(array $cambios = []): string
    {
        return self::entrada($cambios + [
            'id' => '30000002', 'updated' => '2026-12-02T09:00:00.000+01:00',
            'numero' => 'BCN-2026-042', 'organo' => 'Ajuntament de Barcelona', 'dir3' => 'L01080193', 'id_plataforma' => '10000000000002',
            'titulo' => 'Servei de suport tècnic (cas límit Barcelona)',
            'sin_iva' => '57953.80', 'con_iva' => '70124.10', 'estimado' => '57953.80',
            'cpvs' => ['72000000'], 'cierre' => '2026-12-18 13:00:00', 'publicaciones' => ['DOC_PIN' => '2026-11-28', 'DOC_CN' => '2026-12-01'],
        ]);
    }
}
