<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Fotos de la unidad {{ $m->folio_completo }}</title>
    @include('taller._estilos')
    <style>
        .foto { width: 50%; vertical-align: top; padding: 6px; text-align: center; }
        .foto img { max-width: 100%; max-height: 300px; border: 1px solid #000; }
        .pie-foto { font-size: 9pt; margin-top: 3px; }
    </style>
</head>
<body>
    @include('taller._pie')

    <table style="width: 100%;">
        <tr>
            <td style="width: 36%; vertical-align: top;"><img src="{{ public_path('img/taller/membrete_logo.jpg') }}" style="width: 210px;" alt="Ayuntamiento de Guadalupe"></td>
            <td style="width: 28%; text-align: center; font-weight: bold; font-size: 15pt; vertical-align: middle;">FOTOS DE LA<br>UNIDAD</td>
            <td style="text-align: right; vertical-align: top; font-size: 10pt;">
                <div><b>NO.</b> {{ $m->folioUcymv() ?? '__________' }}</div>
                <div style="margin-top: 6px;"><b>FOLIO</b> {{ $m->folio_completo }}</div>
            </td>
        </tr>
    </table>

    <div class="b" style="margin-top: 10px; font-size: 10pt;">{{ $m->textoVehiculo() }}</div>
    @if ($m->unidadAdministrativa)
        <div style="font-size: 9pt;">{{ trim($m->unidadAdministrativa->clave.' '.$m->unidadAdministrativa->nombre) }}</div>
    @endif

    <table style="width: 100%; margin-top: 8px;">
        @foreach ($fotos->chunk(2) as $par)
            <tr>
                @foreach ($par as $f)
                    <td class="foto">
                        @if ($src = $f->dataUri())
                            <img src="{{ $src }}" alt="{{ $tipos[$f->tipo] ?? $f->tipo }}">
                        @endif
                        <div class="pie-foto"><b>{{ mb_strtoupper($tipos[$f->tipo] ?? $f->tipo) }}</b> · {{ $momentos[$f->momento] ?? $f->momento }} · {{ $f->created_at?->setTimezone('America/Mexico_City')->format('d/m/Y H:i') }}</div>
                    </td>
                @endforeach
                @if ($par->count() === 1)
                    <td class="foto"></td>
                @endif
            </tr>
        @endforeach
    </table>
</body>
</html>
