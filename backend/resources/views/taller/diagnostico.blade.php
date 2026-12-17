<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Hoja de diagnóstico {{ $m->folio_completo }}</title>
    @include('taller._estilos')
    <style>
        .datos td { border: 1px solid #000; text-align: center; padding: 4px; }
        .datos .tit { font-weight: bold; font-size: 9.5pt; height: 18px; }
        .datos .val { font-size: 10pt; height: 30px; }
        .seccion { font-weight: bold; font-size: 11pt; text-align: center; border-bottom: 1px solid #000; padding-bottom: 2px; margin-top: 14px; }
        .texto { border: 1px solid #000; min-height: 0; padding: 5px 7px; font-size: 9.5pt; white-space: pre-wrap; }
        .firma { text-align: center; font-weight: bold; font-size: 9pt; }
    </style>
</head>
<body>
    @include('taller._pie')
    @php $ua = $m->unidadAdministrativa; @endphp

    <table style="width: 100%;">
        <tr>
            <td style="width: 36%; vertical-align: top;"><img src="{{ public_path('img/taller/membrete_logo.jpg') }}" style="width: 210px;" alt="Ayuntamiento de Guadalupe"></td>
            <td style="width: 22%; text-align: center; font-weight: bold; font-size: 15pt; vertical-align: middle;">HOJA DE<br>DIAGNOSTICO</td>
            <td style="text-align: center; vertical-align: top;">
                <div style="font-size: 10.5pt; text-align: right;"><b>NO.</b> {{ $m->folioUcymv() ?? '__________' }}</div>
                <div style="margin-top: 8px; font-size: 8.5pt;">MANTENIMIENTO VEHICULAR Y CONTROL VEHICULAR</div>
                <div style="margin-top: 6px; font-weight: bold; font-size: 8pt;">SUBDIRECCION ADMINISTRATIVA</div>
                <table style="width: 100%; margin-top: 6px;"><tr>
                    <td class="b" style="width: 35%; font-size: 10pt;">FOLIO</td>
                    <td class="caja c b" style="font-size: 10pt;">{{ $m->folio_completo }}</td>
                </tr></table>
            </td>
        </tr>
    </table>

    <div class="b c" style="margin-top: 12px; font-size: 9pt;">DATOS GENERALES DEL VEHICULO</div>
    <table style="width: 100%; margin-top: 8px;">
        <tr>
            <td class="b c" style="width: 18%; border: 1px solid #000; font-size: 12pt; padding: 4px;">FECHA</td>
            <td class="c" style="width: 26%; border: 1px solid #000; font-size: 11pt;">{{ $m->diagnostico_fecha?->format('d/m/Y') }}</td>
            <td></td>
        </tr>
    </table>

    <table class="datos" style="width: 100%; margin-top: 12px;">
        <tr class="tit">
            <td style="width: 15%;">NO. ECO.</td><td style="width: 15%;">MODELO</td><td style="width: 18%;">MARCA</td>
            <td style="width: 20%;">TIPO DE VEHICULO</td><td style="width: 15%;">PLACAS</td><td>KILOMETRAJE</td>
        </tr>
        <tr class="val">
            <td class="b">{{ $v?->numero_economico }}</td>
            <td>{{ $v?->modelo }}</td>
            <td class="mayus">{{ trim(($v?->marca ?? '').' '.($v?->linea ?? '')) }}</td>
            <td class="mayus">{{ $v?->tipo }}</td>
            <td class="mayus">{{ $v?->placas }}</td>
            <td>{{ $m->kilometraje !== null ? number_format($m->kilometraje) : '' }}</td>
        </tr>
    </table>

    <table style="width: 100%; margin-top: 12px;">
        <tr>
            <td class="b c" style="width: 22%; font-size: 9pt;">UNIDAD ADMINISTRATIVA</td>
            <td class="c mayus" style="width: 30%; border: 1px solid #000; height: 34px; font-size: 8pt;">{{ $ua?->nombre }}</td>
            <td class="b c" style="width: 20%; font-size: 8.5pt;">DEPARTAMENTO/ UNIDAD</td>
            <td class="c mayus" style="border: 1px solid #000; font-size: 8pt;">{{ $m->departamento?->nombre }}</td>
        </tr>
    </table>

    <div class="seccion">DIAGNOSTICO DE LA UNIDAD</div>
    <div class="texto" style="height: 92px; border-top: 0;">{{ $m->diagnostico }}</div>

    <div class="seccion">PARA ELLO ES NECESARIO</div>
    <div class="texto" style="height: 92px; border-top: 0;">{{ $m->diagnostico_necesario }}</div>

    <table style="width: 100%; margin-top: 46px;">
        <tr>
            <td style="width: 46%; vertical-align: bottom;" class="firma">
                <div class="mayus" style="font-weight: normal;">{{ $m->diagnostica }}</div>
                <div style="border-top: 1px solid #000; padding-top: 4px;">NOMBRE Y FIRMA DE QUIEN DIAGNOSTICA LA UNIDAD</div>
            </td>
            <td style="width: 8%;"></td>
            <td class="firma" style="vertical-align: bottom;">
                <div style="margin-bottom: 30px;">Vo/ Bo</div>
                <div style="border-top: 1px solid #000; padding-top: 4px;">{{ mb_strtoupper($vobo?->nombre ?? 'ING. JUAN JACOBO ENRIQUEZ MARTÍNEZ') }}</div>
                <div>{{ mb_strtoupper($vobo?->cargo ?? 'ENCARGADO DE LA UNIDAD DE CONTROL Y MANTENIMIENTO VEHICULAR') }}</div>
            </td>
        </tr>
    </table>
</body>
</html>
