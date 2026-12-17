<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Acta de entrega-recepción {{ $m->folio_completo }}</title>
    @include('taller._estilos')
    <style>
        @page { margin: 12mm 16mm 30mm 16mm; }
        body { font-size: 7.6pt; }
        p { text-align: justify; margin: 7px 0; line-height: 1.35; }
        .llenado { text-decoration: underline; font-weight: bold; }
        .conceptos { width: 100%; margin-top: 6px; }
        .conceptos th, .conceptos td { border: 0.8px solid #000; padding: 2px 4px; }
        .conceptos th { font-size: 7pt; background: #d9d9d9; }
        .conceptos td { height: 13px; font-size: 7.3pt; }
        .nota { font-size: 6.5pt; text-align: justify; margin-top: 8px; }
    </style>
</head>
<body>
    @include('taller._pie')
    @php
        $tz = 'America/Mexico_City';
        $fecha = $m->acta_fecha?->copy()->setTimezone($tz);
        $req = $m->requisicion;
        $proveedor = $orden?->proveedor?->nombre;
        $u = fn ($valor, $vacio = '______________________________') => filled($valor) ? '<span class="llenado">'.e(mb_strtoupper((string) $valor)).'</span>' : $vacio;
        $filas = array_pad($conceptos, max(7, count($conceptos)), null);
    @endphp

    <table style="width: 100%;">
        <tr>
            <td style="width: 42%;"><img src="{{ public_path('img/taller/membrete_logo.jpg') }}" style="width: 240px;" alt="Ayuntamiento de Guadalupe"></td>
            <td class="c b" style="font-size: 10pt;">ACTA DE ENTREGA RECEPCIÓN<br><span style="font-size: 8.5pt;">UNIDAD DE CONTROL Y MANTENIMIENTO VEHICULAR</span></td>
        </tr>
    </table>

    <p style="margin-top: 10px;">EN LA CIUDAD DE GUADALUPE, ZAC., SIENDO LAS {!! $u($fecha?->format('H:i'), '______') !!} HORAS DEL DÍA {!! $u($fecha?->locale('es')->isoFormat('D [DE] MMMM [DE] YYYY')) !!}, SE REUNEN EN LAS OFICINAS QUE OCUPA EL ALMACÉN DE LA UNIDAD DE CONTROL Y MANTENIMIENTO VEHICULAR DE LA PRESIDENCIA DE GUADALUPE, ZACATECAS, UBICADAS EN: CALLE DEL MARQUES S/N, COLONIA LA CONDESA, DE LA CIUDAD DE GUADALUPE, ZACATECAS, POR “EL MUNICIPIO” EL(LA) C. {!! $u($m->acta_recibe) !!} Y EL PROPIO DESIGNADO POR EL(LA) PROVEEDOR(A), C. {!! $u($m->acta_entrega) !!}, PARA REALIZAR LA ENTREGA DE LAS SIGUIENTES REFACCIONES Y/O SERVICIOS:</p>

    <table class="conceptos">
        <tr>
            <th style="width: 10%;">CANTIDAD</th><th>REFACCIONES Y/O SERVICIOS (DESCRIPCIÓN GENERAL)</th>
            <th style="width: 16%;">MARCA Y/0 MODELO</th><th style="width: 14%;">PRESENTACIÓN</th><th style="width: 10%;">GARANTÍA (Días)</th>
        </tr>
        @foreach ($filas as $c)
            <tr>
                <td class="c">{{ $c['cantidad'] ?? '' }}</td>
                <td class="mayus">{{ $c['descripcion'] ?? '' }}</td>
                <td class="c mayus">{{ $c['marca'] ?? '' }}</td>
                <td class="c mayus">{{ $c['presentacion'] ?? '' }}</td>
                <td class="c">{{ $c['garantia'] ?? '' }}</td>
            </tr>
        @endforeach
    </table>

    <p style="margin-top: 10px;">BIENES Y/O SERVICIOS SOLICITADOS POR LA UNIDAD ADMINISTRATIVA DE: {!! $u($m->unidadAdministrativa?->nombre) !!} MEDIANTE OFICIO Y/O REQUISICIÓN No. {!! $u($req?->folio_completo, '___________') !!}, Y QUE FUERON ADJUDICADOS MEDIANTE ORDEN DE COMPRA Y/O PEDIDO No. {!! $u($orden?->folio_completo, '______________') !!}, DE FECHA {!! $u($orden?->fecha?->format('d/m/Y'), '_________________') !!}, POR UN MONTO TOTAL DE $ {!! $u($costo > 0 ? number_format($costo, 2) : null) !!}</p>
    <p>LETRA {!! $u($costo > 0 ? $letra : null, '________________________________________________________________________________') !!}</p>

    <p>POR LO QUE EL (LA) PROVEEDOR(A): {!! $u($proveedor) !!} MANIFIESTA BAJO PROTESTA DE DECIR VERDAD, QUE LOS BIENES, ARTÍCULOSY/O SERVICIOS QUE EN ESTE MOMENTO ENTREGA A EL MUNICIPIO, CUMPLEN EN CANTIDAD Y ESPECIFICACIONES TÉCNICAS REQUERIDAS EN LA ORDEN Y/O PEDIDO No. {!! $u($orden?->folio_completo, '_________________') !!}, POR LO QUE EL(LA) PROVEEDOR(A) QUEDA OBLIGADO(A) A RESPONDER ANTE EL MUNICIPIO DE GUADALUPE, ZACATECAS, RESPECTO DE LOS VICIOS OCULTOS Y/O DEFECTOS DE FABRICACIÓN, ESTÁNDARES DE CALIDAD, PEDIMENTOS DE IMPORTACIÓN, NORMAS DE SEGURIDAD Y DEMÁS DISPOSICIONES APLICABLES; ASÍ MISMO EL(LA) PROVEEDOR(A) QUEDA OBLIGADO A RESPONDER ANTE LAS AUTORIDADES COMPETENTES POR LA RESPONSABILIDAD QUE LLEGARE A RESULTAR EN EL SUPUESTO DE INFRINGIR PATENTES, MARCAS, DERECHOS DE AUTOR O DE PROPIEDAD INTELECTUAL.</p>

    <p class="b" style="margin-bottom: 2px;">DE LAS GARANTIAS:</p>
    <p style="margin-top: 0;">“EL MUNICIPIO” PODRÁ SOLICITAR A EL (LA) PROVEEDOR(A) LA DEVOLUCIÓN DE LOS BIENESY/O SERVICIOS, CUANDO ÉSTOS PRESENTEN VICIOS OCULTOS O DEFECTOS DE FABRICACIÓN O BIEN POR NO CUMPLIR CON LAS ESPECIFICACIONES TÉCNICAS SOLICITADAS EN EL PEDIDOY/U ORDEN DE PRESTACIÓN DE SERVICIOS, POR CAUSAS IMPUTABLES A EL(LA) PROVEEDOR(A). EN CASO DE NEGATIVA POR PARTE DE EL(LA) PROVEEDOR(A), SE HARÁ EXIGIBLE LA GARANTÍA DE CUMPLIMIENTO DEL CONTRATO CUANDO EXISTIERE LA MISMA, EN CASO CONTRARIO SE PROCEDERÁ A LA RESCISIÓN DEL PEDIDO Y/U ORDEN DE PRESTACIÓN DE SERVICIOSY/O CONTRATO RESPECTIVO SIN RESPONSABILIDAD PARA “EL MUNICIPIO”.</p>
    <p>EN EL SUPUESTO MENCIONADO EN EL PÁRRAFO ANTERIOR, EL(LA) PROVEEDOR(A) SE OBLIGA A RESTITUIR A “EL MUNICIPIO”, LOS BIENESY/O SERVICIOS A ENTERA SATISFACCIÓN DE LA MISMA, A MÁS TARDAR DENTRO DE LOS TRES DÍAS HÁBILES SIGUIENTES A LA NOTIFICACIÓN QUE LE REALICE “EL MUNICIPIO”.</p>

    <table style="width: 100%; margin-top: 34px; page-break-inside: avoid;">
        <tr class="c">
            <td style="width: 44%; vertical-align: bottom;">
                <div class="mayus">{{ $m->acta_recibe }}</div>
                <div style="border-top: 0.8px dotted #000; padding-top: 3px;" class="b">POR “EL MUNICIPIO”<br>NOMBRE, FIRMA Y SELLO DE QUIEN RECIBE</div>
            </td>
            <td style="width: 12%;"></td>
            <td style="vertical-align: bottom;">
                <div class="mayus">{{ $m->acta_entrega }}</div>
                <div style="border-top: 0.8px dotted #000; padding-top: 3px;" class="b">POR “EL/LA PROVEEDOR(A)<br>NOMBRE Y FIRMA DE QUIEN ENTREGA</div>
            </td>
        </tr>
    </table>

    <div class="nota">*Nota: La recepción, resguardo y destino final de los bienes y/o servicios se desprenden de la presente acta de entrega – recepción, es responsabilidad del titular de la Unidad Administrativa solicitante y receptora de los mismos, así como la integración de expediente unitario que justifique la necesidad de la adquisición y el destino final de los mismos ante cualquier autoridad fiscalizadora municipal, estatal o federal.</div>
</body>
</html>
