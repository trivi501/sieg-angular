<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EgresoFuenteFinanciamiento;
use App\Models\EgresoObjetoGasto;
use App\Models\EgresoProyecto;
use App\Models\EgresoRequisicion;
use App\Models\EgresoUnidadAdministrativa;
use App\Models\Vehiculo;
use App\Models\VehiculoMantenimiento;
use App\Models\VehiculoMantenimientoFoto;
use App\Services\ExcelTabla;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Mantenimiento vehicular: se recibe el vehículo en el taller (queda "En taller"), desde ahí se hace la
 * requisición a nombre de su secretaría de resguardo y al terminar se entrega (vuelve a "En servicio").
 * SIEG: VehiculoMantenimientoController, respondiendo JSON.
 */
class VehiculoMantenimientoController extends Controller
{
    public const AGRUPACIONES = [
        'secretaria' => 'Secretaría', 'vehiculo' => 'Vehículo', 'partida' => 'Partida',
        'fuente' => 'Fuente de financiamiento', 'partida_fuente' => 'Partida y fuente', 'proyecto' => 'Cuenta o proyecto',
    ];

    /** Agrupaciones que reparten el costo entre los conceptos (partidas y fuentes) de la requisición. */
    private const PRESUPUESTALES = ['partida', 'fuente', 'partida_fuente', 'proyecto'];

    /** Agrupaciones que muestran qué servicios forman cada fila (bitácora por área y por cuenta o proyecto). */
    private const CON_DESGLOSE = ['secretaria', 'partida', 'fuente', 'partida_fuente', 'proyecto'];

    private const SITUACIONES = [
        'pagado' => 'Pagado', 'comprometido' => 'Comprometido', 'estimado' => 'Estimado',
        'cancelado' => 'Cancelado', 'sin_requisicion' => 'Sin requisición',
    ];

    /** Encabezado de la 2.ª columna (subgrupo) en las agrupaciones que la llevan. */
    private const SUBGRUPO = ['vehiculo' => 'Secretaría', 'partida_fuente' => 'Fuente de financiamiento'];

    private const FORMATO_IMPORTE = '#,##0.00;[Red]-#,##0.00';

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->only('buscar', 'estado');

        $mantenimientos = VehiculoMantenimiento::query()
            ->with(['vehiculo', 'unidadAdministrativa:id_cat_egreso_unidad_administrativa,clave,nombre', 'departamento:id,nombre',
                'requisicion:id_tb_egreso_requisicion,folio_completo,id_cat_egreso_requisicion_estado', 'requisicion.catEgresoRequisicionEstado', 'usuario:id,name'])
            // Las solicitudes por recibir (y las aprobadas) van aparte (porRecibir); canceladas y no procede solo con su filtro.
            ->when(filled($filtros['estado'] ?? null), fn ($q) => $q->where('estado', $filtros['estado']),
                fn ($q) => $q->whereNotIn('estado', [...VehiculoMantenimiento::POR_RECIBIR, 'cancelado', 'no_procede']))
            ->when(filled($filtros['buscar'] ?? null), function ($q) use ($filtros) {
                foreach (preg_split('/\s+/', trim($filtros['buscar'])) as $t) {
                    $like = "%{$t}%";
                    $q->where(fn ($w) => $w->where('folio_completo', 'like', $like)->orWhere('descripcion', 'like', $like)
                        ->orWhereHas('vehiculo', fn ($v) => $v->where('numero_economico', 'like', $like)->orWhere('placas', 'like', $like)
                            ->orWhere('marca', 'like', $like)->orWhere('linea', 'like', $like))
                        ->orWhereHas('unidadAdministrativa', fn ($u) => $u->where('nombre', 'like', $like)->orWhere('clave', 'like', $like)));
                }
            })
            ->orderByDesc('id')->paginate(25)
            ->through(fn (VehiculoMantenimiento $m) => [
                'id' => $m->id,
                'folio' => $m->folio_completo,
                'vehiculo' => $m->textoVehiculo(),
                'secretaria' => $m->unidadAdministrativa ? trim($m->unidadAdministrativa->clave.' '.$m->unidadAdministrativa->nombre) : null,
                'area' => $m->departamento?->nombre,
                'fecha_recepcion' => $m->fecha_recepcion?->toDateString(),
                'kilometraje' => $m->kilometraje,
                'tipo' => VehiculoMantenimiento::TIPOS[$m->tipo] ?? $m->tipo,
                'descripcion' => $m->descripcion,
                'entrega' => $m->entrega,
                'recibio' => $m->usuario?->name,
                'estado' => $m->estado,
                'fecha_entrega' => $m->fecha_entrega?->toDateString(),
                'recibe_entrega' => $m->recibe_entrega,
                'observaciones_entrega' => $m->observaciones_entrega,
                'requisicion_id' => $m->id_tb_egreso_requisicion,
                'requisicion' => $m->requisicion?->folio_completo,
                'requisicion_estado' => $m->requisicion?->catEgresoRequisicionEstado?->descripcion,
                // Cancelada: el taller puede hacer otra que la sustituya.
                'requisicion_cancelada' => (int) $m->requisicion?->id_cat_egreso_requisicion_estado === EgresoRequisicion::CANCELADA,
            ]);

        // Vehículos que se pueden recibir: activos, con secretaría de resguardo y que no estén ya en el taller.
        $vehiculos = Vehiculo::where('activo', true)->whereNotNull('id_cat_egreso_unidad_administrativa')
            ->whereDoesntHave('mantenimientos', fn ($q) => $q->whereIn('estado', VehiculoMantenimiento::ABIERTOS))
            ->with(['unidadAdministrativa:id_cat_egreso_unidad_administrativa,clave,nombre', 'departamento:id,nombre'])
            ->orderBy('numero_economico')->get()
            ->map(fn (Vehiculo $v) => [
                'id' => $v->id,
                'texto' => trim("ECO {$v->numero_economico}".($v->placas ? " · {$v->placas}" : '').' · '.trim("{$v->marca} {$v->linea} {$v->modelo}")),
                'secretaria' => $v->unidadAdministrativa ? trim($v->unidadAdministrativa->clave.' '.$v->unidadAdministrativa->nombre) : null,
                'area' => $v->departamento?->nombre,
            ]);

        // Los que no se pueden recibir y por qué, para que el taller sepa qué corregir en el padrón.
        $noDisponibles = Vehiculo::whereNotIn('id', $vehiculos->pluck('id'))
            ->withExists(['mantenimientos as en_taller' => fn ($q) => $q->where('estado', 'en_taller')])
            ->withExists(['mantenimientos as solicitado' => fn ($q) => $q->whereIn('estado', VehiculoMantenimiento::POR_RECIBIR)])
            ->orderBy('numero_economico')->get()
            ->map(fn (Vehiculo $v) => [
                'texto' => trim("ECO {$v->numero_economico}".($v->placas ? " · {$v->placas}" : '')),
                'motivo' => match (true) {
                    ! $v->activo => 'dado de baja en el padrón',
                    ! $v->id_cat_egreso_unidad_administrativa => 'sin secretaría de resguardo',
                    $v->solicitado => 'tiene una solicitud por recibir',
                    default => 'ya está en el taller',
                },
            ]);

        // Solicitudes de las áreas por aprobar y las aprobadas que esperan el vehículo (las agendadas, por fecha).
        $porRecibir = VehiculoMantenimiento::whereIn('estado', VehiculoMantenimiento::POR_RECIBIR)
            ->with(['vehiculo', 'unidadAdministrativa:id_cat_egreso_unidad_administrativa,clave,nombre', 'solicito:id,name', 'fotos:id,vehiculo_mantenimiento_id,tipo',
                'requisicion:id_tb_egreso_requisicion,folio_completo,cancelada_at'])
            ->orderByRaw("estado = 'aprobado'")->orderBy('fecha_programada')->orderBy('fecha_solicitud')->orderBy('id')->get()
            ->map(fn (VehiculoMantenimiento $m) => [
                'id' => $m->id,
                'folio' => $m->folio_completo,
                'folio_ucymv' => $m->folioUcymv(),
                'estado' => $m->estado,
                'vehiculo' => $m->textoVehiculo(),
                'secretaria' => $m->unidadAdministrativa ? trim($m->unidadAdministrativa->clave.' '.$m->unidadAdministrativa->nombre) : null,
                'fecha_solicitud' => $m->fecha_solicitud?->toDateString(),
                'fecha_programada' => $m->fecha_programada?->setTimezone('America/Mexico_City')->format('Y-m-d\TH:i'),
                'kilometraje' => $m->kilometraje,
                'tipo' => VehiculoMantenimiento::TIPOS[$m->tipo] ?? $m->tipo,
                'tipo_clave' => $m->tipo,
                'descripcion' => $m->descripcion,
                'solicitante' => $m->solicitante ?? $m->solicito?->name,
                'fotos' => $m->fotos->count(),
                'requisicion' => $m->requisicion && ! $m->requisicion->cancelada_at ? $m->requisicion->folio_completo : null,
            ]);

        return response()->json([
            ...$mantenimientos->toArray(),
            'porRecibir' => $porRecibir,
            'vehiculos' => $vehiculos,
            'noDisponibles' => $noDisponibles,
            'tipos' => VehiculoMantenimiento::TIPOS,
            'tiposFoto' => VehiculoMantenimientoFoto::TIPOS,
            'puedeRequisicion' => $request->user()->can('requisiciones-create'),
        ]);
    }

    /**
     * Historial de mantenimientos de un vehículo del padrón con su costo (nuevo; SIEG no lo tenía).
     * Costo de cada uno: el importe de su orden de compra (pagado o comprometido); si aún no hay orden,
     * el total de la requisición (estimado); cero si no tiene requisición o se canceló.
     */
    public function historial(Vehiculo $vehiculo): JsonResponse
    {
        $vehiculo->load('unidadAdministrativa:id_cat_egreso_unidad_administrativa,clave,nombre');
        $mantenimientos = $vehiculo->mantenimientos()
            ->with(['requisicion:id_tb_egreso_requisicion,folio_completo,total,cancelada_at,id_cat_egreso_requisicion_estado',
                'requisicion.catEgresoRequisicionEstado', 'requisicion.ordenCompra'])
            ->orderByDesc('fecha_recepcion')->orderByDesc('id')->get()
            ->map(function (VehiculoMantenimiento $m) {
                $req = $m->requisicion;
                [$costo, $situacion, $orden] = $m->costo();

                return [
                    'id' => $m->id,
                    'folio' => $m->folio_completo,
                    'fecha_recepcion' => $m->fecha_recepcion?->toDateString(),
                    'fecha_entrega' => $m->fecha_entrega?->toDateString(),
                    'tipo' => VehiculoMantenimiento::TIPOS[$m->tipo] ?? $m->tipo,
                    'kilometraje' => $m->kilometraje,
                    'descripcion' => $m->descripcion,
                    'estado' => VehiculoMantenimiento::ESTADOS[$m->estado] ?? $m->estado,
                    'requisicion_id' => $req?->id_tb_egreso_requisicion,
                    'requisicion' => $req?->folio_completo,
                    'requisicion_estado' => $req?->catEgresoRequisicionEstado?->descripcion,
                    'orden' => $orden?->folio_completo,
                    'costo' => $costo,
                    'situacion' => $situacion,
                ];
            });

        $suma = fn (string ...$situaciones) => round($mantenimientos->whereIn('situacion', $situaciones)->sum('costo'), 2);

        return response()->json([
            'vehiculo' => [
                'id' => $vehiculo->id,
                'texto' => trim("ECO {$vehiculo->numero_economico}".($vehiculo->placas ? " · {$vehiculo->placas}" : '').' · '.trim("{$vehiculo->marca} {$vehiculo->linea} {$vehiculo->modelo}")),
                'secretaria' => $vehiculo->unidadAdministrativa ? trim($vehiculo->unidadAdministrativa->clave.' '.$vehiculo->unidadAdministrativa->nombre) : null,
            ],
            'mantenimientos' => $mantenimientos,
            'totales' => [
                'mantenimientos' => $mantenimientos->count(),
                'pagado' => $suma('pagado'),
                'comprometido' => $suma('comprometido'),
                'estimado' => $suma('estimado'),
                'total' => $suma('pagado', 'comprometido', 'estimado'),
            ],
        ]);
    }

    /**
     * Costo del mantenimiento vehicular por secretaría de resguardo (o por vehículo) en un periodo, por la fecha en
     * que se recibió en el taller. El costo de cada servicio es el de VehiculoMantenimiento::costo().
     */
    public function reporte(Request $request): JsonResponse
    {
        [$filas, $filtros, $todas, $totales] = $this->datosReporte($request);

        return response()->json([
            'filas' => $filas,
            'totales' => $totales,
            'agrupaciones' => self::AGRUPACIONES,
            'subgrupo' => self::SUBGRUPO[$filtros['agrupar']] ?? null,
            'filtros' => $filtros,
            'unidades' => $todas ? EgresoUnidadAdministrativa::where('activo', true)->orderBy('clave')->get(['id_cat_egreso_unidad_administrativa as id', 'clave', 'nombre']) : [],
        ]);
    }

    public function reporteExcel(Request $request)
    {
        [$filas, $filtros] = $this->datosReporte($request);
        $agrupar = $filtros['agrupar'];
        $vehiculo = $agrupar === 'vehiculo';
        $subgrupo = self::SUBGRUPO[$agrupar] ?? null;
        // Con subgrupo (vehículo → secretaría, partida → fuente) va en la 2.ª columna; por vehículo no va la cuenta de
        // vehículos. Los importes siempre quedan en las 4 últimas columnas.
        $conteos = $subgrupo ? [3, 4, 5] : [2, 3, 4, 5];
        if ($subgrupo && ! $vehiculo) {
            $conteos[] = 6;
        }
        $primerImporte = max($conteos) + 1;
        $importes = range($primerImporte, $primerImporte + 3);
        $libro = ExcelTabla::libro(
            'Costo de mantenimiento vehicular por '.mb_strtolower(self::AGRUPACIONES[$agrupar]),
            $filtros['descripcion'].(in_array($agrupar, self::PRESUPUESTALES, true)
                ? ' · Un servicio con varias partidas reparte su costo en proporción a cada concepto de la requisición.' : ''),
            [$agrupar === 'partida_fuente' ? 'Partida' : self::AGRUPACIONES[$agrupar], ...($subgrupo ? [$subgrupo] : []), 'Servicios', 'Preventivos', 'Correctivos',
                ...($vehiculo ? [] : ['Vehículos']), 'Pagado', 'Comprometido', 'Estimado', 'Total'],
            $filas->map(fn ($f) => [$f['grupo'], ...($subgrupo ? [$f['subgrupo']] : []), $f['servicios'], $f['preventivos'], $f['correctivos'],
                ...($vehiculo ? [] : [$f['vehiculos']]), $f['pagado'], $f['comprometido'], $f['estimado'], $f['total']]),
            array_fill_keys($conteos, '#,##0') + array_fill_keys($importes, self::FORMATO_IMPORTE),
            // Por partida o fuente un servicio puede estar en varias filas: ahí solo se suman los importes.
            [...(in_array($agrupar, self::PRESUPUESTALES, true) ? [] : array_slice($conteos, 0, 3)), ...$importes],
            [48, ...($subgrupo ? [40] : []), 11, 12, 12, ...($vehiculo ? [] : [11]), 16, 16, 16, 16],
        );

        if (in_array($agrupar, self::CON_DESGLOSE, true)) {
            // 2.ª hoja: cada servicio desglosado por partida y fuente, con la parte de su costo.
            $desglose = ExcelTabla::libro(
                'Desglose por servicio',
                $filtros['descripcion'],
                [match ($agrupar) {
                    'fuente' => 'Fuente de financiamiento', 'secretaria' => 'Secretaría', 'proyecto' => 'Cuenta o proyecto', default => 'Partida'
                }, ...($subgrupo ? [$subgrupo] : []), 'Folio', 'Folio UCYMV', 'Vehículo', 'Secretaría', 'Situación', '% del servicio', 'Importe'],
                $filas->flatMap(fn ($f) => collect($f['desglose'])->map(fn ($d) => [$f['grupo'], ...($subgrupo ? [$f['subgrupo']] : []),
                    $d['folio'], $d['folio_ucymv'], $d['vehiculo'], $d['secretaria'], $d['situacion'], $d['parte'] / 100, $d['costo']])),
                [($subgrupo ? 8 : 7) => '0.0%', ($subgrupo ? 9 : 8) => self::FORMATO_IMPORTE],
                [$subgrupo ? 9 : 8],
                [48, ...($subgrupo ? [34] : []), 14, 16, 40, 34, 14, 11, 16],
            );
            $libro->addExternalSheet($desglose->getActiveSheet());
            $libro->setActiveSheetIndex(0);
        }

        return response()->streamDownload(
            fn () => (new Xlsx($libro))->save('php://output'),
            "costo_mantenimiento_por_{$filtros['agrupar']}_".now('America/Mexico_City')->format('Ymd_Hi').'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /** Recibe el vehículo en el taller (folio MV-AÑO-0001); el vehículo queda "En taller". */
    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'vehiculo_id' => 'required|integer|exists:vehiculos,id',
            'fecha_recepcion' => 'required|date|before_or_equal:today',
            'kilometraje' => 'nullable|integer|min:0|max:9999999',
            'tipo' => 'required|in:'.implode(',', array_keys(VehiculoMantenimiento::TIPOS)),
            'descripcion' => 'required|string|min:5|max:2000',
            'entrega' => 'nullable|string|max:200',
            ...$this->reglasFotos($request->input('tipo')),
        ], [
            'vehiculo_id.required' => 'Elige el vehículo.',
            'fecha_recepcion.before_or_equal' => 'La fecha no puede ser futura.',
            'descripcion.required' => 'Describe la falla o el servicio solicitado.',
            'descripcion.min' => 'Describe la falla o el servicio solicitado.',
            ...self::MENSAJES_FOTOS,
        ]);
        unset($datos['foto_placa'], $datos['foto_dano'], $datos['fotos']);

        $vehiculo = Vehiculo::findOrFail($datos['vehiculo_id']);
        if (! $vehiculo->id_cat_egreso_unidad_administrativa) {
            throw ValidationException::withMessages(['vehiculo_id' => 'El vehículo no tiene secretaría de resguardo en el padrón.']);
        }

        // Con bloqueo sobre el vehículo: dos recepciones simultáneas no lo meten dos veces al taller.
        $mantenimiento = DB::transaction(function () use ($datos, $vehiculo, $request) {
            Vehiculo::whereKey($vehiculo->id)->lockForUpdate()->first();
            if ($vehiculo->mantenimientos()->whereIn('estado', VehiculoMantenimiento::ABIERTOS)->exists()) {
                throw ValidationException::withMessages(['vehiculo_id' => 'Ese vehículo ya está en el taller o tiene una solicitud por recibir: recíbela en "Solicitudes por recibir".']);
            }

            // Urgencia sin solicitud del área: el taller la captura en su nombre (misma fecha de solicitud y recepción).
            $m = VehiculoMantenimiento::create([
                ...$datos,
                ...VehiculoMantenimiento::siguientesFolios((int) substr($datos['fecha_recepcion'], 0, 4)),
                'fecha_solicitud' => $datos['fecha_recepcion'], 'solicitante' => $datos['entrega'] ?? null,
                'id_cat_egreso_unidad_administrativa' => $vehiculo->id_cat_egreso_unidad_administrativa,
                'departamento_id' => $vehiculo->departamento_id,
                'user_id' => $request->user()->id, 'estado' => 'en_taller',
            ]);
            $vehiculo->update(['estado' => 'taller']);
            $this->guardarFotos($request, $m);

            return $m;
        });

        return response()->json(['message' => "Vehículo recibido en el taller ({$mantenimiento->folio_completo}).", 'id' => $mantenimiento->id], 201);
    }

    /**
     * Aprueba la solicitud del área y agenda el día y la hora en que debe llevar el vehículo (también sirve para
     * reprogramar una ya aprobada). Desde aquí ya se cotiza y se hacen requisición y orden de compra. Se avisa al área.
     */
    public function aprobar(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        if (! in_array($mantenimiento->estado, VehiculoMantenimiento::POR_RECIBIR, true)) {
            return response()->json(['message' => 'Esa solicitud ya no está pendiente: el vehículo ya llegó o se cerró.'], 422);
        }
        $datos = $request->validate([
            'fecha_programada' => 'required|date|after_or_equal:'.$mantenimiento->fecha_solicitud->toDateString(),
        ], [
            'fecha_programada.required' => 'Indica el día y la hora en que el área debe llevar el vehículo.',
            'fecha_programada.after_or_equal' => 'La cita no puede ser antes de la solicitud.',
        ]);
        $reprogramada = $mantenimiento->estado === 'aprobado';

        $mantenimiento->update([
            'fecha_programada' => Carbon::parse($datos['fecha_programada'], 'America/Mexico_City')->utc(),
            'estado' => 'aprobado',
            ...($reprogramada ? [] : ['aprobado_at' => now(), 'aprobo_user_id' => $request->user()->id]),
        ]);
        $this->avisarArea($mantenimiento, $reprogramada ? 'Cambió la fecha para llevar el vehículo al taller' : 'Solicitud de reparación aprobada',
            ['Lleva el vehículo al taller el '.$mantenimiento->textoProgramada().'.']);

        return response()->json(['message' => ($reprogramada ? 'Cita reprogramada' : 'Solicitud aprobada')
            ." ({$mantenimiento->folio_completo}): el área debe llevar el vehículo el {$mantenimiento->textoProgramada()}. Se le avisó."]);
    }

    /** Revoca la solicitud (no procede) con un motivo escrito, antes de que llegue el vehículo. Se avisa al área. */
    public function noProcede(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        if (! in_array($mantenimiento->estado, VehiculoMantenimiento::POR_RECIBIR, true)) {
            return response()->json(['message' => 'Solo se revoca una solicitud antes de recibir el vehículo.'], 422);
        }
        $req = $mantenimiento->requisicion;
        if ($req && $req->cancelada_at === null) {
            return response()->json(['message' => "Tiene la requisición {$req->folio_completo}: cancélala primero."], 422);
        }
        $datos = $request->validate(['motivo' => 'required|string|min:10|max:2000'], [
            'motivo.required' => 'Escribe por qué no procede la solicitud.',
            'motivo.min' => 'Explica el motivo con más detalle (al menos 10 letras).',
        ]);

        $mantenimiento->update([
            'estado' => 'no_procede', 'no_procede_motivo' => trim($datos['motivo']), 'no_procede_at' => now(), 'no_procede_user_id' => $request->user()->id,
        ]);
        $this->avisarArea($mantenimiento, 'Tu solicitud de reparación no procede', ['Motivo: '.trim($datos['motivo'])]);

        return response()->json(['message' => "Solicitud {$mantenimiento->folio_completo} marcada como no procede. Se avisó al área."]);
    }

    /** Recibe en el taller el vehículo de una solicitud (aprobada o no): queda "En taller", con sus fotos. */
    public function recibir(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        if (! in_array($mantenimiento->estado, VehiculoMantenimiento::POR_RECIBIR, true)) {
            return response()->json(['message' => 'Esa solicitud ya no está pendiente de recibir.'], 422);
        }
        $datos = $request->validate([
            'fecha_recepcion' => 'required|date|before_or_equal:today|after_or_equal:'.$mantenimiento->fecha_solicitud->toDateString(),
            'kilometraje' => 'nullable|integer|min:0|max:9999999',
            'entrega' => 'nullable|string|max:200',
            ...$this->reglasFotos($mantenimiento->tipo, $mantenimiento),
        ], [
            'fecha_recepcion.required' => 'Indica cuándo llegó el vehículo al taller.',
            'fecha_recepcion.before_or_equal' => 'La fecha no puede ser futura.',
            'fecha_recepcion.after_or_equal' => 'El vehículo no puede llegar antes de la solicitud.',
            ...self::MENSAJES_FOTOS,
        ]);

        DB::transaction(function () use ($mantenimiento, $datos, $request) {
            $mantenimiento->update([
                'fecha_recepcion' => $datos['fecha_recepcion'],
                'kilometraje' => $datos['kilometraje'] ?? $mantenimiento->kilometraje,
                'entrega' => $datos['entrega'] ?? null,
                'user_id' => $request->user()->id, 'estado' => 'en_taller',
            ]);
            $mantenimiento->vehiculo->update(['estado' => 'taller']);
            $this->guardarFotos($request, $mantenimiento);
        });

        return response()->json(['message' => "Vehículo del {$mantenimiento->folio_completo} recibido en el taller."]);
    }

    /** Termina el mantenimiento: se entrega el vehículo y vuelve a "En servicio". */
    public function entregar(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        if ($mantenimiento->estado !== 'en_taller') {
            return response()->json(['message' => 'Ese vehículo ya se entregó.'], 422);
        }
        if ($mantenimiento->tipo === 'revision' && $mantenimiento->revision_resultado === null) {
            return response()->json(['message' => 'Antes de entregar, registra en el expediente el resultado de la revisión (sin hallazgos o con hallazgo).'], 422);
        }
        $datos = $request->validate([
            'fecha_entrega' => 'required|date|before_or_equal:today|after_or_equal:'.$mantenimiento->fecha_recepcion->toDateString(),
            'recibe_entrega' => 'required|string|max:200',
            'observaciones_entrega' => 'nullable|string|max:2000',
        ], [
            'fecha_entrega.before_or_equal' => 'La fecha no puede ser futura.',
            'fecha_entrega.after_or_equal' => 'La entrega no puede ser antes de la recepción.',
            'recibe_entrega.required' => 'Indica quién recibe el vehículo.',
        ]);

        DB::transaction(function () use ($mantenimiento, $datos) {
            $mantenimiento->update([...$datos, 'estado' => 'entregado']);
            $mantenimiento->vehiculo->update(['estado' => 'en_servicio']);
        });

        return response()->json(['message' => "Vehículo del {$mantenimiento->folio_completo} entregado."]);
    }

    private const MENSAJES_FOTOS = [
        'foto_placa.required' => 'Sube la foto del vehículo con la placa visible.',
        'foto_dano.required' => 'Sube la foto del daño.',
        'foto_placa.image' => 'La foto de la placa debe ser una imagen (JPG o PNG).',
        'foto_dano.image' => 'La foto del daño debe ser una imagen (JPG o PNG).',
        'fotos.*.image' => 'Las fotos deben ser imágenes (JPG o PNG).',
        'foto_placa.max' => 'La foto no puede pesar más de 15 MB.',
        'foto_dano.max' => 'La foto no puede pesar más de 15 MB.',
        'fotos.*.max' => 'Cada foto puede pesar hasta 15 MB.',
    ];

    /**
     * Fotos al recibir el vehículo: la de la placa visible siempre; la del daño en una reparación (correctivo). Si el
     * área ya subió alguna al solicitar, esa cuenta. Más fotos, opcionales.
     */
    private function reglasFotos(?string $tipo, ?VehiculoMantenimiento $m = null): array
    {
        $tiene = fn (string $t) => $m !== null && $m->fotos()->where('tipo', $t)->exists();

        return [
            'foto_placa' => [$tiene('placa') ? 'nullable' : 'required', ...VehiculoMantenimientoFoto::REGLA],
            'foto_dano' => [$tipo === 'correctivo' && ! $tiene('dano') ? 'required' : 'nullable', ...VehiculoMantenimientoFoto::REGLA],
            'fotos' => 'nullable|array|max:10',
            'fotos.*' => VehiculoMantenimientoFoto::REGLA,
        ];
    }

    private function guardarFotos(Request $request, VehiculoMantenimiento $m): void
    {
        $user = $request->user()->id;
        foreach (['foto_placa' => 'placa', 'foto_dano' => 'dano'] as $campo => $tipo) {
            if ($request->hasFile($campo)) {
                VehiculoMantenimientoFoto::guardar($m, $request->file($campo), $tipo, 'recepcion', $user);
            }
        }
        foreach ($request->file('fotos', []) as $archivo) {
            VehiculoMantenimientoFoto::guardar($m, $archivo, 'otra', 'recepcion', $user);
        }
    }

    private function avisarArea(VehiculoMantenimiento $m, string $asunto, array $lineas = []): void
    {
        $m->avisarArea($asunto, $lineas);
    }

    /**
     * Servicios del periodo agrupados. Cuentan los cancelados (con costo cero) para que se vea cuántos se pidieron;
     * el costo solo suma lo vigente.
     *
     * @return array{0: Collection, 1: array, 2: bool}
     */
    private function datosReporte(Request $request): array
    {
        $validated = $request->validate([
            'desde' => 'nullable|date',
            'hasta' => 'nullable|date|after_or_equal:desde',
            'agrupar' => 'nullable|in:'.implode(',', array_keys(self::AGRUPACIONES)),
            'unidad' => 'nullable|integer',
        ]);
        $agrupar = $validated['agrupar'] ?? 'secretaria';
        $desde = $validated['desde'] ?? now('America/Mexico_City')->startOfYear()->toDateString();
        $hasta = $validated['hasta'] ?? now('America/Mexico_City')->toDateString();
        $unidad = filled($validated['unidad'] ?? null) ? EgresoUnidadAdministrativa::find($validated['unidad']) : null;
        // Como en el panel: el taller y los administradores ven todas las secretarías; los demás, la suya.
        $user = $request->user();
        $propias = $user->can('vehiculos-mantenimiento') || $user->hasRole(['Super Admin', 'Admin'])
            ? null : (EgresoUnidadAdministrativa::idsMismaClave($user->id_cat_egreso_unidad_administrativa) ?: [0]);

        $servicios = VehiculoMantenimiento::query()
            ->with(['vehiculo', 'unidadAdministrativa:id_cat_egreso_unidad_administrativa,clave,nombre',
                'requisicion:id_tb_egreso_requisicion,total,cancelada_at', 'requisicion.ordenCompra',
                'requisicion.tbEgresoRequisicionDetalles:id_tb_egreso_requisicion_detalle,id_tb_egreso_requisicion,partida,fuente,proyecto,cantidad,precio_unitario,total'])
            // Con la solicitud aprobada ya puede haber requisición: cuenta por la fecha de solicitud hasta que llegue el vehículo.
            ->whereBetween(DB::raw('COALESCE(fecha_recepcion, fecha_solicitud)'), [$desde, $hasta])
            ->whereNotIn('estado', ['solicitado', 'cancelado', 'no_procede'])
            ->when($unidad, fn ($q) => $q->whereIn('id_cat_egreso_unidad_administrativa', EgresoUnidadAdministrativa::idsMismaClave($unidad->id_cat_egreso_unidad_administrativa)))
            ->when($propias !== null, fn ($q) => $q->whereIn('id_cat_egreso_unidad_administrativa', $propias))
            ->get();

        $secretaria = fn (VehiculoMantenimiento $m) => $m->unidadAdministrativa ? trim($m->unidadAdministrativa->clave.' — '.$m->unidadAdministrativa->nombre) : 'SIN SECRETARÍA';

        // Cada servicio se vuelve una o varias "piezas" con la parte de su costo que le toca a cada grupo. Por secretaría
        // o vehículo es una sola pieza; por partida o fuente se reparte entre los conceptos de su requisición.
        $piezas = $servicios->flatMap(function (VehiculoMantenimiento $m) use ($agrupar, $secretaria) {
            [$costo, $situacion] = $m->costo();
            $base = ['m' => $m, 'situacion' => $situacion];

            return match ($agrupar) {
                'vehiculo' => [[...$base, 'llave' => $m->vehiculo_id.'|'.$secretaria($m), 'grupo' => $m->textoVehiculo(),
                    'subgrupo' => $secretaria($m), 'vehiculo_id' => $m->vehiculo_id, 'costo' => $costo]],
                'secretaria' => [[...$base, 'llave' => $secretaria($m), 'grupo' => $secretaria($m), 'subgrupo' => null,
                    'vehiculo_id' => null, 'costo' => $costo, 'parte' => 1.0]],
                default => $this->repartoPresupuestal($m)->map(fn ($p) => [...$base, 'vehiculo_id' => null, 'costo' => $costo * $p['parte'], 'parte' => $p['parte'],
                    ...match ($agrupar) {
                        'partida' => ['llave' => $p['partida'], 'grupo' => $this->nombrePartida($p['partida']), 'subgrupo' => null],
                        'fuente' => ['llave' => $p['fuente'], 'grupo' => $this->nombreFuente($p['fuente']), 'subgrupo' => null],
                        'proyecto' => ['llave' => $p['proyecto'], 'grupo' => $this->nombreProyecto($p['proyecto']), 'subgrupo' => null],
                        default => ['llave' => $p['partida'].'|'.$p['fuente'], 'grupo' => $this->nombrePartida($p['partida']),
                            'subgrupo' => $this->nombreFuente($p['fuente'])],
                    }]),
            };
        });

        $filas = $piezas->groupBy('llave')
            ->map(function (Collection $grupo) use ($secretaria, $agrupar) {
                $primero = $grupo->first();
                // Un servicio repartido en varios conceptos de la misma partida cuenta una vez.
                $mantenimientos = $grupo->pluck('m')->unique('id');
                $suma = fn (string $situacion) => round($grupo->where('situacion', $situacion)->sum('costo'), 2);

                return [
                    'grupo' => $primero['grupo'],
                    'subgrupo' => $primero['subgrupo'],
                    'vehiculo_id' => $primero['vehiculo_id'],
                    'secretaria' => $secretaria($primero['m']),
                    'servicios' => $mantenimientos->count(),
                    'preventivos' => $mantenimientos->where('tipo', 'preventivo')->count(),
                    'correctivos' => $mantenimientos->where('tipo', 'correctivo')->count(),
                    'vehiculos' => $mantenimientos->pluck('vehiculo_id')->unique()->count(),
                    'pagado' => $suma('pagado'),
                    'comprometido' => $suma('comprometido'),
                    'estimado' => $suma('estimado'),
                    'total' => round($grupo->sum('costo'), 2),
                    // Por partida o fuente: qué servicios forman la fila y qué parte de su costo le toca.
                    'desglose' => in_array($agrupar, self::CON_DESGLOSE, true) ? $grupo->groupBy(fn ($p) => $p['m']->id)
                        ->map(function (Collection $ps) use ($secretaria) {
                            $m = $ps->first()['m'];

                            return [
                                'id' => $m->id,
                                'folio' => $m->folio_completo,
                                'folio_ucymv' => $m->folioUcymv(),
                                'vehiculo' => $m->textoVehiculo(),
                                'secretaria' => $secretaria($m),
                                'situacion' => self::SITUACIONES[$ps->first()['situacion']] ?? $ps->first()['situacion'],
                                'parte' => round($ps->sum('parte') * 100, 1),
                                'costo' => round($ps->sum('costo'), 2),
                            ];
                        })->sortByDesc('costo')->values() : null,
                ];
            })
            ->sortByDesc('total')->values();

        // Totales sobre los servicios (no sobre las filas): un servicio con dos partidas no se cuenta dos veces.
        $costos = $servicios->map(fn (VehiculoMantenimiento $m) => $m->costo());
        $totales = [
            'servicios' => $servicios->count(),
            'preventivos' => $servicios->where('tipo', 'preventivo')->count(),
            'correctivos' => $servicios->where('tipo', 'correctivo')->count(),
            'revisiones' => $servicios->where('tipo', 'revision')->count(),
            'vehiculos' => $servicios->pluck('vehiculo_id')->unique()->count(),
            ...collect(['pagado', 'comprometido', 'estimado'])->mapWithKeys(fn ($s) => [$s => round($costos->where(1, $s)->sum(0), 2)]),
            'total' => round($costos->sum(0), 2),
        ];

        return [$filas, [
            'desde' => $desde,
            'hasta' => $hasta,
            'agrupar' => $agrupar,
            'unidad' => $unidad?->id_cat_egreso_unidad_administrativa,
            'descripcion' => 'Del '.date('d/m/Y', strtotime($desde)).' al '.date('d/m/Y', strtotime($hasta)).' · '
                .($unidad ? trim($unidad->clave.' '.$unidad->nombre) : ($propias === null ? 'Todas las secretarías' : 'Tu secretaría')),
        ], $propias === null, $totales];
    }

    /**
     * Partes del costo de un servicio por partida y fuente, según los conceptos de su requisición: cada concepto pesa
     * lo que importa (si la requisición no tiene importes, todos pesan igual). Sin requisición o sin conceptos va a
     * "sin partida / sin fuente". Las partes suman 1.
     *
     * @return Collection<int, array{partida: string, fuente: string, parte: float}>
     */
    private function repartoPresupuestal(VehiculoMantenimiento $m): Collection
    {
        $detalles = $m->requisicion?->tbEgresoRequisicionDetalles ?? collect();
        if ($detalles->isEmpty()) {
            return collect([['partida' => '', 'fuente' => '', 'proyecto' => '', 'parte' => 1.0]]);
        }
        $importe = fn ($d) => max(0.0, (float) ($d->total ?: (float) $d->cantidad * (float) $d->precio_unitario));
        $suma = $detalles->sum($importe);

        return $detalles
            ->groupBy(fn ($d) => trim((string) $d->partida).'|'.trim((string) $d->fuente).'|'.trim((string) $d->proyecto))
            ->map(function (Collection $g, string $llave) use ($importe, $suma, $detalles) {
                [$partida, $fuente, $proyecto] = explode('|', $llave);

                return ['partida' => $partida, 'fuente' => $fuente, 'proyecto' => $proyecto,
                    'parte' => $suma > 0 ? $g->sum($importe) / $suma : $g->count() / $detalles->count()];
            })
            ->values();
    }

    /** "3551 — MANTENIMIENTO Y CONSERVACIÓN DE VEHÍCULOS…" (nombre del objeto del gasto). */
    private function nombrePartida(string $clave): string
    {
        if ($clave === '') {
            return 'SIN PARTIDA (sin requisición)';
        }
        $this->partidas ??= EgresoObjetoGasto::pluck('nombre', 'clave')->all();
        $nombre = trim(preg_replace('/\s+/', ' ', (string) ($this->partidas[$clave] ?? '')), ' .');

        return $nombre !== '' ? "{$clave} — {$nombre}" : $clave;
    }

    /** "111 — RECAUDACIÓN DEL MUNICIPIO" (catálogo de fuentes de financiamiento). */
    private function nombreFuente(string $clave): string
    {
        if ($clave === '') {
            return 'SIN FUENTE (sin requisición)';
        }
        $this->fuentes ??= EgresoFuenteFinanciamiento::pluck('nombre', 'clave')->all();
        $nombre = trim((string) ($this->fuentes[$clave] ?? ''));

        return $nombre !== '' ? "{$clave} — {$nombre}" : $clave;
    }

    /** "101001 — GASTOS ADMINISTRATIVOS" (catálogo de proyectos: la cuenta o proyecto presupuestal del concepto). */
    private function nombreProyecto(string $clave): string
    {
        if ($clave === '') {
            return 'SIN PROYECTO (sin requisición)';
        }
        $this->proyectos ??= EgresoProyecto::pluck('nombre', 'clave')->all();
        $nombre = trim((string) ($this->proyectos[$clave] ?? ''));

        return $nombre !== '' ? "{$clave} — {$nombre}" : $clave;
    }

    /** @var array<string, string>|null */
    private ?array $proyectos = null;

    /** @var array<string, string>|null clave => nombre, se cargan una vez por petición. */
    private ?array $partidas = null;

    /** @var array<string, string>|null */
    private ?array $fuentes = null;
}
