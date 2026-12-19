<?php

namespace App\Services;

use App\Models\EgresoUnidadAdministrativa;
use App\Models\NominaDepartamento;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Deducciones de la lista de raya de CONTPAQi (NominaContpaqi::leerNomina) en un Excel de tres hojas: por concepto,
 * por secretaría y por empleado (una columna por concepto). Los importes van con el signo de la lista de raya.
 */
final class ExcelDeducciones
{
    /**
     * Columnas informativas de la lista de raya, que no suman a *TOTAL* *DEDUCCIONES*: el desglose de «Cuotas al IMSS.»
     * y el ISR antes del subsidio con su subsidio (ya netos en «I.S.R. (mes)»). Sumarlas duplicaría el descuento.
     */
    private const INFORMATIVAS = '/^(Ret\. (Inv|Cesant|Enf)|I\.S\.R\. antes de Subs|Subs al Empleo acreditado)/iu';

    private const IMPORTE = '#,##0.00;[Red]-#,##0.00';

    /** @param  array<int, array<string, mixed>>  $hojas */
    public function descargar(array $hojas, string $titulo, string $archivo): StreamedResponse
    {
        $unidadDe = NominaDepartamento::pluck('id_cat_egreso_unidad_administrativa', 'clave');
        $unidades = EgresoUnidadAdministrativa::whereIn('id_cat_egreso_unidad_administrativa', $unidadDe->filter()->unique())
            ->get(['id_cat_egreso_unidad_administrativa', 'clave', 'nombre'])->keyBy('id_cat_egreso_unidad_administrativa');

        $conceptos = $porConcepto = $porSecretaria = $empleados = [];
        foreach ($hojas as $hoja) {
            $nombres = collect($hoja['departamentos'])->pluck('nombre', 'clave');
            foreach ($hoja['detalle'] as $e) {
                $e['deducciones'] = array_filter($e['deducciones'], fn ($c) => ! preg_match(self::INFORMATIVAS, $c), ARRAY_FILTER_USE_KEY);
                $unidad = $unidades[$unidadDe[$e['departamento']] ?? 0] ?? null;
                $secretaria = $unidad ? trim($unidad->clave).' '.trim($unidad->nombre) : 'SIN SECRETARÍA ASIGNADA';
                foreach ($e['deducciones'] as $concepto => $importe) {
                    $conceptos[$concepto] = true;
                    $porConcepto["{$hoja['hoja']}|{$concepto}"] ??= [$hoja['hoja'], $concepto, 0, 0.0];
                    $porConcepto["{$hoja['hoja']}|{$concepto}"][2]++;
                    $porConcepto["{$hoja['hoja']}|{$concepto}"][3] += $importe;
                    $porSecretaria["{$secretaria}|{$concepto}"] ??= [$secretaria, $concepto, 0, 0.0];
                    $porSecretaria["{$secretaria}|{$concepto}"][2]++;
                    $porSecretaria["{$secretaria}|{$concepto}"][3] += $importe;
                }
                $empleados[] = ['datos' => [$hoja['hoja'], $secretaria, trim($e['departamento'].' '.($nombres[$e['departamento']] ?? '')), $e['codigo'], $e['nombre']], ...$e];
            }
        }
        $conceptos = array_keys($conceptos);
        ksort($porSecretaria);
        $redondear = fn (array $f) => [$f[0], $f[1], $f[2], round($f[3], 2)];

        $libro = ExcelTabla::libro('Deducciones por concepto', $titulo, ['Nómina', 'Deducción', 'Empleados', 'Importe'],
            array_map($redondear, $porConcepto), [3 => '#,##0', 4 => self::IMPORTE], [4], [22, 46, 12, 18]);
        $secretarias = ExcelTabla::libro('Deducciones por secretaría', $titulo, ['Secretaría', 'Deducción', 'Empleados', 'Importe'],
            array_map($redondear, $porSecretaria), [3 => '#,##0', 4 => self::IMPORTE], [4], [52, 46, 12, 18]);
        $libro->addExternalSheet($secretarias->getActiveSheet());

        $n = count($conceptos);
        $importes = range(6, 6 + $n);
        $detalle = ExcelTabla::libro('Deducciones por empleado', $titulo, ['Nómina', 'Secretaría', 'Departamento', 'Código', 'Empleado', ...$conceptos, 'Total deducciones'],
            array_map(fn ($e) => [
                ...$e['datos'],
                ...array_map(fn ($c) => isset($e['deducciones'][$c]) ? round($e['deducciones'][$c], 2) : null, $conceptos),
                round($e['total'], 2),
            ], $empleados),
            array_fill_keys($importes, self::IMPORTE), $importes, [18, 40, 40, 10, 40, ...array_fill(0, $n, 15), 18]);
        $libro->addExternalSheet($detalle->getActiveSheet());
        $libro->setActiveSheetIndex(0);

        return response()->streamDownload(
            fn () => (new Xlsx($libro))->save('php://output'),
            $archivo,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }
}
