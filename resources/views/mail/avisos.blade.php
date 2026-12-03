@php($eur = fn ($v) => $v === null ? '—' : number_format((float) $v, 2, ',', '.').' €')
<!DOCTYPE html>
<html lang="es">
<body style="font-family: Arial, sans-serif; color: #222;">
<p>Hola {{ $cliente->nombre }}, estas licitaciones cumplen tus filtros:</p>
@foreach ($avisos as $aviso)
    @php($e = $aviso->expediente)
    <div style="border-top: 1px solid #ddd; padding: 10px 0;">
        <strong>{{ $aviso->evento === 'nueva' ? 'Nueva' : 'Modificada (v'.$aviso->version.')' }}:</strong>
        @if ($e->enlaceSeguro())<a href="{{ $e->enlaceSeguro() }}">{{ $e->titulo }}</a>@else{{ $e->titulo }}@endif
        @if ($e->lote !== '')<br>Lote {{ $e->lote }}@if($e->titulo_lote): {{ $e->titulo_lote }}@endif @endif
        <br>{{ $e->organo->nombre }} · Expediente {{ $e->numero }} · CPV {{ $e->cpv ?? '—' }}
        <br>Base sin IVA: {{ $eur($e->importe_sin_iva) }} · Con IVA: {{ $eur($e->importe_con_iva) }} · Valor estimado: {{ $eur($e->valor_estimado) }}
        <br>Publicada: {{ $e->fecha_primera_publicacion?->format('d/m/Y') ?? '—' }} · Cierre: {{ $e->fecha_cierre?->timezone('Europe/Madrid')->format('d/m/Y H:i') ?? '—' }}
    </div>
@endforeach
</body>
</html>
