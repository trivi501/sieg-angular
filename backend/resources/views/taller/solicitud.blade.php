<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Solicitud de reparación {{ $m->folioUcymv() }}</title>
    @include('taller._estilos')
    <style>
        .lineas td { border: 0.8px solid #000; height: 14px; padding: 0 4px; }
        .firmas td { border: 0.8px solid #000; text-align: center; vertical-align: middle; padding: 3px; }
        .etq { padding-right: 4px; }
    </style>
</head>
<body>
    @include('taller._pie')
    @php
        $fecha = ($m->fecha_solicitud ?? $m->fecha_recepcion)?->format('d/m/Y');
        $ua = $m->unidadAdministrativa;
        // La descripción va en renglones como en el formato en papel (11 renglones de ~110 caracteres).
        $texto = trim((string) $m->descripcion);
        $renglones = [];
        foreach (preg_split("/\r\n|\n|\r/", $texto) as $parrafo) {
            foreach (explode("\n", wordwrap($parrafo, 115, "\n", true)) as $r) { $renglones[] = $r; }
        }
        $renglones = array_pad($renglones, max(11, count($renglones)), '');
    @endphp

    <table style="width: 100%;">
        <tr>
            <td style="width: 40%;"><img src="{{ public_path('img/taller/membrete_logo.jpg') }}" style="width: 250px;" alt="Ayuntamiento de Guadalupe"></td>
            <td class="c b" style="font-size: 9pt; vertical-align: top; padding-top: 6px; white-space: nowrap;">
                FORMATO DE SOLICITUD DE REPARACIÓN UNIDAD MOTRIZ
                <div style="height: 34px;"></div>
                UNIDAD DE CONTROL Y MANTENIMIENTO VEHICULAR
            </td>
        </tr>
    </table>

    <table style="width: 100%; margin-top: 16px;">
        <tr><td style="width: 18%;">FOLIO (UCYMV)</td><td class="caja b" style="width: 40%;">{{ $m->folioUcymv() }}</td><td></td></tr>
        <tr><td>FECHA</td><td class="caja">{{ $fecha }}</td><td></td></tr>
    </table>

    <div class="c b" style="margin-top: 14px;">SOLICITUD DE MANTENIMIENTO/SERVICIO</div>
    <table style="width: 100%; margin-top: 2px;">
        <tr><td style="width: 18%;">Secretaría / Dirección</td><td class="caja mayus">{{ $ua ? $ua->nombre : '' }}</td></tr>
        <tr><td>Subdirección</td><td class="caja mayus">{{ $m->subdireccion }}</td></tr>
        <tr><td>Departamento</td><td class="caja mayus">{{ $m->departamento?->nombre }}</td></tr>
    </table>

    <div class="b" style="margin-top: 22px;">Datos de la unidad motriz:</div>
    <table style="width: 100%; margin-top: 12px;">
        <tr>
            <td class="r b etq" style="width: 13%; font-size: 10pt;">Marca</td><td class="caja mayus c" style="width: 13%;">{{ trim(($v?->marca ?? '').' '.($v?->linea ?? '')) }}</td>
            <td class="r b etq" style="width: 13%;">Año / Modelo</td><td class="caja c" style="width: 13%;">{{ $v?->modelo }}</td>
            <td class="r b etq" style="width: 13%;">No. Eco.</td><td class="caja c" style="width: 14%;">{{ $v?->numero_economico }}</td>
            <td class="r b etq" style="width: 8%;">Placas</td><td class="caja c mayus" style="width: 13%;">{{ $v?->placas }}</td>
        </tr>
    </table>

    <table style="width: 100%; margin-top: 26px;">
        <tr><td style="width: 60%;"></td><td class="b c" colspan="3">MARQUE EL TIPO DE SERVICIO (S)</td></tr>
        <tr><td></td><td style="width: 13%;"></td><td class="caja c b" style="width: 9%;">X</td><td></td></tr>
        <tr><td class="b">Mantenimiento o reparación de vehículos</td><td class="b c" colspan="3">En el caso de Mtto. o Reparación &nbsp;señalar (X)</td></tr>
    </table>
    <table style="width: 100%; margin-top: 8px;">
        <tr>
            <td class="b c" style="width: 40%;">Kilometraje a la fecha de elaboración:</td><td style="width: 15%;"></td>
            <td class="b c" style="width: 18%;">Correctivo</td><td style="width: 9%;"></td><td class="b c" style="width: 18%;">Preventivo</td>
        </tr>
        <tr>
            <td class="caja c">{{ $m->kilometraje !== null ? number_format($m->kilometraje) : '' }}</td><td></td>
            <td class="caja c b">{{ $m->tipo === 'correctivo' ? 'X' : '' }}</td><td></td><td class="caja c b">{{ $m->tipo === 'preventivo' ? 'X' : '' }}</td>
        </tr>
    </table>

    <table class="lineas" style="width: 100%; margin-top: 50px;">
        <tr><td class="c gris">Descripción del Mantenimiento/Servicio requerido:</td></tr>
        @foreach ($renglones as $r)
            <tr><td>{{ $r }}</td></tr>
        @endforeach
    </table>

    <table style="width: 100%; margin-top: 30px;"><tr><td style="width: 66%;"></td><td style="border-bottom: 0.8px solid #000;"></td></tr></table>

    <table class="firmas" style="width: 100%; margin-top: 12px;">
        <tr>
            <td class="b" style="width: 28%; height: 26px;">Resguardante</td>
            <td class="b" style="width: 24%;">Solicitante</td>
            <td class="b" style="width: 28%;">Autoriza</td>
            <td class="b" style="width: 20%;">Recibe de conformidad la unidad para trámite</td>
        </tr>
        <tr>
            <td rowspan="2" style="height: 80px; vertical-align: bottom;" class="mayus">{{ $m->resguardante ?? $v?->resguardante }}</td>
            <td rowspan="2" style="vertical-align: bottom;" class="mayus">{{ $m->solicitante ?? $m->entrega }}</td>
            <td rowspan="2" style="vertical-align: bottom;" class="mayus">{{ $autoriza }}</td>
            <td style="height: 50px; vertical-align: bottom;" class="mayus">{{ $m->enlace_administrativo }}</td>
        </tr>
        <tr><td style="height: 22px;">ENLACE ADMINISTRATIVO</td></tr>
        <tr>
            <td class="b" style="height: 26px; vertical-align: bottom;">Nombre y firma</td>
            <td class="b" style="vertical-align: bottom;">Nombre y firma</td>
            <td class="b" style="vertical-align: bottom;">Nombre y firma<br>Titular del Área Solicitante</td>
            <td class="b" style="vertical-align: bottom;">Nombre y firma</td>
        </tr>
    </table>
</body>
</html>
