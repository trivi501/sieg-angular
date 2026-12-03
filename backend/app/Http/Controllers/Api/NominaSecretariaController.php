<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Auditoria;
use App\Models\EgresoFuenteFinanciamiento;
use App\Models\EgresoUnidadAdministrativa;
use App\Models\Nomina;
use App\Models\NominaConceptoPartida;
use App\Models\NominaDepartamento;
use App\Services\NominaContpaqi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CLC de nómina por secretaría (nuevo). Recursos Humanos mantiene el archivo de partidas (qué concepto va en cada
 * partida y con qué fuente) y la equivalencia de departamentos de CONTPAQi a secretarías; luego sube la lista de raya,
 * revisa la vista previa y genera el trámite de nómina, con un renglón por secretaría, fuente, proyecto y partida. Ese
 * trámite sigue el flujo normal de nómina: se envía a Control Presupuestal y al validarlo se genera una CLC por
 * secretaría (GeneradorNomina).
 */
class NominaSecretariaController extends Controller
{
    public function catalogo(): JsonResponse
    {
        $conceptos = NominaConceptoPartida::with('usuario:id,name')->orderBy('partida')->orderBy('fondo_iv')->orderBy('id')->get();
        $ultimo = $conceptos->sortByDesc('updated_at')->first();
        $unidades = EgresoUnidadAdministrativa::where('activo', true)->orderBy('clave')->get(['id_cat_egreso_unidad_administrativa', 'clave', 'nombre'])
            ->unique(fn ($u) => trim((string) $u->clave));

        return response()->json([
            'carga' => $ultimo ? ['archivo' => $ultimo->archivo, 'fecha' => $ultimo->updated_at?->toIso8601String(), 'usuario' => $ultimo->usuario?->name] : null,
            'conceptos' => $conceptos->map(fn (NominaConceptoPartida $c) => collect($c)->only(['id', 'concepto_id', 'concepto', 'partida', 'partida_nombre', 'fuente', 'fondo_iv'])),
            'departamentos' => NominaDepartamento::orderBy('clave')->get()->map(fn (NominaDepartamento $d) => [
                'id' => $d->id, 'clave' => $d->clave, 'nombre' => $d->nombre,
                'id_cat_egreso_unidad_administrativa' => $d->id_cat_egreso_unidad_administrativa, 'confirmado' => $d->confirmado,
            ]),
            'unidades' => $unidades->map(fn ($u) => ['id' => $u->id_cat_egreso_unidad_administrativa, 'clave' => trim((string) $u->clave), 'nombre' => $u->nombre])->values(),
            'fuentes' => $this->fuentes(),
        ]);
    }

    /** Reemplaza el catálogo de conceptos por partida con el archivo "Para Nuevo Programa". */
    public function subirPartidas(Request $request): JsonResponse
    {
        $archivo = $this->archivo($request);
        $leido = NominaContpaqi::leerPartidas($archivo->getRealPath());
        if (! $leido['conceptos']) {
            throw ValidationException::withMessages(['archivo' => 'No se encontraron conceptos: la hoja Percepciones debe traer la partida en la columna A y los conceptos en B (ID) y C (nombre).']);
        }
        $user = $request->user();
        Auditoria::enLote("Archivo de partidas de nómina ({$archivo->getClientOriginalName()})", fn () => DB::transaction(function () use ($leido, $archivo, $user) {
            NominaConceptoPartida::query()->delete();
            foreach ($leido['conceptos'] as $c) {
                NominaConceptoPartida::create([...$c, 'archivo' => mb_substr($archivo->getClientOriginalName(), 0, 255), 'user_id' => $user->id]);
            }
        }));
        $partidas = collect($leido['conceptos'])->pluck('partida')->unique()->count();

        return response()->json([
            'message' => count($leido['conceptos'])." concepto(s) cargados en {$partidas} partida(s).",
            'avisos' => $leido['avisos'],
        ]);
    }

    public function guardarDepartamento(Request $request, NominaDepartamento $departamento): JsonResponse
    {
        $validated = $request->validate(['id_cat_egreso_unidad_administrativa' => 'required|integer|exists:cat_egreso_unidad_administrativa,id_cat_egreso_unidad_administrativa'],
            [], ['id_cat_egreso_unidad_administrativa' => 'secretaría']);
        $departamento->update([...$validated, 'confirmado' => true]);

        return response()->json(['message' => "Departamento {$departamento->clave} guardado."]);
    }

    /** Vista previa: cómo quedan las CLC (una por secretaría) y qué falta acomodar. */
    public function previsualizar(Request $request): JsonResponse
    {
        $archivo = $this->archivo($request);
        [$armado, $errores] = $this->armar($archivo);

        return response()->json([...$armado, 'errores' => $errores, 'fuentes' => $this->fuentes(),
            'total' => round(collect($armado['renglones'])->sum('importe'), 2)]);
    }

    /** Genera el trámite de nómina (en captura) con los renglones por secretaría; Recursos Humanos lo envía a validar. */
    public function generar(Request $request): JsonResponse
    {
        $archivo = $this->archivo($request);
        $validated = $request->validate([
            'periodo' => 'required|string|max:150',
            'fecha_pago' => 'nullable|date',
            'concepto' => 'required|string|max:1000',
        ], [], ['fecha_pago' => 'fecha de pago']);
        [$armado] = $this->armar($archivo);
        if ($armado['sin_partida']) {
            throw ValidationException::withMessages(['archivo' => 'Hay percepciones sin partida en el archivo de partidas: '
                .collect($armado['sin_partida'])->map(fn ($x) => "{$x['concepto']} ({$x['hoja']})")->implode(', ').'. Agrégalas y vuelve a subir el archivo de partidas.']);
        }
        if ($armado['sin_unidad']) {
            throw ValidationException::withMessages(['archivo' => 'Asigna la secretaría de los departamentos: '
                .collect($armado['sin_unidad'])->map(fn ($x) => "{$x['clave']} {$x['nombre']}")->implode(', ').'.']);
        }
        if (! $armado['renglones']) {
            throw ValidationException::withMessages(['archivo' => 'La nómina no tiene importes para la CLC.']);
        }
        if ($negativo = collect($armado['renglones'])->firstWhere('importe', '<=', 0)) {
            throw ValidationException::withMessages(['archivo' => "La partida {$negativo['partida']} de la unidad {$negativo['unidad_clave']} queda en $".number_format($negativo['importe'], 2).': revisa los ajustes de esa secretaría.']);
        }

        $user = $request->user();
        $nomina = Auditoria::enLote("CLC de nómina por secretaría ({$archivo->getClientOriginalName()})", fn () => DB::transaction(function () use ($validated, $armado, $archivo, $user) {
            $año = (int) now('America/Mexico_City')->format('Y');
            $folio = (Nomina::where('tipo', 'nomina')->where('año', $año)->lockForUpdate()->max('folio') ?? 0) + 1;
            $nomina = Nomina::create([
                'tipo' => 'nomina', 'folio' => $folio, 'año' => $año,
                'folio_completo' => sprintf('%s-%d-%04d', Nomina::TIPOS['nomina']['prefijo'], $año, $folio),
                'periodo' => mb_strtoupper(trim($validated['periodo'])),
                'fecha_pago' => $validated['fecha_pago'] ?? null,
                'concepto' => mb_strtoupper(trim($validated['concepto'])),
                'beneficiario' => Nomina::TIPOS['nomina']['beneficiario'],
                'referencia' => mb_substr('CONTPAQI: '.$archivo->getClientOriginalName(), 0, 200),
                'estado' => 'captura', 'user_id' => $user->id,
            ]);
            $nomina->renglones()->createMany(array_map(fn ($r) => collect($r)->only(['id_cat_egreso_unidad_administrativa', 'unidad_clave', 'fuente', 'proyecto', 'partida', 'concepto', 'importe'])->all(), $armado['renglones']));
            $ruta = $archivo->storeAs("nominas/{$nomina->id}", 'contpaqi_'.now()->format('Ymd_His').'.'.$archivo->getClientOriginalExtension(), 'local');
            $nomina->update(['archivo_path' => $ruta, 'archivo_nombre' => $archivo->getClientOriginalName()]);

            return $nomina;
        }));

        $secretarias = count($armado['secretarias']);

        return response()->json([
            'id' => $nomina->id,
            'message' => "Se generó {$nomina->folio_completo} con {$secretarias} secretaría(s) por $".number_format(collect($armado['renglones'])->sum('importe'), 2)
                .'. Revísala y envíala a Control Presupuestal: al validarla se genera una CLC por secretaría.',
        ], 201);
    }

    /** @return array{0: array<string, mixed>, 1: string[]} */
    private function armar(UploadedFile $archivo): array
    {
        if (! NominaConceptoPartida::exists()) {
            throw ValidationException::withMessages(['archivo' => 'Primero sube el archivo de partidas (qué concepto va en cada partida).']);
        }
        $leido = NominaContpaqi::leerNomina($archivo->getRealPath());
        if (! $leido['hojas']) {
            throw ValidationException::withMessages(['archivo' => 'El archivo no parece una lista de raya de CONTPAQi: ninguna hoja tiene el encabezado «Código | Empleado». '.implode(' ', $leido['errores'])]);
        }

        return [NominaContpaqi::armar($leido), $leido['errores']];
    }

    private function archivo(Request $request): UploadedFile
    {
        $request->validate(['archivo' => 'required|file|mimes:xlsx,xls|max:20480'], [], ['archivo' => 'archivo']);

        return $request->file('archivo');
    }

    /** @return array<string, string> clave => nombre de las fuentes que usa la nómina. */
    private function fuentes(): array
    {
        return EgresoFuenteFinanciamiento::whereIn('clave', [NominaContpaqi::FUENTE_GENERAL, NominaContpaqi::FUENTE_FONDO_IV])
            ->pluck('nombre', 'clave')->map(fn ($n) => trim($n))->all();
    }
}
