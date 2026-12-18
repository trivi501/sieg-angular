<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Firmante;
use App\Models\Vehiculo;
use App\Models\VehiculoMantenimiento;
use App\Models\VehiculoMantenimientoFoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Solicitud de reparación de unidad motriz que hace cada área (secretaría o dirección) para los vehículos que
 * tiene en resguardo. Nace con sus folios (MV y UCYMV) en estado "solicitado"; el área la corrige o la cancela
 * mientras el taller no la recibe, y después solo consulta en qué va su expediente.
 */
class SolicitudVehiculoController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $unidades = VehiculoMantenimiento::unidadesVisibles($user);
        $filtros = $request->only('buscar', 'estado');

        $solicitudes = VehiculoMantenimiento::query()
            ->with(['vehiculo', 'unidadAdministrativa:id_cat_egreso_unidad_administrativa,clave,nombre', 'solicito:id,name',
                'requisicion:id_tb_egreso_requisicion,folio_completo,total,cancelada_at', 'requisicion.ordenCompra', 'fotos:id,vehiculo_mantenimiento_id'])
            ->when($unidades !== null, fn ($q) => $q->whereIn('id_cat_egreso_unidad_administrativa', $unidades ?: [0]))
            ->when(filled($filtros['estado'] ?? null), fn ($q) => $q->where('estado', $filtros['estado']))
            ->when(filled($filtros['buscar'] ?? null), function ($q) use ($filtros) {
                foreach (preg_split('/\s+/', trim($filtros['buscar'])) as $t) {
                    $like = "%{$t}%";
                    $q->where(fn ($w) => $w->where('folio_completo', 'like', $like)->orWhere('descripcion', 'like', $like)
                        ->orWhereHas('vehiculo', fn ($v) => $v->where('numero_economico', 'like', $like)->orWhere('placas', 'like', $like)
                            ->orWhere('marca', 'like', $like)->orWhere('linea', 'like', $like)));
                }
            })
            ->orderByDesc('id')->paginate(25)
            ->through(fn (VehiculoMantenimiento $m) => [
                'id' => $m->id,
                'folio' => $m->folio_completo,
                'folio_ucymv' => $m->folioUcymv(),
                'vehiculo_id' => $m->vehiculo_id,
                'vehiculo' => $m->textoVehiculo(),
                'secretaria' => $m->unidadAdministrativa ? trim($m->unidadAdministrativa->clave.' '.$m->unidadAdministrativa->nombre) : null,
                'fecha_solicitud' => $m->fecha_solicitud?->toDateString(),
                'fecha_programada' => $m->fecha_programada?->setTimezone('America/Mexico_City')->format('Y-m-d\TH:i'),
                'fecha_programada_texto' => $m->textoProgramada(),
                'no_procede_motivo' => $m->no_procede_motivo,
                'fotos' => $m->fotos->count(),
                'fecha_recepcion' => $m->fecha_recepcion?->toDateString(),
                'fecha_entrega' => $m->fecha_entrega?->toDateString(),
                'kilometraje' => $m->kilometraje,
                'tipo' => $m->tipo,
                'tipo_texto' => VehiculoMantenimiento::TIPOS[$m->tipo] ?? $m->tipo,
                'descripcion' => $m->descripcion,
                'subdireccion' => $m->subdireccion,
                'resguardante' => $m->resguardante,
                'solicitante' => $m->solicitante,
                'autoriza' => $m->autoriza,
                'enlace_administrativo' => $m->enlace_administrativo,
                'estado' => $m->estado,
                'estado_texto' => VehiculoMantenimiento::ESTADOS[$m->estado] ?? $m->estado,
                'costo' => $m->costo()[0],
                'diagnosticado' => filled($m->diagnostico),
            ]);

        // Vehículos que el área puede mandar al taller: activos, suyos y sin otra solicitud abierta.
        $vehiculos = Vehiculo::where('activo', true)->whereNotNull('id_cat_egreso_unidad_administrativa')
            ->when($unidades !== null, fn ($q) => $q->whereIn('id_cat_egreso_unidad_administrativa', $unidades ?: [0]))
            ->whereDoesntHave('mantenimientos', fn ($q) => $q->whereIn('estado', VehiculoMantenimiento::ABIERTOS))
            ->orderBy('numero_economico')->get()
            ->map(fn (Vehiculo $v) => [
                'id' => $v->id,
                'texto' => trim("ECO {$v->numero_economico}".($v->placas ? " · {$v->placas}" : '').' · '.trim("{$v->marca} {$v->linea} {$v->modelo}")),
                'resguardante' => $v->resguardante,
                // Titular que autoriza (se precarga y se puede cambiar).
                'autoriza' => Firmante::titular('taller_vehicular', $v->id_cat_egreso_unidad_administrativa)['nombre'],
            ]);

        return response()->json([
            ...$solicitudes->toArray(),
            'vehiculos' => $vehiculos,
            'tipos' => VehiculoMantenimiento::TIPOS,
            'estados' => VehiculoMantenimiento::ESTADOS,
            'tiposFoto' => VehiculoMantenimientoFoto::TIPOS,
            'solicitante' => $user->name,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'vehiculo_id' => 'required|integer|exists:vehiculos,id',
            ...$this->reglas(),
        ], $this->mensajes());

        $vehiculo = Vehiculo::findOrFail($datos['vehiculo_id']);
        $this->autorizarUnidad($request, $vehiculo->id_cat_egreso_unidad_administrativa, 'vehiculo_id');
        if (! $vehiculo->activo) {
            throw ValidationException::withMessages(['vehiculo_id' => 'Ese vehículo está dado de baja en el padrón.']);
        }

        $m = DB::transaction(function () use ($datos, $vehiculo, $request) {
            Vehiculo::whereKey($vehiculo->id)->lockForUpdate()->first();
            if ($vehiculo->mantenimientos()->whereIn('estado', VehiculoMantenimiento::ABIERTOS)->exists()) {
                throw ValidationException::withMessages(['vehiculo_id' => 'Ese vehículo ya tiene una solicitud abierta o está en el taller.']);
            }

            return VehiculoMantenimiento::create([
                ...$datos,
                ...VehiculoMantenimiento::siguientesFolios((int) substr($datos['fecha_solicitud'], 0, 4)),
                'id_cat_egreso_unidad_administrativa' => $vehiculo->id_cat_egreso_unidad_administrativa,
                'departamento_id' => $vehiculo->departamento_id,
                'solicito_user_id' => $request->user()->id,
                'estado' => 'solicitado',
            ]);
        });

        return response()->json(['message' => "Solicitud {$m->folioUcymv()} enviada al taller ({$m->folio_completo}).", 'id' => $m->id], 201);
    }

    /** El área corrige su solicitud mientras el taller no la recibe. */
    public function update(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        $this->autorizarUnidad($request, $mantenimiento->id_cat_egreso_unidad_administrativa);
        $this->soloSolicitada($mantenimiento);
        $mantenimiento->update($request->validate($this->reglas(), $this->mensajes()));

        return response()->json(['message' => "Solicitud {$mantenimiento->folioUcymv()} actualizada."]);
    }

    /** Fotos opcionales de la unidad (placa visible, daño) que el área sube mientras su solicitud espera respuesta. */
    public function subirFotos(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        $this->autorizarUnidad($request, $mantenimiento->id_cat_egreso_unidad_administrativa);
        abort_unless(in_array($mantenimiento->estado, VehiculoMantenimiento::POR_RECIBIR, true), 422,
            'El vehículo ya llegó al taller (o la solicitud se cerró): las fotos ya las toma el taller.');
        $request->validate([
            'tipo' => 'required|in:'.implode(',', array_keys(VehiculoMantenimientoFoto::TIPOS)),
            'fotos' => 'required|array|min:1|max:10',
            'fotos.*' => VehiculoMantenimientoFoto::REGLA,
        ], ['fotos.required' => 'Elige al menos una foto.', 'fotos.*.image' => 'Las fotos deben ser imágenes (JPG o PNG).', 'fotos.*.max' => 'Cada foto puede pesar hasta 15 MB.']);
        foreach ($request->file('fotos') as $archivo) {
            VehiculoMantenimientoFoto::guardar($mantenimiento, $archivo, $request->input('tipo'), 'solicitud', $request->user()->id);
        }

        return response()->json(['message' => 'Fotos agregadas a la solicitud.'], 201);
    }

    public function cancelar(Request $request, VehiculoMantenimiento $mantenimiento): JsonResponse
    {
        $this->autorizarUnidad($request, $mantenimiento->id_cat_egreso_unidad_administrativa);
        $this->soloSolicitada($mantenimiento);
        $mantenimiento->update(['estado' => 'cancelado']);

        return response()->json(['message' => "Solicitud {$mantenimiento->folioUcymv()} cancelada."]);
    }

    private function reglas(): array
    {
        return [
            'fecha_solicitud' => 'required|date|before_or_equal:today',
            'kilometraje' => 'nullable|integer|min:0|max:9999999',
            'tipo' => 'required|in:'.implode(',', array_keys(VehiculoMantenimiento::TIPOS)),
            'descripcion' => 'required|string|min:5|max:2000',
            'subdireccion' => 'nullable|string|max:200',
            'resguardante' => 'nullable|string|max:200',
            'solicitante' => 'required|string|max:200',
            'autoriza' => 'nullable|string|max:200',
            'enlace_administrativo' => 'nullable|string|max:200',
        ];
    }

    private function mensajes(): array
    {
        return [
            'vehiculo_id.required' => 'Elige el vehículo.',
            'fecha_solicitud.required' => 'Indica la fecha de la solicitud.',
            'fecha_solicitud.before_or_equal' => 'La fecha no puede ser futura.',
            'descripcion.required' => 'Describe el mantenimiento o servicio requerido.',
            'descripcion.min' => 'Describe el mantenimiento o servicio requerido.',
            'solicitante.required' => 'Indica quién solicita.',
        ];
    }

    private function soloSolicitada(VehiculoMantenimiento $m): void
    {
        abort_if($m->estado !== 'solicitado', 422, 'El taller ya aprobó o recibió esta solicitud (o se cerró): ya no se puede modificar.');
    }

    /** El área solo trabaja con los vehículos de su secretaría o dirección. */
    private function autorizarUnidad(Request $request, ?int $unidadId, ?string $campo = null): void
    {
        $unidades = VehiculoMantenimiento::unidadesVisibles($request->user());
        if ($unidades === null || in_array($unidadId, $unidades, false)) {
            return;
        }
        if ($campo) {
            throw ValidationException::withMessages([$campo => 'Ese vehículo no está en resguardo de tu área.']);
        }
        abort(403, 'Esa solicitud es de otra área.');
    }
}
