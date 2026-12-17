<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Bitácora de mantenimiento ECO {{ $v?->numero_economico }}</title>
    @include('taller._estilos')
    <style>
        @page { margin: 10mm 10mm 12mm 10mm; }
        body { font-size: 7pt; }
        .enc td { padding: 2px 4px; }
        .val { border-bottom: 0.8px solid #000; text-align: center; text-transform: uppercase; }
        .tabla { width: 100%; margin-top: 8px; }
        .tabla th, .tabla td { border: 0.8px solid #000; padding: 2px 3px; text-align: center; vertical-align: middle; }
        .tabla th { font-size: 6.3pt; font-weight: bold; background: #d9d9d9; }
        .tabla td { font-size: 6.6pt; height: 16px; }
        .izq { text-align: left !important; }
        .legal { margin-top: 10px; font-size: 5.8pt; text-align: justify; border: 0.8px solid #000; padding: 4px; }
    </style>
</head>
<body>
    @php
        $ua = $v?->unidadAdministrativa ?? $m->unidadAdministrativa;
        $fmt = fn ($f) => $f ? $f->format('d/m/Y') : '';
        // Mínimo de renglones del formato en papel: si hay menos expedientes, se completan vacíos.
        $vacios = max(0, 12 - $filas->count());
    @endphp

    <table style="width: 100%;">
        <tr>
            <td style="width: 22%;"><img src="{{ public_path('img/taller/membrete_logo.jpg') }}" style="width: 190px;" alt="Ayuntamiento de Guadalupe"></td>
            <td class="c">
                <div class="b" style="font-size: 13pt;">MUNICIPIO DE GUADALUPE</div>
                <div class="b" style="font-size: 11pt; margin-top: 6px;">BITACORA DE MANTENIMIENTO O REPARACIÓN</div>
            </td>
            <td style="width: 22%;"></td>
        </tr>
    </table>

    <table class="enc" style="width: 100%; margin-top: 8px;">
        <tr>
            <td class="b r" style="width: 9%;">Departamento</td><td class="val" style="width: 24%;">{{ $m->departamento?->nombre }}</td>
            <td class="b r" style="width: 13%;">Unidad Administrativa</td><td class="val" style="width: 28%;">{{ $ua?->nombre }}</td>
            <td class="b r" style="width: 10%;">No. Economico</td><td class="val b">{{ $v?->numero_economico }}</td>
        </tr>
    </table>
    <table class="enc" style="width: 100%; margin-top: 4px;">
        <tr class="b c">
            <td style="width: 20%;">MARCA</td><td style="width: 20%;">TIPO</td><td style="width: 15%;">AÑO</td><td style="width: 20%;">PLACAS</td><td>NO. DE INVENTARIO</td>
        </tr>
        <tr>
            <td class="val">{{ trim(($v?->marca ?? '').' '.($v?->linea ?? '')) }}</td><td class="val">{{ $v?->tipo }}</td>
            <td class="val">{{ $v?->modelo }}</td><td class="val">{{ $v?->placas }}</td><td class="val">{{ $v?->numero_resguardo }}</td>
        </tr>
    </table>

    <table class="tabla">
        <thead>
            <tr>
                <th rowspan="2" style="width: 6%;">NO. EXPEDIENTE</th>
                <th rowspan="2" style="width: 5.5%;">FECHA DEL REPORTE</th>
                <th rowspan="2" style="width: 14%;">DIAGNOSTICO, FALLA O EVENTO EL QUE SE REQUIERA EL SERVICIO</th>
                <th colspan="2">TIPO</th>
                <th rowspan="2" style="width: 6%;">FECHA DE INGRESO AL TALLER (DIAGNOSTICO DEL VEHICULO)</th>
                <th rowspan="2" style="width: 14%;">REFACCIONES PARA LLEVAR A CABO EL MANTENIMIENTO O REPARACIÓN</th>
                <th rowspan="2" style="width: 6%;">FECHA DE RECEPCIÓN DEL VEHÍCULO (PARA REPARACIÓN)</th>
                <th rowspan="2" style="width: 6%;">IMPORTE TOTAL</th>
                <th colspan="4">COMPROBANTE</th>
                <th colspan="3">FORMA DE PAGO</th>
                <th rowspan="2" style="width: 7%;">OBSERVACIONES</th>
            </tr>
            <tr>
                <th style="width: 4.5%;">MANTENI-<br>MIENTO</th><th style="width: 4.5%;">REPARA-<br>CIÓN</th>
                <th style="width: 3%;">NO TICKET</th><th style="width: 7%;">NO. CFDI</th><th style="width: 4.5%;">FECHA</th><th style="width: 7%;">PROVEEDOR</th>
                <th style="width: 4.5%;">NO. TARJETA DE BANCO</th><th style="width: 4.5%;">CHEQUE. NO. /BANCO</th><th style="width: 4.5%;">VALE NO./ PROVEEDOR</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($filas as $f)
                @php
                    [$costo, $situacion, $orden] = $f->costo();
                    $refacciones = $f->diagnostico_necesario
                        ?: ($f->requisicion?->tbEgresoRequisicionDetalles ?? collect())->pluck('descripcion')->implode('; ');
                    $pago = $f->bitacora_forma_pago ?: $orden?->pago_referencia;
                    $columnaPago = $orden?->pago_forma === 'cheque' ? 'cheque' : ($orden?->pago_forma === 'transferencia' ? 'tarjeta' : ($pago ? 'vale' : null));
                @endphp
                <tr>
                    <td class="b">{{ $f->folio_completo }}</td>
                    <td>{{ $fmt($f->fecha_solicitud ?? $f->fecha_recepcion) }}</td>
                    <td class="izq">{{ \Illuminate\Support\Str::limit($f->diagnostico ?: $f->descripcion, 160) }}</td>
                    <td class="b">{{ $f->tipo === 'preventivo' ? 'X' : '' }}</td>
                    <td class="b">{{ $f->tipo === 'correctivo' ? 'X' : '' }}</td>
                    <td>{{ $fmt($f->diagnostico_fecha) }}</td>
                    <td class="izq">{{ \Illuminate\Support\Str::limit($refacciones, 160) }}</td>
                    <td>{{ $fmt($f->fecha_entrega) }}</td>
                    <td class="r">{{ $costo > 0 ? '$'.number_format($costo, 2) : '' }}</td>
                    <td>N/A</td>
                    <td style="font-size: 5.3pt;">{{ $orden?->xml_uuid }}</td>
                    <td>{{ $orden?->xml_fecha?->setTimezone('America/Mexico_City')->format('d/m/Y') }}</td>
                    <td class="izq" style="font-size: 6pt;">{{ $orden?->proveedor?->nombre }}</td>
                    <td>{{ $columnaPago === 'tarjeta' ? $pago : '' }}</td>
                    <td>{{ $columnaPago === 'cheque' ? $pago : '' }}</td>
                    <td>{{ $columnaPago === 'vale' ? $pago : '' }}</td>
                    <td class="izq">{{ $f->bitacora_observaciones }}</td>
                </tr>
            @endforeach
            @for ($i = 0; $i < $vacios; $i++)
                <tr>@for ($c = 0; $c < 17; $c++)<td></td>@endfor</tr>
            @endfor
        </tbody>
    </table>

    <table style="width: 100%; margin-top: 26px; page-break-inside: avoid;">
        <tr class="b c" style="font-size: 7.5pt;">
            <td style="width: 8%;"></td>
            <td style="width: 34%; border-top: 0.8px solid #000; padding-top: 3px;">
                {{ mb_strtoupper($vobo?->nombre ?? 'ING. JUAN JACOBO ENRIQUEZ MARTINEZ') }}<br>
                {{ mb_strtoupper($vobo?->cargo ?? 'ENCARGADO DE LA UNIDAD DE CONTROL Y MANTENIMIENTO VEHICULAR') }}
            </td>
            <td style="width: 16%;"></td>
            <td style="width: 34%; border-top: 0.8px solid #000; padding-top: 3px;">
                {{ mb_strtoupper($titular['nombre'] ?? '') }}<br>{{ mb_strtoupper($titular['cargo'] ?? '') }}
            </td>
            <td></td>
        </tr>
    </table>

    <div class="legal">DOCUMENTO FORMULADO POR LA AUDITORÍA SUPERIOR DEL ESTADO CON FUNDAMENTO EN LOS ARTÍCULOS 29 Y 29-A DEL CÓDIGO FISCAL DE LA FEDERADCIÓN, 86 PRIMER PÁRRAFO FRACCIÓN II DE LA LEY DE IMPUESTO SOBRE LA RENTA, 42 PRIMER PÁRRAFO, 43 Y 67 PRIMER Y SEGUNDO PARRAFOS DE LA LEY GENERAL DE CONTABILIDAD GUBERNAMENTAL, 25 SEGUNDO PARRAFO, 28 Y 29 PRIMER PARRAFO FRACCIONES II, IV, VIII, IX Y X Y 101 PRIMER PARRAFO FRACCIÓN VIII DE LA LEY DE FISCALIZACÓN Y RENDICIÓN DE CUENTAS DEL ESTADO DE ZACATECAS, 43 PRIMER PARRAFO FRACCION VIII Y 115 LEY DE AUSTERIDAD, DISCIPLINA Y RESPONSABILIDAD FINANCIERA DEL ESTADO DE ZACATECAS Y SUS MUNICIPIOS Y 103 PRIMER PARRAFO FRACCIONES II, IV Y XI, 205, 211, 212, 215 Y 250 DE LA LEY ORGANICA DEL MUNICIPIO DEL ESTADO DE ZACATECAS.</div>
</body>
</html>
