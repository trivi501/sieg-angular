<?php

namespace App\Services;

use App\Models\Auditoria;
use App\Models\EgresoUnidadAdministrativa;
use App\Models\NominaConceptoPartida;
use App\Models\NominaDepartamento;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * CLC de nómina por secretaría a partir de dos archivos:
 *  - El de partidas ("Para Nuevo Programa"): hoja Percepciones con la cuenta presupuestal (partida) en la columna A y,
 *    debajo, los conceptos de nómina que van en ella (ID en B, nombre en C). Los bloques "FONDO IV" (Seguridad
 *    Pública operativa) se pagan con la fuente de Fondo IV; el resto con Participaciones.
 *  - La lista de raya de CONTPAQi (forma tabular), una hoja por tipo de nómina: los conceptos son los encabezados de
 *    la fila "Código | Empleado | ...", los empleados vienen agrupados bajo "Departamento NNNN NOMBRE".
 *
 * De la lista de raya se suman, por departamento, las percepciones (antes de "*TOTAL* *PERCEPCIONES*") y las
 * deducciones que el archivo de partidas acumula a una partida (ajuste al neto e inasistencias, que restan). Las demás
 * deducciones (ISR, cuotas, préstamos) son retenciones y no van en la CLC. Cada departamento se acomoda en su
 * secretaría (unidad administrativa) y queda un renglón por secretaría, fuente, proyecto y partida.
 */
final class NominaContpaqi
{
    public const FUENTE_GENERAL = '561';

    public const FUENTE_FONDO_IV = '512';

    /** Proyecto si la línea no está en el presupuesto de la unidad (Control Presupuestal lo verá sin suficiencia). */
    private const PROYECTO_DEFECTO = [self::FUENTE_GENERAL => '101001', self::FUENTE_FONDO_IV => '502001'];

    /** Equivalencia sugerida departamento de CONTPAQi → clave de unidad: [desde, hasta, clave]; gana la primera. */
    private const SUGERENCIAS = [
        [1000, 1499, '140'], [1500, 1999, '130'],
        [2200, 2299, 'C10'], [2000, 2199, '120'],
        [3999, 3999, '310'], [3000, 3998, '210'],
        [4000, 4199, '420'], [4200, 4499, '430'], [4500, 4999, 'F10'],
        [5000, 5999, '310'],
        [6000, 6499, '610'], [6500, 6999, 'E10'],
        [7000, 7499, '520'], [7500, 7999, '710'],
        [8000, 8999, '530'],
        [9000, 9099, '810'], [9100, 9199, 'J10'], [9200, 9299, 'D10'], [9300, 9399, 'K10'], [9400, 9499, 'L10'],
    ];

    private const PALABRAS_VACIAS = ['A', 'AL', 'DE', 'DEL', 'LA', 'LAS', 'EL', 'LOS', 'Y'];

    /**
     * Lee el archivo de partidas.
     *
     * @return array{conceptos: array<int, array<string, mixed>>, avisos: string[]}
     */
    public static function leerPartidas(string $ruta): array
    {
        $libro = self::libro($ruta);
        $hoja = $libro->getSheetByName('Percepciones') ?? $libro->getSheet(0);
        $conceptos = [];
        $avisos = [];
        [$partida, $nombre, $fondoIv] = [null, null, false];
        foreach ($hoja->toArray(null, true, false, false) as $i => $fila) {
            $a = self::texto($fila[0] ?? null);
            if ($a !== null && preg_match('/^(\d{4})\s+(.+)$/u', $a, $m)) {
                [$partida, $nombre] = [$m[1], mb_strtoupper(trim($m[2]))];
                $fondoIv = (bool) preg_match('/\bFONDO\s*IV\b|\bFIV\b/u', $nombre);
            }
            $concepto = self::texto($fila[2] ?? null);
            if ($concepto === null || $partida === null) {
                continue;
            }
            $clave = self::clave($concepto);
            if (isset($conceptos[$clave])) {
                if ($conceptos[$clave]['partida'] !== $partida || $conceptos[$clave]['fondo_iv'] !== $fondoIv) {
                    $avisos[] = 'Fila '.($i + 1).": «{$concepto}» ya estaba en la partida {$conceptos[$clave]['partida']}; se queda en esa.";
                }

                continue;
            }
            $conceptos[$clave] = [
                'concepto_id' => self::texto($fila[1] ?? null),
                'concepto' => mb_substr($concepto, 0, 200),
                'clave' => $clave,
                'partida' => $partida,
                'partida_nombre' => mb_substr($nombre, 0, 200),
                'fuente' => $fondoIv ? self::FUENTE_FONDO_IV : self::FUENTE_GENERAL,
                'fondo_iv' => $fondoIv,
            ];
        }

        return ['conceptos' => array_values($conceptos), 'avisos' => $avisos];
    }

    /**
     * Lee la lista de raya: por hoja, sus departamentos con lo que suma cada concepto.
     *
     * @return array{hojas: array<int, array<string, mixed>>, errores: string[]}
     */
    public static function leerNomina(string $ruta): array
    {
        $hojas = [];
        $errores = [];
        foreach (self::libro($ruta)->getAllSheets() as $hoja) {
            $filas = $hoja->toArray(null, true, false, false);
            $encabezado = null;
            foreach (array_slice($filas, 0, 30, true) as $n => $fila) {
                if (self::clave((string) ($fila[0] ?? '')) === 'CODIGO' && self::clave((string) ($fila[1] ?? '')) === 'EMPLEADO') {
                    $encabezado = $n;
                    break;
                }
            }
            if ($encabezado === null) {
                $errores[] = "Hoja «{$hoja->getTitle()}»: no tiene el encabezado «Código | Empleado» de la lista de raya; se omitió.";

                continue;
            }

            // Columnas de concepto: percepciones hasta *TOTAL* *PERCEPCIONES*, deducciones hasta *TOTAL* *DEDUCCIONES*.
            $columnas = [];
            $tipo = 'percepcion';
            [$colTotal, $colDeducciones, $periodo] = [null, null, null];
            foreach ($filas[$encabezado] as $c => $titulo) {
                $titulo = self::texto($titulo);
                if ($c < 2 || $titulo === null) {
                    continue;
                }
                $k = self::clave($titulo);
                if ($k === 'TOTALPERCEPCIONES') {
                    [$tipo, $colTotal] = ['deduccion', $c];

                    continue;
                }
                if ($k === 'TOTALDEDUCCIONES') {
                    $colDeducciones = $c;

                    continue;
                }
                if (str_starts_with($k, 'TOTAL') || str_starts_with($k, 'OTRAS') || $k === 'NETO') {
                    continue;
                }
                $columnas[$c] = ['concepto' => $titulo, 'tipo' => $tipo];
            }
            foreach (array_slice($filas, 0, $encabezado, true) as $fila) {
                foreach ($fila as $v) {
                    if (is_string($v) && str_starts_with(trim($v), 'Periodo')) {
                        $periodo = trim(preg_replace('/\s+/', ' ', $v));
                    }
                }
            }

            $departamentos = [];
            [$actual, $empleados, $percepciones] = [null, 0, 0.0];
            $detalle = []; // deducciones de cada empleado (para ExcelDeducciones)
            foreach ($filas as $n => $fila) {
                if ($n <= $encabezado) {
                    continue;
                }
                $a = self::texto($fila[0] ?? null);
                if ($a !== null && preg_match('/^Departamento\s+(\S+)\s*(.*)$/iu', $a, $m)) {
                    $actual = $m[1];
                    $departamentos[$actual] ??= ['clave' => $actual, 'nombre' => mb_strtoupper(trim($m[2])), 'empleados' => 0, 'importes' => []];

                    continue;
                }
                if ($a === null || ! preg_match('/^\d/', $a)) {
                    continue;
                }
                if ($actual === null) {
                    $errores[] = "Hoja «{$hoja->getTitle()}», fila ".($n + 1).': empleado fuera de un departamento; se omitió.';

                    continue;
                }
                $deducciones = [];
                foreach ($columnas as $c => $col) {
                    if ($col['tipo'] === 'deduccion' && ($v = self::numero($fila[$c] ?? null)) != 0) {
                        $deducciones[$col['concepto']] = ($deducciones[$col['concepto']] ?? 0) + $v;
                    }
                }
                $detalle[] = ['departamento' => $actual, 'codigo' => $a, 'nombre' => self::texto($fila[1] ?? null) ?? '', 'deducciones' => $deducciones,
                    'total' => $colDeducciones !== null ? self::numero($fila[$colDeducciones] ?? null) : array_sum($deducciones)];
                $departamentos[$actual]['empleados']++;
                $empleados++;
                foreach ($columnas as $c => $col) {
                    $v = self::numero($fila[$c] ?? null);
                    if ($v != 0) {
                        $departamentos[$actual]['importes'][$c] = ($departamentos[$actual]['importes'][$c] ?? 0) + $v;
                    }
                }
                $percepciones += $colTotal !== null ? self::numero($fila[$colTotal] ?? null) : 0;
            }

            $hojas[] = [
                'hoja' => $hoja->getTitle(),
                'periodo' => $periodo,
                'empleados' => $empleados,
                'total_percepciones' => round($percepciones, 2),
                'columnas' => $columnas,
                'departamentos' => array_values($departamentos),
                'detalle' => $detalle,
            ];
        }

        return ['hojas' => $hojas, 'errores' => $errores];
    }

    /**
     * Acomoda la nómina leída con los catálogos. Da de alta (con equivalencia sugerida) los departamentos nuevos.
     *
     * @return array{renglones: array<int, array<string, mixed>>, secretarias: array<int, array<string, mixed>>, hojas: array<int, array<string, mixed>>, sin_partida: array<int, array<string, mixed>>, sin_unidad: array<int, array<string, mixed>>, sin_presupuesto: array<int, array<string, mixed>>, cambios_fuente: array<int, array<string, mixed>>, periodo: ?string}
     */
    public static function armar(array $leido): array
    {
        $catalogo = NominaConceptoPartida::all()->keyBy('clave');
        $unidades = EgresoUnidadAdministrativa::where('activo', true)->orderByDesc('año')->get(['id_cat_egreso_unidad_administrativa', 'clave', 'nombre'])
            ->unique(fn ($u) => trim((string) $u->clave))->keyBy('id_cat_egreso_unidad_administrativa');
        $departamentos = self::departamentos($leido['hojas'], $unidades);

        $acumulado = []; // unidad|fuente|partida => datos
        $sinPartida = [];
        $sinUnidad = [];
        $resumenHojas = [];
        foreach ($leido['hojas'] as $hoja) {
            // Concepto de cada columna en el catálogo; los "... SP" sin renglón propio toman el del concepto base con Fondo IV.
            $mapa = [];
            foreach ($hoja['columnas'] as $c => $col) {
                $concepto = $catalogo[self::clave($col['concepto'])] ?? null;
                $fondoIv = $concepto?->fondo_iv ?? false;
                if (! $concepto && preg_match('/^(.*\S)\s+SP$/iu', $col['concepto'], $m) && ($base = $catalogo[self::clave($m[1])] ?? null)) {
                    [$concepto, $fondoIv] = [$base, true];
                }
                $mapa[$c] = $concepto ? ['partida' => $concepto->partida, 'partida_nombre' => $concepto->partida_nombre,
                    'fuente' => $fondoIv ? self::FUENTE_FONDO_IV : $concepto->fuente] : null;
            }

            $enClc = 0.0;
            foreach ($hoja['departamentos'] as $d) {
                $depto = $departamentos[$d['clave']] ?? null;
                $unidad = $depto?->id_cat_egreso_unidad_administrativa ? $unidades[$depto->id_cat_egreso_unidad_administrativa] ?? null : null;
                foreach ($d['importes'] as $c => $importe) {
                    $col = $hoja['columnas'][$c];
                    $destino = $mapa[$c];
                    if (! $destino) {
                        // Las deducciones que no acumulan a una partida son retenciones: no van en la CLC.
                        if ($col['tipo'] === 'percepcion') {
                            $k = $hoja['hoja'].'|'.$col['concepto'];
                            $sinPartida[$k] ??= ['hoja' => $hoja['hoja'], 'concepto' => $col['concepto'], 'importe' => 0.0];
                            $sinPartida[$k]['importe'] += $importe;
                        }

                        continue;
                    }
                    $importe = $col['tipo'] === 'deduccion' ? -$importe : $importe;
                    if (! $unidad) {
                        $sinUnidad[$d['clave']] ??= ['clave' => $d['clave'], 'nombre' => $d['nombre'], 'importe' => 0.0];
                        $sinUnidad[$d['clave']]['importe'] += $importe;

                        continue;
                    }
                    $clave = trim((string) $unidad->clave);
                    $k = "{$clave}|{$destino['fuente']}|{$destino['partida']}";
                    $acumulado[$k] ??= ['id_cat_egreso_unidad_administrativa' => $unidad->id_cat_egreso_unidad_administrativa, 'unidad_clave' => $clave,
                        'unidad' => $unidad->nombre, 'fuente' => $destino['fuente'], 'partida' => $destino['partida'],
                        'partida_nombre' => $destino['partida_nombre'], 'importe' => 0.0, 'conceptos' => []];
                    $acumulado[$k]['importe'] += $importe;
                    $acumulado[$k]['conceptos'][$col['concepto']] = true;
                    $enClc += $importe;
                }
            }
            $resumenHojas[] = ['hoja' => $hoja['hoja'], 'periodo' => $hoja['periodo'], 'empleados' => $hoja['empleados'],
                'departamentos' => count($hoja['departamentos']), 'total_percepciones' => $hoja['total_percepciones'], 'en_clc' => round($enClc, 2)];
        }

        // Proyecto de cada renglón: el de la línea del presupuesto de la unidad con esa fuente y partida.
        $lineas = app(PresupuestoService::class)->lineas(collect($acumulado)->pluck('unidad_clave')->unique()->values()->all());
        $porLinea = $lineas->groupBy(fn ($l) => "{$l['unidad_clave']}|{$l['fuente']}|{$l['partida']}");
        $proyectoUnidad = $lineas->filter(fn ($l) => PresupuestoService::esCapitulo1000($l['partida']))
            ->groupBy(fn ($l) => "{$l['unidad_clave']}|{$l['fuente']}")->map(fn ($ls) => $ls->countBy('proyecto')->sortDesc()->keys()->first());

        // Misma partida en la unidad con cualquier fuente: si no existe con la fuente del concepto (p. ej. Fondo IV) pero
        // sí con otra, se carga a esa línea del presupuesto y se avisa.
        $porPartida = $lineas->groupBy(fn ($l) => "{$l['unidad_clave']}|{$l['partida']}");

        $final = []; // unidad|fuente|proyecto|partida => renglón
        $cambiosFuente = [];
        foreach ($acumulado as $k => $r) {
            $linea = ($porLinea[$k] ?? collect())->sortByDesc('disponible')->first();
            if (! $linea && ($otra = ($porPartida["{$r['unidad_clave']}|{$r['partida']}"] ?? collect())->sortByDesc('disponible')->first())) {
                $cambiosFuente[] = ['unidad_clave' => $r['unidad_clave'], 'unidad' => $r['unidad'], 'partida' => $r['partida'],
                    'conceptos' => implode(', ', array_keys($r['conceptos'])), 'fuente_concepto' => $r['fuente'],
                    'fuente' => $otra['fuente'], 'proyecto' => $otra['proyecto'], 'importe' => round($r['importe'], 2)];
                [$linea, $r['fuente']] = [$otra, $otra['fuente']];
            }
            $proyecto = $linea['proyecto'] ?? $proyectoUnidad["{$r['unidad_clave']}|{$r['fuente']}"] ?? self::PROYECTO_DEFECTO[$r['fuente']] ?? '101001';
            $clave = "{$r['unidad_clave']}|{$r['fuente']}|{$proyecto}|{$r['partida']}";
            if (isset($final[$clave])) {
                $final[$clave]['importe'] += $r['importe'];
                $final[$clave]['conceptos'] += $r['conceptos'];

                continue;
            }
            $final[$clave] = [...$r, 'proyecto' => $proyecto, 'linea' => $linea];
        }

        $renglones = [];
        $sinPresupuesto = [];
        foreach ($final as $r) {
            $importe = round($r['importe'], 2);
            if (abs($importe) < 0.005) {
                continue;
            }
            $linea = $r['linea'];
            // El nombre de la partida como está en el presupuesto (el del archivo de partidas puede venir abreviado).
            $nombre = rtrim($linea['nombre_partida'] ?? $r['partida_nombre'], '.') ?: $r['partida_nombre'];
            $renglon = [...collect($r)->except(['conceptos', 'linea'])->all(), 'importe' => $importe, 'partida_nombre' => $nombre,
                'concepto' => mb_substr($nombre.': '.implode(', ', array_keys($r['conceptos'])), 0, 300),
                'en_presupuesto' => $linea !== null, 'disponible' => $linea['disponible'] ?? null];
            if (! $linea) {
                $sinPresupuesto[] = collect($renglon)->only(['unidad_clave', 'unidad', 'fuente', 'proyecto', 'partida', 'partida_nombre', 'importe'])->all();
            }
            $renglones[] = $renglon;
        }
        usort($renglones, fn ($a, $b) => [$a['unidad_clave'], $a['fuente'], $a['partida']] <=> [$b['unidad_clave'], $b['fuente'], $b['partida']]);

        $secretarias = collect($renglones)->groupBy('unidad_clave')->map(fn (Collection $rs, $clave) => [
            'unidad_clave' => (string) $clave, // groupBy convierte claves numéricas (710) en enteros
            'unidad' => $rs->first()['unidad'],
            'renglones' => $rs->count(),
            'total' => round($rs->sum('importe'), 2),
            'por_fuente' => $rs->groupBy('fuente')->map(fn ($x) => round($x->sum('importe'), 2)),
        ])->values()->all();

        return [
            'renglones' => $renglones,
            'secretarias' => $secretarias,
            'hojas' => $resumenHojas,
            'sin_partida' => array_values(array_map(fn ($x) => [...$x, 'importe' => round($x['importe'], 2)], $sinPartida)),
            'sin_unidad' => array_values(array_map(fn ($x) => [...$x, 'importe' => round($x['importe'], 2)], $sinUnidad)),
            'sin_presupuesto' => $sinPresupuesto,
            'cambios_fuente' => $cambiosFuente,
            'periodo' => $leido['hojas'][0]['periodo'] ?? null,
        ];
    }

    /**
     * Reemplaza el catálogo de conceptos por partida con lo leído del archivo de partidas.
     *
     * @param  array<int, array<string, mixed>>  $conceptos
     */
    public static function guardarPartidas(array $conceptos, string $archivo, ?int $userId): void
    {
        Auditoria::enLote("Archivo de partidas de nómina ({$archivo})", fn () => DB::transaction(function () use ($conceptos, $archivo, $userId) {
            NominaConceptoPartida::query()->delete();
            foreach ($conceptos as $c) {
                NominaConceptoPartida::create([...$c, 'archivo' => mb_substr($archivo, 0, 255), 'user_id' => $userId]);
            }
        }));
    }

    /**
     * Lo que impide generar los renglones de la nómina con lo armado (vacío si se puede).
     *
     * @return string[]
     */
    public static function errores(array $armado): array
    {
        $errores = [];
        if ($armado['sin_partida']) {
            $errores[] = 'Hay percepciones sin partida en el archivo de partidas: '
                .collect($armado['sin_partida'])->map(fn ($x) => "{$x['concepto']} ({$x['hoja']})")->implode(', ').'. Agrégalas y vuelve a subir el archivo de partidas.';
        }
        if ($armado['sin_unidad']) {
            $errores[] = 'Asigna la secretaría de los departamentos (Trámite → CLC de nómina por secretaría, paso 2): '
                .collect($armado['sin_unidad'])->map(fn ($x) => "{$x['clave']} {$x['nombre']}")->implode(', ').'.';
        }
        if (! $errores && ! $armado['renglones']) {
            $errores[] = 'La nómina no tiene importes para la CLC.';
        }
        if ($negativo = collect($armado['renglones'])->firstWhere('importe', '<=', 0)) {
            $errores[] = "La partida {$negativo['partida']} de la unidad {$negativo['unidad_clave']} queda en $".number_format($negativo['importe'], 2).': revisa los ajustes de esa secretaría.';
        }

        return $errores;
    }

    /**
     * Los renglones como los guarda la nómina (NominaRenglon).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function renglonesNomina(array $armado): array
    {
        return array_map(fn ($r) => collect($r)->only(['id_cat_egreso_unidad_administrativa', 'unidad_clave', 'fuente', 'proyecto', 'partida', 'concepto', 'importe'])->all(), $armado['renglones']);
    }

    /** Avisos de lo armado que no impiden generar (cambios de fuente y partidas sin línea en el presupuesto). */
    public static function avisos(array $armado): string
    {
        $avisos = [];
        foreach ($armado['cambios_fuente'] as $x) {
            $avisos[] = "{$x['unidad_clave']} partida {$x['partida']} ({$x['conceptos']}) se cargó a la fuente {$x['fuente']}, proy. {$x['proyecto']}: con la fuente {$x['fuente_concepto']} no existe en el presupuesto";
        }
        if ($armado['sin_presupuesto']) {
            $avisos[] = count($armado['sin_presupuesto']).' partida(s) no existen en el presupuesto de su secretaría ('
                .collect($armado['sin_presupuesto'])->map(fn ($x) => "{$x['unidad_clave']} {$x['partida']}")->implode(', ').'): Control Presupuestal las verá sin suficiencia';
        }

        return $avisos ? ' Avisos: '.implode('; ', $avisos).'.' : '';
    }

    /** Clave de unidad sugerida para un departamento de CONTPAQi (por su número). */
    public static function sugerencia(string $departamento): ?string
    {
        if (! ctype_digit($departamento)) {
            return null;
        }
        $n = (int) $departamento;
        foreach (self::SUGERENCIAS as [$desde, $hasta, $clave]) {
            if ($n >= $desde && $n <= $hasta) {
                return $clave;
            }
        }

        return null;
    }

    /** Nombre normalizado para cruzar conceptos: sin acentos, sin paréntesis, sin artículos ni signos. */
    public static function clave(string $texto): string
    {
        $t = strtr(mb_strtoupper(trim($texto)), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
        $t = preg_replace('/\(.*?\)/u', ' ', $t);
        $palabras = preg_split('/[^A-Z0-9]+/', $t, -1, PREG_SPLIT_NO_EMPTY);

        return implode('', array_diff($palabras, self::PALABRAS_VACIAS));
    }

    /** @return Collection<string, NominaDepartamento> por clave; da de alta los nuevos con su equivalencia sugerida. */
    private static function departamentos(array $hojas, Collection $unidades): Collection
    {
        $leidos = collect($hojas)->flatMap(fn ($h) => $h['departamentos'])->unique('clave');
        $existentes = NominaDepartamento::whereIn('clave', $leidos->pluck('clave'))->get()->keyBy('clave');
        $porClave = $unidades->keyBy(fn ($u) => trim((string) $u->clave));
        foreach ($leidos as $d) {
            if (! isset($existentes[$d['clave']])) {
                $sugerida = ($c = self::sugerencia($d['clave'])) ? $porClave[$c] ?? null : null;
                $existentes[$d['clave']] = NominaDepartamento::create(['clave' => $d['clave'], 'nombre' => mb_substr($d['nombre'], 0, 200),
                    'id_cat_egreso_unidad_administrativa' => $sugerida?->id_cat_egreso_unidad_administrativa, 'confirmado' => false]);
            }
        }

        return $existentes;
    }

    private static function libro(string $ruta): Spreadsheet
    {
        $lector = IOFactory::createReaderForFile($ruta);
        $lector->setReadDataOnly(true);

        return $lector->load($ruta);
    }

    private static function numero(mixed $valor): float
    {
        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }
        $texto = str_replace([',', '$', ' '], '', trim((string) $valor));

        return is_numeric($texto) ? (float) $texto : 0.0;
    }

    private static function texto(mixed $valor): ?string
    {
        if (is_float($valor) && floor($valor) === $valor) {
            $valor = (int) $valor;
        }
        $texto = trim(preg_replace('/\s+/u', ' ', (string) $valor));

        return $texto === '' ? null : $texto;
    }
}
