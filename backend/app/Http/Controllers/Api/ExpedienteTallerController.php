<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Firmante;
use App\Models\VehiculoMantenimiento;
use App\Models\VehiculoMantenimientoCotizacion;
use App\Models\VehiculoMantenimientoFoto;
use App\Services\NumeroALetras;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Expediente de reparación del taller (Unidad de Control y Mantenimiento Vehicular). Cada mantenimiento es un
 * expediente con 7 pasos: 1. solicitud de reparación de unidad motriz (folio UCYMV), 2. diagnóstico,
 * 3. cotizaciones de proveedores, 4. requisición, 5. orden de compra, 6. CLC (las tres ya las hace el sistema)
 * y 7. bitácora del vehículo. Si cuesta más de $10,000 con IVA lleva además acta de entrega-recepción.
 */
class ExpedienteTallerController extends Controller
{
    public const FORMATOS = [
        'solicitud' => 'Solicitud de reparación',
        'fotos' => 'Fotos de la unidad',
        'diagnostico' => 'Hoja de diagnóstico',
        'bitacora' => 'Bitácora de mantenimiento',
        'acta' => 'Acta de entrega-recepción',
        'completo' => 'Expediente completo',
    ];

    public function show(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        $this->autorizarConsulta($request, $mantenimiento);
        $this->cargar($mantenimiento);
        $m = $mantenimiento;
        $v = $m->vehiculo;
        $req = $m->requisicion;
        [$costo, $situacion, $orden] = $m->costo();
        $requiereActa = $costo > VehiculoMantenimiento::MONTO_ACTA;
        $taller = $request->user()->can('vehiculos-mantenimiento');

        $revision = $m->tipo === 'revision';
        $pasos = [
            'solicitud' => $m->ucymv_folio !== null,
            'aprobado' => $m->aprobado_at !== null || $m->fecha_recepcion !== null,
            'recibido' => $m->fecha_recepcion !== null,
            'fotos' => $m->fotos->contains('tipo', 'placa'),
            'revision' => ! $revision || $m->revision_resultado !== null,
            'diagnostico' => filled($m->diagnostico),
            'cotizaciones' => $m->cotizaciones->isNotEmpty(),
            'requisicion' => $req !== null && $req->cancelada_at === null,
            'orden' => $orden !== null,
            'clc' => $orden?->clc_folio_completo !== null && $orden?->clc_cancelada_at === null,
            'bitacora' => $m->estado === 'entregado',
            'acta' => ! $requiereActa || ($m->acta_fecha !== null && filled($m->acta_recibe) && filled($m->acta_entrega)),
        ];

        return response()->json([
            'id' => $m->id,
            'folio' => $m->folio_completo,
            'folio_ucymv' => $m->folioUcymv(),
            'estado' => $m->estado,
            'estado_texto' => VehiculoMantenimiento::ESTADOS[$m->estado] ?? $m->estado,
            'fecha_solicitud' => $m->fecha_solicitud?->toDateString(),
            'fecha_programada' => $m->fecha_programada?->setTimezone('America/Mexico_City')->format('Y-m-d\TH:i'),
            'fecha_programada_texto' => $m->textoProgramada(),
            'no_procede' => $m->estado === 'no_procede' ? [
                'motivo' => $m->no_procede_motivo,
                'fecha' => $m->no_procede_at?->setTimezone('America/Mexico_City')->format('d/m/Y H:i'),
            ] : null,
            'revision' => $revision ? [
                'resultado' => $m->revision_resultado,
                'resultado_texto' => VehiculoMantenimiento::RESULTADOS_REVISION[$m->revision_resultado] ?? null,
                'hallazgo' => $m->hallazgo,
                'fecha' => $m->hallazgo_at?->setTimezone('America/Mexico_City')->format('d/m/Y H:i'),
            ] : null,
            'fotos' => $m->fotos->map(fn (VehiculoMantenimientoFoto $f) => [
                'id' => $f->id, 'tipo' => $f->tipo, 'tipo_texto' => VehiculoMantenimientoFoto::TIPOS[$f->tipo] ?? $f->tipo,
                'momento' => VehiculoMantenimientoFoto::MOMENTOS[$f->momento] ?? $f->momento, 'nombre' => $f->archivo_nombre,
                'fecha' => $f->created_at?->setTimezone('America/Mexico_City')->format('d/m/Y H:i'),
            ]),
            'tipos_foto' => VehiculoMantenimientoFoto::TIPOS,
            'fecha_recepcion' => $m->fecha_recepcion?->toDateString(),
            'fecha_entrega' => $m->fecha_entrega?->toDateString(),
            'kilometraje' => $m->kilometraje,
            'tipo' => $m->tipo,
            'tipo_texto' => VehiculoMantenimiento::TIPOS[$m->tipo] ?? $m->tipo,
            'descripcion' => $m->descripcion,
            'vehiculo' => [
                'id' => $v?->id, 'texto' => $m->textoVehiculo(), 'numero_economico' => $v?->numero_economico, 'placas' => $v?->placas,
                'marca' => $v?->marca, 'linea' => $v?->linea, 'modelo' => $v?->modelo, 'tipo' => $v?->tipo, 'serie' => $v?->serie,
                'inventario' => $v?->numero_resguardo, 'resguardante' => $v?->resguardante,
            ],
            'secretaria' => $m->unidadAdministrativa ? trim($m->unidadAdministrativa->clave.' '.$m->unidadAdministrativa->nombre) : null,
            'departamento' => $m->departamento?->nombre,
            'solicitud' => [
                'subdireccion' => $m->subdireccion,
                'resguardante' => $m->resguardante ?? $v?->resguardante,
                'solicitante' => $m->solicitante ?? $m->entrega,
                'autoriza' => $m->autoriza ?? Firmante::titular('taller_vehicular', $m->id_cat_egreso_unidad_administrativa, $m->fecha_recepcion)['nombre'],
                'enlace_administrativo' => $m->enlace_administrativo,
            ],
            'diagnostico' => [
                'fecha' => $m->diagnostico_fecha?->toDateString(),
                'diagnostico' => $m->diagnostico,
                'necesario' => $m->diagnostico_necesario,
                'diagnostica' => $m->diagnostica,
            ],
            'bitacora' => [
                'forma_pago' => $m->bitacora_forma_pago,
                'observaciones' => $m->bitacora_observaciones,
            ],
            'acta' => [
                'fecha' => $m->acta_fecha?->setTimezone('America/Mexico_City')->format('Y-m-d\TH:i'),
                'recibe' => $m->acta_recibe,
                'entrega' => $m->acta_entrega,
                'conceptos' => $this->conceptosActa($m),
            ],
            'cotizaciones' => $m->cotizaciones->map(fn (VehiculoMantenimientoCotizacion $c) => [
                'id' => $c->id, 'proveedor' => $c->proveedor, 'importe' => $c->importe, 'archivo' => $c->archivo_nombre, 'elegida' => $c->elegida,
            ]),
            'requisicion' => $req ? [
                'id' => $req->id_tb_egreso_requisicion,
                'folio' => $req->folio_completo,
                'estado' => $req->catEgresoRequisicionEstado?->descripcion,
                'total' => (float) $req->total,
                'cancelada' => $req->cancelada_at !== null,
            ] : null,
            'orden' => $orden ? [
                'id' => $orden->id,
                'folio' => $orden->folio_completo,
                'fecha' => $orden->fecha?->toDateString(),
                'importe' => (float) $orden->importe,
                'proveedor' => $orden->proveedor?->nombre,
                'cfdi' => $orden->xml_uuid,
                'clc' => $orden->clc_cancelada_at ? null : $orden->clc_folio_completo,
            ] : null,
            'costo' => $costo,
            'situacion' => $situacion,
            'monto_acta' => VehiculoMantenimiento::MONTO_ACTA,
            'requiere_acta' => $requiereActa,
            'pasos' => $pasos,
            'formatos' => self::FORMATOS,
            // Captura el taller; el área solo consulta. Cancelado o no procede ya no se toca.
            'puede_editar' => $taller && ! in_array($m->estado, ['cancelado', 'no_procede'], true),
            'puede_recibir' => $taller && in_array($m->estado, VehiculoMantenimiento::POR_RECIBIR, true),
            // Diagnóstico, cotizaciones, requisición y orden de compra: desde que se aprueba, sin esperar el vehículo.
            'en_tramite' => in_array($m->estado, [...VehiculoMantenimiento::EN_TRAMITE, 'entregado'], true),
            // Una revisión solo lleva requisición si en ella surgió una falla.
            'puede_requisicion' => $request->user()->can('requisiciones-create') && in_array($m->estado, VehiculoMantenimiento::EN_TRAMITE, true)
                && (! $revision || $m->revision_resultado === 'con_hallazgo'),
            'puede_revision' => $taller && $revision && $m->estado === 'en_taller',
            'puede_avisar' => $taller && ! in_array($m->estado, ['cancelado', 'no_procede'], true),
        ]);
    }

    /** 1. Solicitud de reparación. Al guardarla por primera vez toma su folio UCYMV (consecutivo por año). */
    public function guardarSolicitud(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        $datos = $request->validate([
            'subdireccion' => 'nullable|string|max:200',
            'resguardante' => 'nullable|string|max:200',
            'solicitante' => 'nullable|string|max:200',
            'autoriza' => 'nullable|string|max:200',
            'enlace_administrativo' => 'nullable|string|max:200',
        ]);

        DB::transaction(function () use ($mantenimiento, $datos) {
            if ($mantenimiento->ucymv_folio === null) {
                $año = (int) ($mantenimiento->fecha_solicitud ?? $mantenimiento->fecha_recepcion ?? now())->format('Y');
                $datos['ucymv_año'] = $año;
                $datos['ucymv_folio'] = (VehiculoMantenimiento::where('ucymv_año', $año)->lockForUpdate()->max('ucymv_folio') ?? 0) + 1;
            }
            $mantenimiento->update($datos);
        });

        return response()->json(['message' => 'Solicitud de reparación guardada ('.$mantenimiento->fresh()->folioUcymv().').']);
    }

    /** 2. Diagnóstico de la unidad. */
    public function guardarDiagnostico(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        abort_unless(in_array($mantenimiento->estado, [...VehiculoMantenimiento::EN_TRAMITE, 'entregado'], true), 422,
            'Primero aprueba la solicitud: el diagnóstico se hace con la solicitud aprobada o el vehículo en el taller.');
        $desde = $mantenimiento->fecha_recepcion ?? $mantenimiento->fecha_solicitud;
        $datos = $request->validate([
            'fecha' => 'required|date|before_or_equal:today|after_or_equal:'.$desde->toDateString(),
            'diagnostico' => 'required|string|min:5|max:3000',
            'necesario' => 'nullable|string|max:3000',
            'diagnostica' => 'required|string|max:200',
        ], [
            'fecha.after_or_equal' => $mantenimiento->fecha_recepcion ? 'El diagnóstico no puede ser antes de que el vehículo llegara al taller.' : 'El diagnóstico no puede ser antes de la solicitud.',
            'fecha.before_or_equal' => 'La fecha no puede ser futura.',
            'diagnostico.required' => 'Escribe el diagnóstico de la unidad.',
            'diagnostico.min' => 'Escribe el diagnóstico de la unidad.',
            'diagnostica.required' => 'Indica quién diagnostica la unidad.',
        ]);

        $mantenimiento->update([
            'diagnostico_fecha' => $datos['fecha'], 'diagnostico' => $datos['diagnostico'],
            'diagnostico_necesario' => $datos['necesario'] ?? null, 'diagnostica' => $datos['diagnostica'],
        ]);

        return response()->json(['message' => 'Diagnóstico guardado.']);
    }

    /** 7. Datos de la bitácora que no salen del sistema. */
    public function guardarBitacora(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        $datos = $request->validate([
            'forma_pago' => 'nullable|string|max:200',
            'observaciones' => 'nullable|string|max:2000',
        ]);
        $mantenimiento->update(['bitacora_forma_pago' => $datos['forma_pago'] ?? null, 'bitacora_observaciones' => $datos['observaciones'] ?? null]);

        return response()->json(['message' => 'Bitácora guardada.']);
    }

    /** Acta de entrega-recepción (expedientes de más de $10,000 con IVA). */
    public function guardarActa(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        $datos = $request->validate([
            'fecha' => 'required|date',
            'recibe' => 'required|string|max:200',
            'entrega' => 'required|string|max:200',
            'conceptos' => 'array|max:200',
            'conceptos.*.marca' => 'nullable|string|max:150',
            'conceptos.*.presentacion' => 'nullable|string|max:150',
            'conceptos.*.garantia' => 'nullable|string|max:50',
        ], [
            'fecha.required' => 'Indica la fecha y hora de la entrega.',
            'recibe.required' => 'Indica quién recibe por el municipio.',
            'entrega.required' => 'Indica quién entrega por el proveedor.',
        ]);

        $mantenimiento->update([
            'acta_fecha' => Carbon::parse($datos['fecha'], 'America/Mexico_City')->utc(),
            'acta_recibe' => $datos['recibe'],
            'acta_entrega' => $datos['entrega'],
            'acta_conceptos' => array_values(array_map(fn ($c) => [
                'marca' => $c['marca'] ?? null, 'presentacion' => $c['presentacion'] ?? null, 'garantia' => $c['garantia'] ?? null,
            ], $datos['conceptos'] ?? [])),
        ]);

        return response()->json(['message' => 'Acta de entrega-recepción guardada.']);
    }

    /**
     * Resultado de una revisión (apretón de tuercas, relleno de fluidos…). Con hallazgo: se describe la falla, desde ahí
     * se hacen requisición, orden de compra y CLC, y se avisa al área qué problema surgió.
     */
    public function guardarRevision(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        abort_unless($mantenimiento->tipo === 'revision', 422, 'Este expediente no es una revisión.');
        abort_unless($mantenimiento->estado === 'en_taller', 422, 'La revisión se registra con el vehículo en el taller.');
        $datos = $request->validate([
            'resultado' => 'required|in:'.implode(',', array_keys(VehiculoMantenimiento::RESULTADOS_REVISION)),
            'hallazgo' => 'required_if:resultado,con_hallazgo|nullable|string|min:10|max:3000',
        ], [
            'resultado.required' => 'Indica si la revisión tuvo hallazgos.',
            'hallazgo.required_if' => 'Describe el problema que surgió en la revisión.',
            'hallazgo.min' => 'Describe el problema con más detalle (al menos 10 letras).',
        ]);
        $conHallazgo = $datos['resultado'] === 'con_hallazgo';
        $req = $mantenimiento->requisicion;
        if (! $conHallazgo && $req && $req->cancelada_at === null) {
            return response()->json(['message' => "Tiene la requisición {$req->folio_completo}: no puede quedar sin hallazgos."], 422);
        }
        // Se avisa la primera vez que surge el hallazgo o si cambia su descripción.
        $avisar = $conHallazgo && trim((string) $datos['hallazgo']) !== trim((string) $mantenimiento->hallazgo);

        $mantenimiento->update([
            'revision_resultado' => $datos['resultado'],
            'hallazgo' => $conHallazgo ? trim($datos['hallazgo']) : null,
            'hallazgo_at' => $conHallazgo ? ($mantenimiento->hallazgo_at ?? now()) : null,
        ]);
        $avisados = $avisar ? $mantenimiento->avisarArea('En la revisión de tu vehículo surgió un problema', [
            'Problema: '.$mantenimiento->hallazgo,
            'El taller hará la requisición, la orden de compra y la CLC para repararlo; te avisaremos sus folios.',
        ]) : 0;

        return response()->json(['message' => $conHallazgo
            ? 'Hallazgo registrado: ya puedes hacer la requisición.'.($avisados ? ' Se avisó al área.' : '')
            : 'Revisión sin hallazgos: ya puedes entregar el vehículo.']);
    }

    /** Avisa al área cómo va su reparación: el problema (si surgió en una revisión) con su requisición, orden de compra y CLC. */
    public function avisarArea(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        abort_if(in_array($mantenimiento->estado, ['cancelado', 'no_procede'], true), 422, 'Este expediente ya está cerrado.');
        $this->cargar($mantenimiento);
        $req = $mantenimiento->requisicion && ! $mantenimiento->requisicion->cancelada_at ? $mantenimiento->requisicion : null;
        [, , $orden] = $mantenimiento->costo();
        $clc = $orden && ! $orden->clc_cancelada_at ? $orden->clc_folio_completo : null;
        $lineas = array_values(array_filter([
            $mantenimiento->hallazgo ? 'Problema encontrado en la revisión: '.$mantenimiento->hallazgo : null,
            $mantenimiento->diagnostico ? 'Diagnóstico: '.$mantenimiento->diagnostico : null,
            'Requisición: '.($req ? "{$req->folio_completo} ({$req->catEgresoRequisicionEstado?->descripcion})" : 'pendiente'),
            'Orden de compra: '.($orden?->folio_completo ?? 'pendiente'),
            'CLC: '.($clc ?? 'pendiente'),
        ]));
        $avisados = $mantenimiento->avisarArea('Avance de la reparación de tu vehículo', $lineas);
        abort_if($avisados === 0, 422, 'No hay a quién avisar: nadie en esa secretaría tiene permiso de solicitar reparaciones.');

        return response()->json(['message' => $avisados === 1 ? 'Se avisó al área.' : "Se avisó a {$avisados} usuarios del área."]);
    }

    /** Fotos de la unidad que sube el taller (placa visible, daño u otras). */
    public function subirFotos(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        abort_if(in_array($mantenimiento->estado, ['cancelado', 'no_procede'], true), 422, 'Este expediente ya está cerrado.');
        $request->validate([
            'tipo' => 'required|in:'.implode(',', array_keys(VehiculoMantenimientoFoto::TIPOS)),
            'fotos' => 'required|array|min:1|max:10',
            'fotos.*' => VehiculoMantenimientoFoto::REGLA,
        ], ['fotos.required' => 'Elige al menos una foto.', 'fotos.*.image' => 'Las fotos deben ser imágenes (JPG o PNG).', 'fotos.*.max' => 'Cada foto puede pesar hasta 15 MB.']);
        $momento = $mantenimiento->fecha_recepcion ? 'recepcion' : 'solicitud';
        foreach ($request->file('fotos') as $archivo) {
            VehiculoMantenimientoFoto::guardar($mantenimiento, $archivo, $request->input('tipo'), $momento, $request->user()->id);
        }

        return response()->json(['message' => count($request->file('fotos')) === 1 ? 'Foto agregada.' : 'Fotos agregadas.'], 201);
    }

    public function borrarFoto(VehiculoMantenimiento $mantenimiento, VehiculoMantenimientoFoto $foto): JsonResponse
    {
        abort_unless($foto->vehiculo_mantenimiento_id === $mantenimiento->id, 404);
        Storage::disk('local')->delete($foto->archivo_path);
        $foto->delete();

        return response()->json(['message' => 'Foto eliminada.']);
    }

    public function archivoFoto(Request $request, VehiculoMantenimiento $mantenimiento, VehiculoMantenimientoFoto $foto)
    {
        $this->autorizarConsulta($request, $mantenimiento);
        abort_unless($foto->vehiculo_mantenimiento_id === $mantenimiento->id && Storage::disk('local')->exists($foto->archivo_path), 404);

        return Storage::disk('local')->response($foto->archivo_path, $foto->archivo_nombre);
    }

    /** 3. Sube una cotización (PDF o imagen) con su proveedor e importe. */
    public function subirCotizacion(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        $datos = $request->validate([
            'proveedor' => 'required|string|max:250',
            'importe' => 'required|numeric|min:0.01|max:99999999',
            'archivo' => 'required|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ], [
            'proveedor.required' => 'Indica el proveedor que cotiza.',
            'importe.required' => 'Indica el importe de la cotización (con IVA).',
            'archivo.required' => 'Adjunta la cotización.',
            'archivo.mimes' => 'La cotización debe ser PDF, JPG o PNG.',
            'archivo.max' => 'La cotización no puede pesar más de 10 MB.',
        ]);
        $archivo = $request->file('archivo');
        $ruta = $archivo->storeAs("taller/{$mantenimiento->id}",
            now()->format('Ymd_His').'_'.preg_replace('/[^A-Za-z0-9._-]/', '_', $archivo->getClientOriginalName()), 'local');

        $mantenimiento->cotizaciones()->create([
            'proveedor' => mb_strtoupper(trim($datos['proveedor'])), 'importe' => $datos['importe'],
            'archivo_path' => $ruta, 'archivo_nombre' => $archivo->getClientOriginalName(),
            // La primera queda como elegida; después se cambia con "Elegir".
            'elegida' => ! $mantenimiento->cotizaciones()->exists(), 'user_id' => $request->user()->id,
        ]);

        return response()->json(['message' => 'Cotización agregada.'], 201);
    }

    public function elegirCotizacion(VehiculoMantenimiento $mantenimiento, VehiculoMantenimientoCotizacion $cotizacion): JsonResponse
    {
        abort_unless($cotizacion->vehiculo_mantenimiento_id === $mantenimiento->id, 404);
        DB::transaction(function () use ($mantenimiento, $cotizacion) {
            $mantenimiento->cotizaciones()->update(['elegida' => false]);
            $cotizacion->update(['elegida' => true]);
        });

        return response()->json(['message' => "Cotización de {$cotizacion->proveedor} elegida."]);
    }

    public function borrarCotizacion(VehiculoMantenimiento $mantenimiento, VehiculoMantenimientoCotizacion $cotizacion): JsonResponse
    {
        abort_unless($cotizacion->vehiculo_mantenimiento_id === $mantenimiento->id, 404);
        Storage::disk('local')->delete($cotizacion->archivo_path);
        $cotizacion->delete();
        if ($cotizacion->elegida) {
            $mantenimiento->cotizaciones()->first()?->update(['elegida' => true]);
        }

        return response()->json(['message' => 'Cotización eliminada.']);
    }

    public function archivoCotizacion(Request $request, VehiculoMantenimiento $mantenimiento, VehiculoMantenimientoCotizacion $cotizacion)
    {
        $this->autorizarConsulta($request, $mantenimiento);
        abort_unless($cotizacion->vehiculo_mantenimiento_id === $mantenimiento->id && Storage::disk('local')->exists($cotizacion->archivo_path), 404);

        return Storage::disk('local')->response($cotizacion->archivo_path, $cotizacion->archivo_nombre);
    }

    /** PDF de un formato del expediente, idéntico al formato en papel del taller. */
    public function pdf(Request $request, VehiculoMantenimiento $mantenimiento, string $formato)
    {
        $this->autorizarConsulta($request, $mantenimiento);
        abort_unless(array_key_exists($formato, self::FORMATOS), 404);
        $this->cargar($mantenimiento);
        $nombre = str_replace('/', '-', $mantenimiento->folio_completo);

        if ($formato === 'completo') {
            return response($this->expedienteCompleto($mantenimiento), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => "inline; filename=\"expediente_{$nombre}.pdf\"",
            ]);
        }

        return $this->pdfFormato($mantenimiento, $formato)->stream("{$formato}_{$nombre}.pdf");
    }

    private function pdfFormato(VehiculoMantenimiento $m, string $formato)
    {
        if ($formato === 'acta') {
            abort_unless($m->requiereActa(), 422, 'El acta de entrega-recepción solo la llevan los expedientes de más de $10,000.');
        }
        $datos = ['m' => $m, 'v' => $m->vehiculo];
        $papel = 'portrait';

        if ($formato === 'solicitud' || $formato === 'diagnostico') {
            $datos['vobo'] = Firmante::vigente('taller_vehicular', 'vobo', null, $m->diagnostico_fecha ?? $m->fecha_recepcion ?? $m->fecha_solicitud);
            $datos['autoriza'] = $m->autoriza ?? Firmante::titular('taller_vehicular', $m->id_cat_egreso_unidad_administrativa, $m->fecha_recepcion)['nombre'];
        }
        if ($formato === 'bitacora') {
            // Bitácora del vehículo: todos sus expedientes, del más antiguo al más reciente.
            $datos['filas'] = VehiculoMantenimiento::where('vehiculo_id', $m->vehiculo_id)->where('estado', '!=', 'cancelado')
                ->with(['requisicion.ordenCompra.proveedor', 'requisicion.tbEgresoRequisicionDetalles'])
                ->orderBy('fecha_solicitud')->orderBy('id')->get();
            $datos['vobo'] = Firmante::vigente('taller_vehicular', 'vobo');
            $datos['titular'] = Firmante::titular('taller_vehicular', $m->vehiculo?->id_cat_egreso_unidad_administrativa ?? $m->id_cat_egreso_unidad_administrativa);
            $papel = 'landscape';
        }
        if ($formato === 'fotos') {
            abort_if($m->fotos->isEmpty(), 422, 'El expediente aún no tiene fotos de la unidad.');
            $datos += ['fotos' => $m->fotos, 'tipos' => VehiculoMantenimientoFoto::TIPOS, 'momentos' => VehiculoMantenimientoFoto::MOMENTOS];
        }
        if ($formato === 'acta') {
            [$costo, , $orden] = $m->costo();
            $datos += ['orden' => $orden, 'costo' => $costo, 'letra' => NumeroALetras::pesos($costo), 'conceptos' => $this->conceptosActa($m)];
        }

        return Pdf::loadView("taller.{$formato}", $datos)->setPaper('letter', $papel);
    }

    /**
     * Un solo PDF con todo el expediente en el orden del taller: solicitud, diagnóstico, cotizaciones, requisición,
     * orden de compra, CLC, bitácora y acta. Lo que no existe todavía (o no se puede leer) se salta.
     */
    private function expedienteCompleto(VehiculoMantenimiento $m): string
    {
        $partes = [];
        $agregar = function (string $titulo, callable $generar) use (&$partes) {
            try {
                $contenido = $generar();
                if ($contenido) {
                    $partes[] = [$titulo, $contenido];
                }
            } catch (HttpExceptionInterface) {
                // Sin permiso o aún no disponible: no va en el expediente.
            }
        };

        $agregar('Solicitud', fn () => $this->pdfFormato($m, 'solicitud')->output());
        if ($m->fotos->isNotEmpty()) {
            $agregar('Fotos de la unidad', fn () => $this->pdfFormato($m, 'fotos')->output());
        }
        $agregar('Diagnóstico', fn () => $this->pdfFormato($m, 'diagnostico')->output());
        foreach ($m->cotizaciones as $c) {
            $agregar("Cotización {$c->proveedor}", fn () => $this->cotizacionComoPdf($c));
        }
        $req = $m->requisicion;
        if ($req && $req->cancelada_at === null) {
            $agregar('Requisición', fn () => app(RequisicionController::class)->pdf($req)->getContent());
        }
        $orden = $req?->ordenCompra;
        if ($orden && ! $orden->cancelada_at) {
            $agregar('Orden de compra', fn () => app(OrdenCompraController::class)->pdf($orden)->getContent());
            if ($orden->clc_folio_completo && ! $orden->clc_cancelada_at) {
                $agregar('CLC', fn () => app(OrdenCompraController::class)->clcPdf($orden)->getContent());
            }
        }
        $agregar('Bitácora', fn () => $this->pdfFormato($m, 'bitacora')->output());
        if ($m->requiereActa()) {
            $agregar('Acta', fn () => $this->pdfFormato($m, 'acta')->output());
        }

        $pdf = new Fpdi;
        $pdf->SetAutoPageBreak(false);
        $omitidos = [];
        foreach ($partes as [$titulo, $contenido]) {
            try {
                $paginas = $pdf->setSourceFile(StreamReader::createByString($contenido));
                for ($i = 1; $i <= $paginas; $i++) {
                    $tpl = $pdf->importPage($i);
                    $tam = $pdf->getTemplateSize($tpl);
                    $pdf->AddPage($tam['orientation'], [$tam['width'], $tam['height']]);
                    $pdf->useTemplate($tpl);
                }
            } catch (Throwable) {
                // PDF con compresión que la versión libre de FPDI no lee (p. ej. algunos escaneos): se avisa.
                $omitidos[] = $titulo;
            }
        }
        if ($omitidos) {
            $pdf->AddPage('P', 'Letter');
            $pdf->SetFont('Helvetica', 'B', 12);
            $pdf->Cell(0, 10, mb_convert_encoding('Documentos que se anexan por separado', 'ISO-8859-1', 'UTF-8'), 0, 1);
            $pdf->SetFont('Helvetica', '', 10);
            foreach ($omitidos as $t) {
                $pdf->MultiCell(0, 6, mb_convert_encoding("- {$t}: el archivo no se pudo unir; imprímelo desde el expediente.", 'ISO-8859-1', 'UTF-8'));
            }
        }

        return $pdf->Output('S');
    }

    /** Cotización en PDF: si es imagen, se pone en una hoja carta. */
    private function cotizacionComoPdf(VehiculoMantenimientoCotizacion $c): ?string
    {
        $disco = Storage::disk('local');
        if (! $disco->exists($c->archivo_path)) {
            return null;
        }
        $contenido = $disco->get($c->archivo_path);
        if (str_ends_with(strtolower($c->archivo_path), '.pdf')) {
            return $contenido;
        }
        $mime = str_ends_with(strtolower($c->archivo_path), '.png') ? 'image/png' : 'image/jpeg';
        $html = '<html><body style="margin:0;text-align:center"><img src="data:'.$mime.';base64,'.base64_encode($contenido)
            .'" style="max-width:100%;max-height:250mm"></body></html>';

        return Pdf::loadHTML($html)->setPaper('letter')->output();
    }

    /**
     * Conceptos del acta: los de la requisición (cantidad y descripción) con la marca, presentación y garantía
     * capturadas por el taller (en el mismo orden).
     *
     * @return array<int, array{cantidad: mixed, descripcion: string, marca: ?string, presentacion: ?string, garantia: ?string}>
     */
    private function conceptosActa(VehiculoMantenimiento $m): array
    {
        $capturados = $m->acta_conceptos ?? [];

        return ($m->requisicion?->tbEgresoRequisicionDetalles ?? collect())->values()
            ->map(fn ($d, $i) => [
                'cantidad' => is_numeric($d->cantidad) && fmod((float) $d->cantidad, 1) == 0 ? (int) $d->cantidad : $d->cantidad,
                'descripcion' => (string) $d->descripcion,
                'marca' => $capturados[$i]['marca'] ?? null,
                'presentacion' => $capturados[$i]['presentacion'] ?? null,
                'garantia' => $capturados[$i]['garantia'] ?? null,
            ])->all();
    }

    /** El área (vehiculos-solicitar) solo consulta los expedientes de los vehículos de su secretaría o dirección. */
    private function autorizarConsulta(Request $request, VehiculoMantenimiento $m): void
    {
        $unidades = VehiculoMantenimiento::unidadesVisibles($request->user());
        abort_unless($unidades === null || in_array($m->id_cat_egreso_unidad_administrativa, $unidades, false), 403, 'Ese expediente es de otra área.');
    }

    private function cargar(VehiculoMantenimiento $m): void
    {
        $m->load(['vehiculo', 'unidadAdministrativa', 'departamento', 'cotizaciones', 'fotos',
            'requisicion.catEgresoRequisicionEstado', 'requisicion.tbEgresoRequisicionDetalles', 'requisicion.ordenCompra.proveedor']);
    }
}
