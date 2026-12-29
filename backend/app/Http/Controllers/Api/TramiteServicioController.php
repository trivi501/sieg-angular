<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EgresoUnidadAdministrativa;
use App\Models\EjercicioFiscal;
use App\Models\OrdenCompra;
use App\Models\PresupuestoEgreso;
use App\Models\TramiteServicio;
use App\Models\TramiteServicioFactura;
use App\Models\FondoSinLimite;
use App\Services\FacturasTramite;
use App\Services\GeneradorTramiteServicio;
use App\Services\PresupuestoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Trámites con las facturas primero (nuevo; SIEG no los tenía). Dos tipos, según la ruta (tipo):
 *  - servicio (TS-…): facturas de un mismo proveedor registrado; cada factura con su partida; al validar se
 *    generan requisición, orden de compra y CLC.
 *  - fondo (FR-…, fondo revolvente): muchas facturas de distintos proveedores (registrados o no), de hasta
 *    $2,000 cada una; cada artículo con su partida. Va directo a Control Presupuestal, que valida o no cada factura
 *    por separado; las no validadas regresan al área (las corrige, sustituye su XML o las quita). Al validar el
 *    fondo se generan requisición y CLC a favor de un trabajador (sin banco, cuenta, CLABE ni RFC), que queda ya
 *    recibida en Control Presupuestal.
 *  - combustible (BC-…, bitácora de combustible): como un servicio, pero se crea al cargar el Excel del proveedor
 *    (CombustibleController) y solo acepta las facturas de sus tickets.
 * El área captura y lo envía a validar; quien tenga el permiso de validar lo valida o lo regresa con observaciones.
 */
class TramiteServicioController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = TramiteServicio::where('tipo', $this->tipo())->where('año', EjercicioFiscal::seleccionado())
            ->with('unidadAdministrativa:id_cat_egreso_unidad_administrativa,clave,nombre', 'requisicion:id_tb_egreso_requisicion,folio_completo',
                'ordenCompra:id,tramite_servicio_id,clc_folio_completo,clc_estado')
            ->withCount(['facturas', 'facturas as facturas_validadas_count' => fn ($f) => $f->where('revision', 'validada')])->withSum('facturas', 'total')->withSum('facturas', 'isr')
            // Combustible: vales con datos faltantes (alerta en la lista).
            ->when($this->tipo() === 'combustible', fn ($q) => $q->withCount(['cargas as vales_incompletos' => fn ($c) => $c->incompletos()]));

        if (! $this->veTodos($user)) {
            $query->whereIn('id_cat_egreso_unidad_administrativa', EgresoUnidadAdministrativa::idsMismaClave($user->id_cat_egreso_unidad_administrativa) ?: [0]);
        }
        // Por validar se divide en: pendiente de revisar, facturas validadas y ya con suficiencia, falta generar.
        if ($estado = $request->input('estado')) {
            $sinSuficiencia = fn ($q) => $q->where('estado', 'por_validar')->where(fn ($w) => $w->whereNull('suficiencia')->orWhere('suficiencia', false));
            $faltaRevisar = fn ($f) => $f->where(fn ($w) => $w->whereNull('revision')->orWhere('revision', '!=', 'validada'));
            $porFactura = in_array($this->tipo(), ['servicio', 'fondo', 'viatico'], true);
            match ($estado) {
                'facturas_validadas' => $sinSuficiencia($query)->whereHas('facturas')->whereDoesntHave('facturas', $faltaRevisar),
                'falta_generar' => $query->where('estado', 'por_validar')->where('suficiencia', true),
                'por_validar' => $sinSuficiencia($query)->when($porFactura, fn ($q) => $q->where(fn ($w) => $w->whereDoesntHave('facturas')->orWhereHas('facturas', $faltaRevisar))),
                // Ya validado: por dónde va su CLC.
                'clc_en_tramite' => $query->where('estado', 'validado')->whereHas('ordenCompra', fn ($o) => $o->whereNotNull('clc_folio_completo')->whereNotIn('clc_estado', ['pagada', 'cancelada'])),
                'clc_pagada' => $query->where('estado', 'validado')->whereHas('ordenCompra', fn ($o) => $o->whereNotNull('clc_folio_completo')->where('clc_estado', 'pagada')),
                default => $query->where('estado', $estado),
            };
        }
        if ($buscar = trim((string) $request->input('buscar'))) {
            $like = "%{$buscar}%";
            $query->where(fn ($q) => $q->where('folio_completo', 'like', $like)->orWhere('concepto', 'like', $like)
                ->orWhere('proveedor_rfc', 'like', $like)->orWhere('proveedor_nombre', 'like', $like)->orWhere('trabajador_nombre', 'like', $like));
        }

        return response()->json([
            ...$query->orderByDesc('id')->paginate(20)->through(fn (TramiteServicio $t) => [
                'id' => $t->id,
                'folio' => $t->folio_completo,
                'fecha' => $t->created_at?->toIso8601String(),
                'unidad' => $t->unidadAdministrativa ? trim($t->unidadAdministrativa->clave.' '.$t->unidadAdministrativa->nombre) : null,
                'concepto' => $t->concepto,
                // Servicio: el proveedor; fondo: el trabajador.
                'proveedor' => $t->esFondo() ? $t->trabajador_nombre : $t->proveedor_nombre,
                'rfc' => $t->esFondo() ? ($t->trabajador_numero ? "No. empleado {$t->trabajador_numero}" : null) : $t->proveedor_rfc,
                'facturas' => $t->facturas_count,
                'importe' => round((float) $t->facturas_sum_total + (float) $t->facturas_sum_isr, 2),
                'estado' => $t->estado,
                'estado_clave' => $t->estadoClave(),
                'estado_texto' => $t->estadoTexto(),
                'requisicion_id' => $t->id_tb_egreso_requisicion,
                'requisicion' => $t->requisicion?->folio_completo,
                // Avance de la CLC entre las áreas, hasta que se paga.
                'clc' => $t->ordenCompra?->clc_folio_completo ? [
                    'folio' => $t->ordenCompra->clc_folio_completo,
                    'estado' => $t->ordenCompra->clc_estado,
                    'estado_texto' => \App\Services\TramiteClc::descripcion($t->ordenCompra->clc_estado),
                ] : null,
                'vales_incompletos' => $t->vales_incompletos ?? null,
            ])->toArray(),
            'estados' => $this->estadosFiltro(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        // Combustible: la unidad de combustibles (o el área) crea la bitácora del área y le sube los XML.
        abort_unless($this->puedeCapturar($request->user()), 403);
        $validated = $request->validate([
            'id_cat_egreso_unidad_administrativa' => 'required|integer',
            'concepto' => 'required|string|max:3000',
            ...$this->reglasTrabajador(),
        ], [], ['id_cat_egreso_unidad_administrativa' => 'secretaría', 'concepto' => 'concepto']);
        $this->autorizarUnidad((int) $validated['id_cat_egreso_unidad_administrativa']);
        $tipo = $this->tipo();

        $tramite = DB::transaction(function () use ($validated, $request, $tipo) {
            $año = (int) now('America/Mexico_City')->format('Y');
            $folio = (TramiteServicio::where('tipo', $tipo)->where('año', $año)->lockForUpdate()->max('folio') ?? 0) + 1;

            return TramiteServicio::create([
                'tipo' => $tipo,
                'folio' => $folio,
                'año' => $año,
                'folio_completo' => sprintf('%s-%d-%04d', TramiteServicio::TIPOS[$tipo]['prefijo'], $año, $folio),
                'id_cat_egreso_unidad_administrativa' => $validated['id_cat_egreso_unidad_administrativa'],
                'concepto' => mb_strtoupper(trim($validated['concepto'])),
                ...$this->datosTrabajador($validated),
                'estado' => 'captura',
                'user_id' => $request->user()->id,
            ]);
        });

        return response()->json(['id' => $tramite->id, 'message' => "{$tramite->folio_completo} creado. Sube las facturas."], 201);
    }

    public function show(Request $request, TramiteServicio $tramite): JsonResponse
    {
        $this->autorizar($tramite);
        $user = $request->user();
        $fondo = $tramite->esFondo();
        $tramite->load('facturas.revisor:id,name', 'unidadAdministrativa', 'usuario:id,name', 'validador:id,name', 'revisorSuficiencia:id,name', 'requisicion:id_tb_egreso_requisicion,folio_completo', 'ordenCompra');
        $clave = trim((string) $tramite->unidadAdministrativa?->clave);
        $nombres = PresupuestoEgreso::where('CLAVE', $clave)->get(['PARTIDA', 'NOMBRE_PARTIDA'])
            ->mapWithKeys(fn ($p) => [trim((string) $p->PARTIDA) => trim((string) $p->NOMBRE_PARTIDA)]);
        $proveedor = $fondo ? null : $tramite->proveedor();
        $editable = $tramite->editable() && $this->puedeCapturar($user);
        // Fondo en revisión: el área corrige las facturas no validadas (y vuelve a solicitar su revisión).
        $corrige = fn (TramiteServicioFactura $f) => $this->corregible($tramite, $f) && $this->puedeCapturar($user);
        $hayQueCorregir = $tramite->facturas->contains(fn ($f) => $corrige($f));
        $oc = $tramite->ordenCompra;
        $sinLimite = $fondo ? FondoSinLimite::vigente()?->load('usuario:id,name') : null;

        return response()->json([
            'tramite' => [
                'id' => $tramite->id,
                'tipo' => $tramite->tipo,
                'folio' => $tramite->folio_completo,
                'fecha' => $tramite->created_at?->toIso8601String(),
                'id_unidad' => $tramite->id_cat_egreso_unidad_administrativa,
                'unidad' => $tramite->unidadAdministrativa ? trim($tramite->unidadAdministrativa->clave.' — '.$tramite->unidadAdministrativa->nombre) : null,
                'unidad_clave' => $clave,
                'concepto' => $tramite->concepto,
                'estado' => $tramite->estado,
                'estado_clave' => $tramite->estadoClave(),
                'estado_texto' => $tramite->estadoTexto(),
                'observaciones' => $tramite->observaciones,
                'capturo' => $tramite->usuario?->name,
                'enviado_at' => $tramite->enviado_at?->toIso8601String(),
                'validado_at' => $tramite->validado_at?->toIso8601String(),
                'validado_por' => $tramite->validador?->name,
                'proveedor_rfc' => $tramite->proveedor_rfc,
                'proveedor_nombre' => $tramite->proveedor_nombre,
                // Proveedor en el padrón (servicio): si no está registrado o vigente, se puede capturar pero no avanzar.
                'proveedor' => $proveedor ? ['id' => $proveedor->id, 'nombre' => $proveedor->nombre, 'activo' => (bool) $proveedor->activo] : null,
                'impedimento_proveedor' => $tramite->impedimentoProveedor(),
                // Fondo revolvente: el trabajador a cuyo favor va la CLC.
                'trabajador_nombre' => $tramite->trabajador_nombre,
                'trabajador_numero' => $tramite->trabajador_numero,
                'trabajador_puesto' => $tramite->trabajador_puesto,
                'limite_factura' => $tramite->limiteFactura(),
                // Fondo: el límite quitado a todos los fondos (menú "Quitar límite"): hasta cuándo y quién lo quitó.
                'sin_limite_hasta' => $sinLimite?->hasta->toIso8601String(),
                'sin_limite_por' => $sinLimite?->usuario?->name,
                'importe' => round($tramite->facturas->sum(fn ($f) => $f->importe()), 2),
                'neto' => round($tramite->facturas->sum('total'), 2),
                'isr' => round($tramite->facturas->sum('isr'), 2),
                'requisicion_id' => $tramite->id_tb_egreso_requisicion,
                'requisicion' => $tramite->requisicion?->folio_completo,
                // Servicios y combustible: resultado de la revisión de suficiencia (primer paso de la validación).
                'suficiencia' => $tramite->requiereSuficienciaPrevia() && $tramite->suficiencia_at ? [
                    'suficiente' => $tramite->suficiencia,
                    'revisada_at' => $tramite->suficiencia_at->toIso8601String(),
                    'revisada_por' => $tramite->revisorSuficiencia?->name,
                    'total' => $tramite->suficiencia_detalle['total'] ?? null,
                    'partidas' => $tramite->suficiencia_detalle['partidas'] ?? [],
                ] : null,
                'orden' => $oc ? ['id' => $oc->id, 'folio' => $oc->folio_completo, 'clc' => $oc->clc_folio_completo, 'clc_estado' => $oc->clc_folio_completo ? \App\Services\TramiteClc::descripcion($oc->clc_estado) : null] : null,
            ],
            'facturas' => $tramite->facturas->map(fn (TramiteServicioFactura $f) => [
                'id' => $f->id,
                'uuid' => $f->uuid,
                'serie_folio' => $f->serieFolio(),
                'fecha' => $f->fecha?->toIso8601String(),
                'emisor' => $f->nombre_emisor,
                'rfc_emisor' => $f->rfc_emisor,
                'subtotal' => $f->subtotal,
                'descuento' => $f->descuento,
                'iva' => $f->iva,
                'ieps' => $f->ieps,
                'isr' => $f->isr,
                'total' => $f->total,
                'importe' => $f->importe(),
                // En un fondo, cada artículo trae su partida / proyecto / fuente.
                'conceptos' => collect($f->conceptos ?? [])->map(fn ($a) => [...$a, 'nombre_partida' => filled($a['partida'] ?? null) ? ($nombres[trim($a['partida'])] ?? null) : null])->values(),
                'por_partida' => $fondo ? collect($f->porPartida())->map(fn ($p) => [...$p, 'nombre_partida' => $nombres[trim($p['partida'])] ?? null])->values() : [],
                'sat_estado' => $f->sat_estado,
                'fuente' => $f->fuente,
                'proyecto' => $f->proyecto,
                'partida' => $f->partida,
                'nombre_partida' => $f->partida ? ($nombres[trim($f->partida)] ?? null) : null,
                'concepto' => $f->concepto,
                'tipo_gasto' => $f->tipo_gasto,
                'comision' => $f->comision,
                'pdf' => $f->pdf_path !== null,
                'clasificada' => $f->clasificada($fondo),
                // El área puede editar o cancelar esta factura (y, si es una no validada, volver a solicitar su revisión).
                'editable' => $editable || $corrige($f),
                'solicitar_revision' => $corrige($f),
                // Fondo: la revisión de Control Presupuestal de esta factura.
                'revision' => $f->revision,
                'revision_texto' => $tramite->revisaPorFactura() ? (TramiteServicioFactura::REVISIONES[$f->revision] ?? 'Por revisar') : null,
                'revision_observaciones' => $f->revision_observaciones,
                'revisada_por' => $f->revisor?->name,
                'revisada_at' => $f->revisada_at?->toIso8601String(),
            ]),
            // Fondo: catálogo de tipos de gasto y cuánto va de cada uno.
            'tipos_gasto' => $fondo ? TramiteServicio::TIPOS_GASTO_FONDO : null,
            'por_tipo_gasto' => $fondo ? $tramite->facturas->groupBy(fn ($f) => $f->tipo_gasto ?? '')
                ->map(fn ($g, $tipo) => ['tipo' => $tipo ?: null, 'nombre' => TramiteServicio::TIPOS_GASTO_FONDO[$tipo] ?? 'Sin clasificar', 'facturas' => $g->count(),
                    'importe' => round($g->sum(fn ($f) => $f->importe()), 2)])->sortByDesc('importe')->values() : [],
            // Líneas de presupuesto de la secretaría para clasificar (solo mientras se captura).
            'lineas' => $editable || $hayQueCorregir ? app(PresupuestoService::class)->lineas([$clave])
                ->when(PresupuestoService::restringeCapitulo1000($user), fn ($ls) => $ls->reject(fn ($l) => PresupuestoService::esCapitulo1000($l['partida'])))
                ->map(fn ($l) => collect($l)->only(['fuente', 'nombre_fuente', 'proyecto', 'nombre_proyecto', 'partida', 'nombre_partida', 'disponible']))
                ->values() : [],
            'puede' => [
                'editar' => $editable,
                // Combustible: no se envía a validar; el área genera la CLC (suficiencia y generar).
                'enviar' => $editable && ! $tramite->esCombustible(),
                // Servicios y combustible: primero la suficiencia; con suficiencia, generar (validar).
                // Servicios: también el área dueña, cuando ya están validadas todas sus facturas.
                'suficiencia' => $tramite->requiereSuficienciaPrevia() && $this->puedeGenerar($tramite, $user),
                'validar' => $this->puedeGenerar($tramite, $user)
                    && (! $tramite->requiereSuficienciaPrevia() || $tramite->suficiencia === true),
                // Fondo y servicios: quien valida revisa (valida o no) cada factura antes de validar o generar.
                'revisar' => $tramite->revisaPorFactura() && $tramite->estado === 'por_validar' && $user->can($tramite->permiso('validar')),
                // Regresar al área con observaciones: solo quien valida (combustible no se envía a validar).
                'rechazar' => ! $tramite->esCombustible() && $tramite->estado === 'por_validar' && $user->can($tramite->permiso('validar')),
                'cancelar' => $this->puedeCancelar($tramite, $user),
                // Fondo validado: al cancelarlo se cancelan también su CLC y su requisición.
                'cancelar_todo' => $tramite->estado === 'validado',
                'documentos' => $tramite->estado === 'validado',
            ],
            'combustible' => $tramite->esCombustible() ? $this->resumenCombustible($tramite) : null,
        ]);
    }

    /** Bitácora de combustible: su carga del Excel y, por cada factura del Excel, sus tickets y si ya tiene XML. */
    private function resumenCombustible(TramiteServicio $tramite): array
    {
        $lote = $tramite->lote;
        $totales = $tramite->facturas->keyBy('id');
        $porFactura = $tramite->cargas()->reorder()->toBase()
            ->selectRaw('factura_folio, MAX(tramite_servicio_factura_id) AS factura_id, COUNT(*) AS tickets, SUM(litros) AS litros, SUM(importe) AS importe, MAX(fecha_factura) AS fecha_factura')
            ->groupBy('factura_folio')->orderBy('factura_folio')->get();

        $importeVales = round((float) $porFactura->sum('importe'), 2);
        $totalFacturas = round((float) $tramite->facturas->sum('total'), 2);

        return [
            'lote_id' => $lote?->id,
            'periodo' => $lote?->periodo ?? $tramite->concepto,
            'archivo' => $lote?->archivo_nombre,
            'tickets' => (int) $porFactura->sum('tickets'),
            'litros' => round((float) $porFactura->sum('litros'), 3),
            'importe' => $importeVales,
            // Alertas: vales con datos faltantes y diferencia entre las facturas y los vales capturados.
            'incompletos' => $tramite->cargas()->incompletos()->count(),
            'total_facturas' => $totalFacturas,
            'diferencia' => round($totalFacturas - $importeVales, 2),
            'campos' => \App\Models\CombustibleCarga::CAMPOS_BITACORA,
            // Captura de vales en cualquier momento (la unidad de combustibles o el área), salvo cancelada.
            'capturar_vales' => $tramite->estado !== 'cancelado' && request()->user()->canAny(['combustible-cargar', 'combustible-create']),
            // Conceptos de cada factura (para desplegarlos como vales) y lo que falta de asignar en vales.
            'por_factura' => $tramite->facturas->map(function (TramiteServicioFactura $f) use ($tramite) {
                $conceptos = collect($f->conceptos ?? []);
                $vales = $tramite->cargas()->reorder()->where('tramite_servicio_factura_id', $f->id);
                $litrosXml = round((float) $conceptos->sum(fn ($c) => (float) ($c['cantidad'] ?? 0)), 3);
                $montoXml = round($f->total + $f->isr, 2);
                $litrosVales = round((float) (clone $vales)->sum('litros'), 3);
                $montoVales = round((float) (clone $vales)->sum('importe'), 2);

                return [
                    'id' => $f->id,
                    'folio' => $f->serieFolio() ?? $f->uuid,
                    'conceptos' => $conceptos->map(fn ($c) => [
                        'descripcion' => $c['descripcion'] ?? null,
                        'unidad' => $c['unidad'] ?? null,
                        'litros' => (float) ($c['cantidad'] ?? 0),
                        'precio' => (float) ($c['valor_unitario'] ?? 0),
                        'monto' => round((float) ($c['importe'] ?? 0) - (float) ($c['descuento'] ?? 0) + (float) ($c['iva'] ?? 0) + (float) ($c['ieps'] ?? 0), 2),
                    ])->values(),
                    'vales' => (clone $vales)->count(),
                    'litros_xml' => $litrosXml,
                    'monto_xml' => $montoXml,
                    'litros_vales' => $litrosVales,
                    'monto_vales' => $montoVales,
                    'pendiente_litros' => round($litrosXml - $litrosVales, 3),
                    'pendiente_monto' => round($montoXml - $montoVales, 2),
                ];
            })->values(),
            'facturas' => $porFactura->map(function ($f) use ($totales) {
                $xml = $f->factura_id ? $totales->get((int) $f->factura_id) : null;

                return [
                    'folio' => $f->factura_folio,
                    'fecha_factura' => $f->fecha_factura,
                    'tickets' => (int) $f->tickets,
                    'litros' => round((float) $f->litros, 3),
                    'importe' => round((float) $f->importe, 2),
                    'factura_id' => $xml?->id,
                    'total_xml' => $xml?->total,
                    'diferencia' => $xml ? round($xml->total - (float) $f->importe, 2) : null,
                ];
            })->values(),
        ];
    }

    public function update(Request $request, TramiteServicio $tramite): JsonResponse
    {
        $this->exigirEditable($tramite);
        $validated = $request->validate(['concepto' => 'required|string|max:3000', ...$this->reglasTrabajador()]);
        $tramite->update(['concepto' => mb_strtoupper(trim($validated['concepto'])), ...($tramite->esFondo() ? $this->datosTrabajador($validated) : [])]);

        return response()->json(['message' => 'Datos actualizados.']);
    }

    /** Sube una factura (XML); las validaciones están en FacturasTramite. */
    public function subirFactura(Request $request, TramiteServicio $tramite, FacturasTramite $facturas): JsonResponse
    {
        $this->exigirEditable($tramite);
        $request->validate(['xml' => 'required|file|max:2048'], [], ['xml' => 'factura (XML)']);
        $r = $facturas->agregar($tramite, file_get_contents($request->file('xml')->getRealPath()));

        return response()->json(['id' => $r['factura']->id, 'message' => $r['message'], 'aviso' => $r['aviso']], 201);
    }

    /**
     * Clasifica una factura. Servicio: partida / proyecto / fuente de toda la factura. Fondo: los de cada artículo
     * (articulos[i]), en el orden de la factura. En ambos, el concepto.
     */
    public function clasificarFactura(Request $request, TramiteServicio $tramite, TramiteServicioFactura $factura): JsonResponse
    {
        $this->exigirFacturaEditable($tramite, $factura);
        $unidad = $tramite->unidadAdministrativa?->clave;
        $existe = fn (?string $fuente, ?string $proyecto, ?string $partida) => app(PresupuestoService::class)
            ->linea(PresupuestoService::clave($unidad, $fuente ?? '', $proyecto ?? '', $partida ?? '')) !== null;
        $capitulo1000 = fn (?string $partida) => PresupuestoService::esCapitulo1000($partida) && PresupuestoService::restringeCapitulo1000($request->user());

        if ($tramite->esFondo()) {
            $validated = $request->validate([
                'concepto' => 'required|string|max:3000',
                'tipo_gasto' => 'required|in:'.implode(',', array_keys(TramiteServicio::TIPOS_GASTO_FONDO)),
                'comision' => 'nullable|required_if:tipo_gasto,viaticos|string|max:2000',
                'articulos' => 'required|array',
                'articulos.*.partida' => 'nullable|string|max:200',
                'articulos.*.proyecto' => 'nullable|string|max:200',
                'articulos.*.fuente' => 'nullable|string|max:200',
            ], [
                'concepto.required' => 'Captura el concepto de la factura.',
                'tipo_gasto.required' => 'Elige el tipo de gasto.',
                'tipo_gasto.in' => 'Elige un tipo de gasto de la lista.',
                'comision.required_if' => 'En viáticos captura la comisión: destino, fechas y motivo.',
            ]);
            $articulos = $factura->conceptos ?? [];
            if (count($validated['articulos']) !== count($articulos)) {
                throw ValidationException::withMessages(['articulos' => 'La clasificación no coincide con los artículos de la factura.']);
            }
            foreach ($validated['articulos'] as $i => $a) {
                if ((filled($a['partida'] ?? null) || filled($a['proyecto'] ?? null) || filled($a['fuente'] ?? null)) && ! $existe($a['fuente'] ?? null, $a['proyecto'] ?? null, $a['partida'] ?? null)) {
                    throw ValidationException::withMessages(["articulos.{$i}.partida" => 'Artículo '.($i + 1).': esa combinación de partida, proyecto y fuente no existe en el presupuesto de la secretaría.']);
                }
                if ($capitulo1000($a['partida'] ?? null)) {
                    throw ValidationException::withMessages(["articulos.{$i}.partida" => 'Artículo '.($i + 1).': '.PresupuestoService::MENSAJE_CAPITULO_1000]);
                }
                $articulos[$i] = [...$articulos[$i], 'partida' => $a['partida'] ?? null, 'proyecto' => $a['proyecto'] ?? null, 'fuente' => $a['fuente'] ?? null];
            }
            $factura->update(['conceptos' => $articulos, 'concepto' => mb_strtoupper(trim($validated['concepto'])), 'tipo_gasto' => $validated['tipo_gasto'],
                'comision' => $validated['tipo_gasto'] === 'viaticos' ? mb_strtoupper(trim($validated['comision'])) : null]);
            // Corrigiendo una no validada (fondo en revisión): sigue así hasta que el área vuelva a solicitar su revisión.
            if (! $this->corregible($tramite, $factura)) {
                $factura->reiniciarRevision();
            }

            return response()->json(['message' => 'Factura '.($factura->serieFolio() ?? $factura->uuid).' clasificada.'
                .($this->corregible($tramite, $factura) ? ' Cuando esté lista, vuelve a solicitar su revisión.' : '')]);
        }

        $validated = $request->validate([
            'fuente' => 'nullable|string|max:200',
            'proyecto' => 'nullable|string|max:200',
            'partida' => 'nullable|string|max:200',
            'concepto' => 'required|string|max:3000',
        ], ['concepto.required' => 'Captura el concepto de la factura.']);
        if ((filled($validated['partida']) || filled($validated['proyecto']) || filled($validated['fuente'])) && ! $existe($validated['fuente'], $validated['proyecto'], $validated['partida'])) {
            throw ValidationException::withMessages(['partida' => 'Esa combinación de partida, proyecto y fuente no existe en el presupuesto de la secretaría.']);
        }
        if ($capitulo1000($validated['partida'])) {
            throw ValidationException::withMessages(['partida' => PresupuestoService::MENSAJE_CAPITULO_1000]);
        }
        $factura->update([...$validated, 'concepto' => mb_strtoupper(trim($validated['concepto']))]);
        // Corrigiendo una no validada: sigue así hasta que el área vuelva a solicitar su revisión.
        if ($this->corregible($tramite, $factura)) {
            return response()->json(['message' => 'Factura clasificada. Cuando esté lista, vuelve a solicitar su revisión.']);
        }
        $factura->reiniciarRevision();

        return response()->json(['message' => 'Factura clasificada.']);
    }

    public function quitarFactura(TramiteServicio $tramite, TramiteServicioFactura $factura): JsonResponse
    {
        $this->exigirFacturaEditable($tramite, $factura);
        if ($this->corregible($tramite, $factura) && $tramite->facturas()->count() === 1) {
            return $this->error('Es la única factura: para no seguir con el trámite, cancélalo.');
        }
        $rutas = array_filter([$factura->xml_path, $factura->pdf_path]);
        DB::transaction(function () use ($tramite, $factura) {
            $factura->delete();
            $tramite->reiniciarSuficiencia();
            if (! $tramite->esFondo() && ! $tramite->facturas()->exists()) {
                $tramite->update(['proveedor_rfc' => null, 'proveedor_nombre' => null]);
            }
        });
        Storage::disk('local')->delete($rutas);

        return response()->json(['message' => 'Factura '.($factura->serieFolio() ?? $factura->uuid).' cancelada: se quitó del trámite (se puede volver a subir en otro).']);
    }

    /**
     * Sustituye el XML de una factura (p. ej. una no validada): se agrega la nueva con las mismas validaciones y se
     * quita la anterior. Si la nueva no pasa, la anterior se queda.
     */
    public function sustituirXml(Request $request, TramiteServicio $tramite, TramiteServicioFactura $factura, FacturasTramite $facturas): JsonResponse
    {
        $this->exigirFacturaEditable($tramite, $factura);
        $corrigiendo = $this->corregible($tramite, $factura);
        $observacion = $factura->revision_observaciones;
        $request->validate(['xml' => 'required|file|max:2048'], [], ['xml' => 'factura (XML)']);
        $anterior = $factura->serieFolio() ?? $factura->uuid;
        $rutas = array_filter([$factura->xml_path, $factura->pdf_path]);
        $r = $facturas->agregar($tramite, file_get_contents($request->file('xml')->getRealPath()));
        $factura->delete();
        Storage::disk('local')->delete(array_diff($rutas, array_filter([$r['factura']->xml_path])));
        // Fondo en revisión: la nueva queda con el área (no validada) hasta que la clasifique y solicite su revisión.
        if ($corrigiendo) {
            $tramite->reiniciarSuficiencia();
            $r['factura']->update(['revision' => 'rechazada', 'revision_observaciones' => "Sustituye a la factura {$anterior}. ".($observacion ?? '')]);
        }

        return response()->json(['id' => $r['factura']->id, 'message' => "Factura {$anterior} sustituida: {$r['message']} Clasifícala.", 'aviso' => $r['aviso']], 201);
    }

    /**
     * Fondo revolvente: Control Presupuestal revisa una factura del fondo enviado a validar: la valida o no (con la
     * observación para el área). El fondo se valida cuando todas están validadas.
     */
    public function revisarFactura(Request $request, TramiteServicio $tramite, TramiteServicioFactura $factura): JsonResponse
    {
        $this->autorizar($tramite);
        abort_unless($tramite->revisaPorFactura() && $request->user()->can($tramite->permiso('validar')), 403);
        abort_unless($factura->tramite_servicio_id === $tramite->id, 404);
        if ($tramite->estado !== 'por_validar') {
            return $this->error('Las facturas se revisan cuando el trámite está enviado a validar.');
        }
        $validated = $request->validate([
            'revision' => 'required|in:validada,rechazada,pendiente',
            'observaciones' => 'nullable|required_if:revision,rechazada|string|min:5|max:2000',
        ], [
            'observaciones.required_if' => 'Escribe por qué no se valida la factura.',
            'observaciones.min' => 'Explica qué hay que corregir en la factura.',
        ]);
        $pendiente = $validated['revision'] === 'pendiente';
        $factura->update([
            'revision' => $pendiente ? null : $validated['revision'],
            'revision_observaciones' => $validated['revision'] === 'rechazada' ? trim($validated['observaciones']) : null,
            'revisada_at' => $pendiente ? null : now(),
            'revisada_user_id' => $pendiente ? null : $request->user()->id,
        ]);
        $nombre = $factura->serieFolio() ?? $factura->uuid;
        // Servicios: una factura no validada (o regresada a revisar) invalida la suficiencia ya revisada.
        if ($validated['revision'] !== 'validada') {
            $tramite->reiniciarSuficiencia();
        }

        return response()->json(['message' => match ($validated['revision']) {
            'validada' => "Factura {$nombre} validada.".($tramite->unsetRelation('facturas')->facturasValidadas()
                ? ($tramite->esFondo() ? ' Ya están todas: falta validar el trámite para generar su CLC.' : ' Ya están todas: falta validar la suficiencia y generar.') : ''),
            'rechazada' => "Factura {$nombre} no validada: el área puede corregirla, sustituirla o cancelarla y volver a solicitar su revisión.",
            default => "Factura {$nombre} otra vez por revisar.",
        }]);
    }

    /** Fondo en revisión: el área ya corrigió una factura no validada y vuelve a solicitar que Control Presupuestal la revise. */
    public function solicitarRevision(TramiteServicio $tramite, TramiteServicioFactura $factura): JsonResponse
    {
        $this->exigirFacturaEditable($tramite, $factura);
        if (! $this->corregible($tramite, $factura)) {
            return $this->error('Solo se vuelve a solicitar la revisión de una factura no validada de un fondo enviado a validar.');
        }
        if (! $factura->clasificada($tramite->esFondo())) {
            return $this->error($tramite->esFondo()
                ? 'Antes clasifícala: tipo de gasto (en viáticos, la comisión), concepto y la partida, proyecto y fuente de cada artículo.'
                : 'Antes clasifícala: partida, proyecto, fuente y concepto.');
        }
        $factura->update(['revision' => null, 'revision_observaciones' => null, 'revisada_at' => null, 'revisada_user_id' => null]);
        $tramite->reiniciarSuficiencia();

        return response()->json(['message' => 'Factura '.($factura->serieFolio() ?? $factura->uuid).' enviada otra vez a revisión'
            .($tramite->esFondo() ? ' de Control Presupuestal.' : '.')]);
    }

    public function descargarXml(TramiteServicio $tramite, TramiteServicioFactura $factura)
    {
        $this->autorizar($tramite);
        abort_unless($factura->tramite_servicio_id === $tramite->id && Storage::disk('local')->exists($factura->xml_path), 404);

        return Storage::disk('local')->download($factura->xml_path, "{$factura->uuid}.xml", ['Content-Type' => 'application/xml']);
    }

    /** PDF (representación impresa) de una factura del trámite; si ya tenía uno, lo sustituye. */
    public function subirPdf(Request $request, TramiteServicio $tramite, TramiteServicioFactura $factura): JsonResponse
    {
        $this->exigirFacturaEditable($tramite, $factura);
        $request->validate(['pdf' => 'required|file|mimes:pdf|max:5120'], ['pdf.mimes' => 'El archivo debe ser un PDF.', 'pdf.max' => 'El PDF puede ser de hasta 5 MB.']);
        $ruta = "tramites-servicio/{$tramite->año}/{$tramite->folio_completo}_{$factura->uuid}.pdf";
        Storage::disk('local')->put($ruta, file_get_contents($request->file('pdf')->getRealPath()));
        $factura->update(['pdf_path' => $ruta]);
        if (! $this->corregible($tramite, $factura)) {
            $factura->reiniciarRevision();
        }

        return response()->json(['message' => 'PDF de la factura guardado.']);
    }

    public function descargarPdf(TramiteServicio $tramite, TramiteServicioFactura $factura)
    {
        $this->autorizar($tramite);
        abort_unless($factura->tramite_servicio_id === $tramite->id && $factura->pdf_path && Storage::disk('local')->exists($factura->pdf_path), 404);

        return Storage::disk('local')->download($factura->pdf_path, "{$factura->uuid}.pdf", ['Content-Type' => 'application/pdf']);
    }

    /** El área lo envía a validar: con facturas clasificadas, y el proveedor registrado (servicio) o el trabajador (fondo). */
    public function enviar(TramiteServicio $tramite): JsonResponse
    {
        $this->exigirEditable($tramite);
        $tramite->load('facturas');
        $fondo = $tramite->esFondo();
        if ($tramite->facturas->isEmpty()) {
            return $this->error('Sube al menos una factura.');
        }
        if ($sinClasificar = $tramite->facturas->reject(fn ($f) => $f->clasificada($fondo))->count()) {
            return $this->error($fondo
                ? "Falta el tipo de gasto (en viáticos, la comisión), el concepto o la partida, proyecto y fuente de los artículos de {$sinClasificar} factura(s)."
                : "Falta asignar partida, proyecto, fuente y concepto a {$sinClasificar} factura(s).");
        }
        if ($fondo && ! $tramite->trabajador_nombre) {
            return $this->error('Captura el nombre del trabajador a cuyo favor va la CLC.');
        }
        if ($tramite->esCombustible()) {
            $faltan = $tramite->cargas()->whereNull('tramite_servicio_factura_id')->reorder('factura_folio')->distinct()->pluck('factura_folio');
            if ($faltan->isNotEmpty()) {
                return $this->error("Faltan los XML de {$faltan->count()} factura(s) del Excel del proveedor: {$faltan->take(10)->implode(', ')}".($faltan->count() > 10 ? '…' : '.'));
            }
        }
        if ($impedimento = $tramite->impedimentoProveedor()) {
            return $this->error($impedimento);
        }

        // Cada envío se revisa de nuevo: la suficiencia anterior ya no cuenta.
        $tramite->update(['estado' => 'por_validar', 'enviado_at' => now(), 'observaciones' => $tramite->revisaPorFactura() ? null : $tramite->observaciones,
            'suficiencia' => null, 'suficiencia_detalle' => null, 'suficiencia_at' => null, 'suficiencia_user_id' => null]);

        return response()->json(['message' => $fondo
            ? "{$tramite->folio_completo} enviado a Control Presupuestal: revisa cada factura y lo valida."
            : "{$tramite->folio_completo} enviado a validar."]);
    }

    /** Lo valida quien tiene el permiso: se generan la requisición y la CLC (y en servicios, la orden de compra). */
    public function validar(Request $request, TramiteServicio $tramite, GeneradorTramiteServicio $generador): JsonResponse
    {
        $this->autorizar($tramite);
        abort_unless($this->puedeGenerar($tramite, $request->user(), false), 403, 'Se genera cuando están validadas todas sus facturas.');
        if ($tramite->revisaPorFactura() && $tramite->estado === 'por_validar') {
            $facturas = $tramite->facturas()->get();
            if ($rechazadas = $facturas->where('revision', 'rechazada')->count()) {
                return $this->error("Hay {$rechazadas} factura(s) no validada(s): el área tiene que corregirlas o cancelarlas y volver a solicitar su revisión (o regrésale el trámite).");
            }
            if ($pendientes = $facturas->where('revision', '!==', 'validada')->count()) {
                return $this->error("Falta revisar {$pendientes} factura(s): valida cada factura antes de ".($tramite->esFondo() ? 'validar el fondo.' : 'generar la requisición, la orden de compra y la CLC.'));
            }
        }
        $requisicion = $generador->generar($tramite, $request->user());
        $orden = OrdenCompra::where('tramite_servicio_id', $tramite->id)->first();

        return response()->json([
            'message' => $tramite->esFondo()
                ? ($tramite->esViatico() ? 'Viáticos validados' : 'Fondo revolvente validado').": requisición {$requisicion->folio_completo} y CLC {$orden?->clc_folio_completo} a favor de {$tramite->trabajador_nombre}; la CLC ya está recibida en Control Presupuestal. Ya se pueden imprimir."
                : ($tramite->esCombustible() ? 'Bitácora de combustible validada' : 'Trámite validado').": requisición {$requisicion->folio_completo}, orden de compra {$orden?->folio_completo} y CLC {$orden?->clc_folio_completo} generadas. Ya se pueden imprimir.",
        ]);
    }

    /**
     * Servicios y combustible, primer paso: revisa la suficiencia presupuestal de las facturas sin generar nada. Se
     * puede repetir (p. ej. tras una modificación presupuestal).
     */
    public function suficiencia(Request $request, TramiteServicio $tramite, GeneradorTramiteServicio $generador): JsonResponse
    {
        $this->autorizar($tramite);
        abort_unless($tramite->requiereSuficienciaPrevia(), 404);
        abort_unless($this->puedeGenerar($tramite, $request->user(), false), 403, 'La suficiencia se valida cuando están validadas todas sus facturas.');
        // Servicios: primero se valida cada factura.
        if ($tramite->revisaPorFactura() && ($faltan = $tramite->facturas()->where(fn ($q) => $q->whereNull('revision')->orWhere('revision', '!=', 'validada'))->count())) {
            return $this->error("Primero valida cada factura: falta(n) {$faltan} por validar o corregir.");
        }
        $r = $generador->revisarSuficiencia($tramite, $request->user());
        $faltan = collect($r['partidas'])->where('suficiente', false)
            ->map(fn ($p) => "{$p['partida']} (proy. {$p['proyecto']}, fte. {$p['fuente']}): faltan $".number_format($p['faltante'], 2))->implode('; ');

        return response()->json(['suficiente' => $r['suficiente'], 'message' => $r['suficiente']
            ? 'Con suficiencia presupuestal por $'.number_format($r['total'], 2).'. Ya puedes generar la requisición, la orden de compra y la CLC.'
            : "Sin suficiencia presupuestal: {$faltan}. Se requiere una modificación presupuestal; después vuelve a validar la suficiencia."]);
    }

    /** No lo valida: regresa al área con las observaciones para que lo corrija. */
    public function rechazar(Request $request, TramiteServicio $tramite): JsonResponse
    {
        $this->autorizar($tramite);
        abort_unless($request->user()->can($tramite->permiso('validar')), 403);
        if ($tramite->estado !== 'por_validar') {
            return $this->error('Solo se regresa uno enviado a validar.');
        }
        // Fondo: si ya hay facturas no validadas, sus observaciones bastan (las generales son opcionales).
        $rechazadas = $tramite->revisaPorFactura() ? $tramite->facturas()->where('revision', 'rechazada')->get() : collect();
        $validated = $request->validate(['observaciones' => ($rechazadas->isEmpty() ? 'required' : 'nullable').'|string|min:5|max:3000'],
            ['observaciones.required' => 'Escribe las observaciones para el área.', 'observaciones.min' => 'Explica qué hay que corregir.']);
        $observaciones = trim((string) ($validated['observaciones'] ?? ''))
            ?: "{$rechazadas->count()} factura(s) no validada(s): corrígelas, sustitúyelas o quítalas y vuelve a enviarlo.";
        $tramite->update(['estado' => 'rechazado', 'observaciones' => $observaciones]);

        return response()->json(['message' => "{$tramite->folio_completo} regresado al área con observaciones."]);
    }

    public function cancelar(Request $request, TramiteServicio $tramite, GeneradorTramiteServicio $generador): JsonResponse
    {
        $this->autorizar($tramite);
        if ($tramite->estado === 'validado' && ! $tramite->esFondo()) {
            return $this->error('Ya validado no se cancela aquí: se cancela su CLC y su requisición.');
        }
        if (! $this->puedeCancelar($tramite, $request->user())) {
            return $this->error($tramite->estado === 'cancelado' ? 'Ya está cancelado.' : 'No puedes cancelarlo en el estado en que está.');
        }
        $validated = $request->validate(['motivo' => 'required|string|min:5|max:1000'],
            ['motivo.required' => 'Indica el motivo de la cancelación.', 'motivo.min' => 'El motivo debe tener al menos 5 caracteres.']);
        $cancelado = $generador->cancelar($tramite, $request->user(), trim($validated['motivo']));

        return response()->json(['message' => "Cancelado: {$cancelado}. Sus facturas quedan libres para usarse en otro trámite."]);
    }

    /**
     * Antes de validarlo lo cancela quien captura o quien valida. Un fondo validado lo cancela quien valida (o un
     * administrador), y con él su CLC y su requisición.
     */
    private function puedeCancelar(TramiteServicio $tramite, $user): bool
    {
        if (in_array($tramite->estado, ['captura', 'rechazado', 'por_validar'], true)) {
            return $this->puedeCapturar($user) || $user->can($tramite->permiso('validar'));
        }

        return $tramite->estado === 'validado' && $tramite->esFondo()
            && ($user->can($tramite->permiso('validar')) || $user->hasRole(['Super Admin', 'Admin']));
    }

    // ----------------------------------------------------------------

    /** Estados para el filtro, con los pasos intermedios de la validación según el tipo. */
    private function estadosFiltro(): array
    {
        $estados = TramiteServicio::ESTADOS;
        $intermedios = match ($this->tipo()) {
            'servicio' => ['facturas_validadas' => 'Facturas validadas', 'falta_generar' => TramiteServicio::TEXTO_FALTA_GENERAR],
            'fondo', 'viatico' => ['facturas_validadas' => TramiteServicio::TEXTO_FACTURAS_VALIDADAS_FONDO],
            'combustible' => ['falta_generar' => TramiteServicio::TEXTO_FALTA_GENERAR],
            default => [],
        };

        return array_slice($estados, 0, 2, true) + $intermedios + array_slice($estados, 2, 2, true)
            + ['clc_en_tramite' => 'Validado, CLC en trámite', 'clc_pagada' => 'Validado, CLC pagada'] + array_slice($estados, 4, null, true);
    }

    /** servicio (rutas /servicios) o fondo (rutas /fondos). */
    private function tipo(): string
    {
        $tipo = request()->route('tipo') ?? 'servicio';

        return array_key_exists($tipo, TramiteServicio::TIPOS) ? $tipo : 'servicio';
    }

    private function permiso(string $accion): string
    {
        return TramiteServicio::TIPOS[$this->tipo()]['permiso'].'-'.$accion;
    }

    private function reglasTrabajador(): array
    {
        return in_array($this->tipo(), ['fondo', 'viatico'], true) ? [
            'trabajador_nombre' => 'nullable|string|max:300',
            'trabajador_numero' => 'nullable|string|max:30',
            'trabajador_puesto' => 'nullable|string|max:200',
        ] : [];
    }

    private function datosTrabajador(array $validated): array
    {
        return in_array($this->tipo(), ['fondo', 'viatico'], true) ? [
            'trabajador_nombre' => filled($validated['trabajador_nombre'] ?? null) ? mb_strtoupper(trim($validated['trabajador_nombre'])) : null,
            'trabajador_numero' => filled($validated['trabajador_numero'] ?? null) ? trim($validated['trabajador_numero']) : null,
            'trabajador_puesto' => filled($validated['trabajador_puesto'] ?? null) ? mb_strtoupper(trim($validated['trabajador_puesto'])) : null,
        ] : [];
    }

    /**
     * Ve todas las secretarías quien valida y los administradores; en combustible, también la unidad de combustibles
     * (combustible-cargar). Quien solo captura (cada secretaría) ve las suyas.
     */
    private function veTodos($user): bool
    {
        return $user->can($this->permiso('validar')) || $user->hasRole(['Super Admin', 'Admin'])
            || ($this->tipo() === 'combustible' && $user->can('combustible-cargar'));
    }

    private function autorizar(TramiteServicio $tramite): void
    {
        // La ruta (servicios / fondos) debe coincidir con el tipo del registro.
        abort_unless($tramite->tipo === $this->tipo(), 404);
        if ($this->veTodos(auth()->user())) {
            return;
        }
        $this->autorizarUnidad((int) $tramite->id_cat_egreso_unidad_administrativa);
    }

    private function autorizarUnidad(int $unidad): void
    {
        $user = auth()->user();
        if ($this->veTodos($user)) {
            return;
        }
        abort_unless(in_array($unidad, EgresoUnidadAdministrativa::idsMismaClave($user->id_cat_egreso_unidad_administrativa), true), 403,
            'No pertenece a tu secretaría.');
    }

    /**
     * Fondo o viáticos enviado a validar: el área puede corregir (clasificar, sustituir su XML o PDF), cancelar y volver
     * a solicitar la revisión de una factura que Control Presupuestal no validó, sin que le regresen todo el fondo.
     */
    private function corregible(TramiteServicio $tramite, TramiteServicioFactura $factura): bool
    {
        return $tramite->revisaPorFactura() && $tramite->estado === 'por_validar' && $factura->revision === 'rechazada';
    }

    /** Editar una factura: con el trámite en captura o no validado, o (fondo) si es una factura no validada. */
    private function exigirFacturaEditable(TramiteServicio $tramite, TramiteServicioFactura $factura): void
    {
        $this->autorizar($tramite);
        abort_unless($factura->tramite_servicio_id === $tramite->id, 404);
        abort_unless($this->puedeCapturar(auth()->user()), 403);
        if (! $tramite->editable() && ! $this->corregible($tramite, $factura)) {
            throw ValidationException::withMessages(['tramite' => $tramite->revisaPorFactura() && $tramite->estado === 'por_validar'
                ? 'Mientras se revisa, solo se corrigen las facturas que no se validaron.'
                : 'Ya no se puede modificar (está '.mb_strtolower($tramite->estadoTexto()).').']);
        }
    }

    /** Captura (crea, sube y clasifica facturas): el permiso -create del tipo; en combustible, también la unidad de combustibles. */
    private function puedeCapturar($user): bool
    {
        return $user->can($this->permiso('create')) || ($this->tipo() === 'combustible' && $user->can('combustible-cargar'));
    }

    /**
     * Combustible: cuando ya están sus XML, el área (o la unidad de combustibles) valida la suficiencia y genera la
     * requisición, la orden de compra y la CLC, sin enviarla a validar. Quien tiene combustible-validar también puede.
     */
    private function puedeGenerarCombustible(TramiteServicio $tramite, $user): bool
    {
        return $tramite->esCombustible() && in_array($tramite->estado, ['captura', 'rechazado', 'por_validar'], true)
            && ($this->puedeCapturar($user) || $user->can($tramite->permiso('validar')));
    }

    /**
     * Validar la suficiencia y generar requisición, OC y CLC (o validar el fondo). Combustible: el área o la unidad de
     * combustibles. Fondo y viáticos: solo quien valida. Servicios: quien valida o, ya validadas por quien valida todas
     * sus facturas, el área dueña (servicios-create; autorizar() ya la limita a su secretaría). Con $porEstado = false
     * no se revisa el estado (las acciones lo rechazan después con su propio mensaje).
     */
    private function puedeGenerar(TramiteServicio $tramite, $user, bool $porEstado = true): bool
    {
        if ($tramite->esCombustible()) {
            return $this->puedeGenerarCombustible($tramite, $user);
        }
        if ($porEstado && $tramite->estado !== 'por_validar') {
            return false;
        }
        if ($user->can($tramite->permiso('validar'))) {
            return true;
        }

        return $tramite->tipo === 'servicio' && $tramite->estado === 'por_validar' && $this->puedeCapturar($user)
            && $tramite->facturasValidadas();
    }

    private function exigirEditable(TramiteServicio $tramite): void
    {
        $this->autorizar($tramite);
        abort_unless($this->puedeCapturar(auth()->user()), 403);
        if (! $tramite->editable()) {
            throw ValidationException::withMessages(['tramite' => 'Ya no se puede modificar (está '.mb_strtolower($tramite->estadoTexto()).').']);
        }
    }

    private function error(string $mensaje): JsonResponse
    {
        return response()->json(['message' => $mensaje], 422);
    }
}
