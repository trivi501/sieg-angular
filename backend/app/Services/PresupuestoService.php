<?php

namespace App\Services;

use App\Models\EgresoFuenteFinanciamiento;
use App\Models\EgresoObjetoGasto;
use App\Models\EgresoProyecto;
use App\Models\EgresoRequisicion;
use App\Models\EgresoUnidadAdministrativa;
use App\Models\EjercicioFiscal;
use App\Models\ModificacionPresupuestal;
use App\Models\PresupuestoEgreso;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Saldos del presupuesto de egresos por línea (unidad|fuente|proyecto|partida):
 *
 *   vigente      = asignado (IMPORTE_TOTAL importado) ± modificaciones presupuestales autorizadas
 *   en trámite   = requisiciones no rechazadas que aún no tienen suficiencia
 *   comprometido = requisiciones con suficiencia cuya orden de compra aún no tiene factura
 *   devengado    = requisiciones cuya orden de compra ya tiene factura XML y aún no se paga
 *   pagado       = requisiciones cuya orden de compra ya tiene pago registrado
 *   disponible   = vigente - comprometido - devengado - pagado
 *
 * Cada importe está en un solo momento: al cargar la factura pasa de comprometido a devengado y al
 * registrar el pago, de devengado a pagado.
 */
class PresupuestoService
{
    public static function clave(?string $unidad, ?string $fuente, ?string $proyecto, ?string $partida): string
    {
        return implode('|', array_map(fn ($v) => trim((string) $v), [$unidad, $fuente, $proyecto, $partida]));
    }

    /** Partida del capítulo 1000 (servicios personales: sueldos, prestaciones, seguridad social). */
    public static function esCapitulo1000(?string $partida): bool
    {
        return str_starts_with(trim((string) $partida), '1');
    }

    /**
     * Las unidades administrativas no tocan el capítulo 1000 (lo ejerce Recursos Humanos con la nómina): solo
     * Admin y quien tiene presupuesto-capitulo-1000 (Recursos Humanos, Control Presupuestal).
     */
    public static function restringeCapitulo1000($user): bool
    {
        return ! $user->hasRole(['Super Admin', 'Admin']) && ! $user->can('presupuesto-capitulo-1000');
    }

    public const MENSAJE_CAPITULO_1000 = 'Las partidas del capítulo 1000 (servicios personales) solo las ejerce Recursos Humanos con la nómina.';

    /**
     * Claves de unidad administrativa (CLAVE del presupuesto) que el usuario puede ver;
     * null = todas (Admin o quien autoriza modificaciones presupuestales).
     */
    public static function clavesUnidadVisibles($user): ?array
    {
        if ($user->hasRole(['Super Admin', 'Admin']) || $user->can('modificaciones-autorizar')) {
            return null;
        }

        $clave = $user->id_cat_egreso_unidad_administrativa
            ? EgresoUnidadAdministrativa::whereKey($user->id_cat_egreso_unidad_administrativa)->value('clave')
            : null;

        return $clave === null ? [] : [trim((string) $clave)];
    }

    /**
     * @param  array<string>|null  $clavesUnidad  null = todas las unidades
     * @param  int|null  $excluirRequisicion  requisición que no se cuenta (la que se está validando)
     * @param  int|null  $ejercicio  ejercicio fiscal; null = el año en curso
     */
    public function lineas(?array $clavesUnidad = null, ?int $excluirRequisicion = null, ?int $ejercicio = null): Collection
    {
        $ejercicio ??= EjercicioFiscal::actual();
        $presupuesto = PresupuestoEgreso::query()->where('ejercicio', $ejercicio)
            ->when($clavesUnidad !== null, fn ($q) => $q->whereIn('CLAVE', $clavesUnidad === [] ? ['__ninguna__'] : $clavesUnidad))
            ->orderBy('CLAVE')->orderBy('CLAVE3')->orderBy('CLAVE6')->orderBy('PARTIDA')
            ->get(['id_presupuesto', 'CLAVE', 'UNIDAD_ADMINISTRATIVA', 'CLAVE3', 'FUENTE_DE_FINANCIAMIENTO', 'CLAVE6', 'PROYECTO', 'PARTIDA', 'NOMBRE_PARTIDA', 'IMPORTE_TOTAL']);

        $modificado = $this->modificadoPorClave($ejercicio);
        [$comprometido, $enTramite, $devengado, $ejercido, $pagado] = $this->ejercidoPorClave($excluirRequisicion, $ejercicio);

        return $presupuesto->map(function ($p) use ($modificado, $comprometido, $enTramite, $devengado, $ejercido, $pagado) {
            $clave = self::clave($p->CLAVE, $p->CLAVE3, $p->CLAVE6, $p->PARTIDA);
            $asignado = (float) $p->IMPORTE_TOTAL;
            $mod = $modificado[$clave] ?? 0.0;
            $vigente = $asignado + $mod;
            // Momentos acumulativos (CONAC): el comprometido incluye todo lo comprometido (también lo ya
            // devengado, ejercido y pagado), el devengado todo lo devengado (también lo ejercido y pagado), el
            // ejercido todo lo ejercido (también lo pagado) y el pagado lo pagado. El disponible descuenta solo el
            // comprometido acumulado.
            $pag = $pagado[$clave] ?? 0.0;
            $eje = ($ejercido[$clave] ?? 0.0) + $pag;
            $dev = ($devengado[$clave] ?? 0.0) + $eje;
            $comp = ($comprometido[$clave] ?? 0.0) + $dev;

            return [
                'clave' => $clave,
                'unidad_clave' => trim((string) $p->CLAVE),
                'unidad' => trim((string) $p->UNIDAD_ADMINISTRATIVA),
                'fuente' => trim((string) $p->CLAVE3),
                'nombre_fuente' => trim((string) $p->FUENTE_DE_FINANCIAMIENTO),
                'proyecto' => trim((string) $p->CLAVE6),
                'nombre_proyecto' => trim((string) $p->PROYECTO),
                'partida' => trim((string) $p->PARTIDA),
                'nombre_partida' => trim((string) $p->NOMBRE_PARTIDA),
                'asignado' => round($asignado, 2),
                'modificado' => round($mod, 2),
                'vigente' => round($vigente, 2),
                'comprometido' => round($comp, 2),
                'en_tramite' => round($enTramite[$clave] ?? 0.0, 2),
                'devengado' => round($dev, 2),
                'ejercido' => round($eje, 2),
                'pagado' => round($pag, 2),
                'disponible' => round($vigente - $comp, 2),
            ];
        })->values();
    }

    public function linea(string $clave, ?int $excluirRequisicion = null, ?int $ejercicio = null): ?array
    {
        $unidad = explode('|', $clave)[0];

        return $this->lineas([$unidad], $excluirRequisicion, $ejercicio)->firstWhere('clave', $clave);
    }

    /**
     * Línea que todavía no existe en el presupuesto, armada con los catálogos y en $0 (p. ej. una fuente nueva que
     * recibe su primera ampliación). Campos de PresupuestoEgreso, o null si alguna clave no está activa en su catálogo.
     *
     * @return array<string, mixed>|null
     */
    public function lineaDeCatalogos(string $clave): ?array
    {
        $partes = array_map('trim', explode('|', $clave));
        if (count($partes) !== 4) {
            return null;
        }
        $activo = fn (string $modelo, string $c) => $modelo::where('clave', $c)->where('activo', true);
        $unidad = $activo(EgresoUnidadAdministrativa::class, $partes[0])->orderByDesc('año')->first();
        $fuente = $activo(EgresoFuenteFinanciamiento::class, $partes[1])->first();
        $proyecto = $activo(EgresoProyecto::class, $partes[2])->first();
        $partida = $activo(EgresoObjetoGasto::class, $partes[3])->first();
        if (! $unidad || ! $fuente || ! $proyecto || ! $partida) {
            return null;
        }

        return [
            'CLAVE' => $partes[0],
            'UNIDAD_ADMINISTRATIVA' => $unidad->nombre,
            'CLAVE3' => $partes[1],
            'FUENTE_DE_FINANCIAMIENTO' => $fuente->nombre,
            'CLAVE6' => $partes[2],
            'PROYECTO' => $proyecto->nombre,
            'PARTIDA' => $partes[3],
            'NOMBRE_PARTIDA' => $partida->nombre,
            'capitulo' => EgresoObjetoGasto::niveles($partida->clave)['capitulo'],
            'TIPO_DE_GASTO' => (string) $partida->tipo_gasto,
            'IMPORTE_TOTAL' => 0,
            ...array_fill_keys(array_keys(DistribucionMensual::MESES), 0),
        ];
    }

    /**
     * Compara lo cotizado en la requisición contra el disponible de cada línea de presupuesto.
     *
     * @return array{suficiente: bool, total: float, partidas: array<int, array<string, mixed>>}
     */
    public function validarRequisicion(EgresoRequisicion $requisicion): array
    {
        $requisicion->loadMissing('tbEgresoRequisicionDetalles', 'catEgresoUnidadAdministrativa');
        $unidadClave = (string) $requisicion->catEgresoUnidadAdministrativa?->clave;

        $requerido = [];
        foreach ($requisicion->tbEgresoRequisicionDetalles as $d) {
            $clave = self::clave($unidadClave, $d->fuente, $d->proyecto, $d->partida);
            $requerido[$clave] = ($requerido[$clave] ?? 0) + (float) ($d->total ?? $d->sub_total ?? 0);
        }

        return $this->suficiencia($unidadClave, $requerido, $requisicion->id_tb_egreso_requisicion, $requisicion->suficiencia === true, (int) $requisicion->año ?: null);
    }

    /**
     * Suficiencia de unos montos contra el disponible de la secretaría, sin requisición todavía (p. ej. un trámite de
     * servicios antes de generarla). $requerido: [clave de línea => monto].
     *
     * @param  array<string, float>  $requerido
     */
    public function suficiencia(string $unidadClave, array $requerido, ?int $excluirRequisicion = null, bool $yaComprometido = false, ?int $ejercicio = null): array
    {
        $lineas = $this->lineas([$unidadClave], $excluirRequisicion, $ejercicio)->keyBy('clave');

        $partidas = [];
        $suficiente = $requerido !== [];
        foreach ($requerido as $clave => $monto) {
            $linea = $lineas[$clave] ?? null;
            [, $fuente, $proyecto, $partida] = explode('|', $clave);
            $ok = $linea !== null && round($monto, 2) <= $linea['disponible'];
            $suficiente = $suficiente && $ok;
            // Ya con suficiencia, su propio importe se muestra comprometido y descontado del disponible.
            $propio = $yaComprometido ? $monto : 0.0;

            $partidas[] = [
                'clave' => $clave,
                'fuente' => $fuente,
                'proyecto' => $proyecto,
                'partida' => $partida,
                'nombre_partida' => $linea['nombre_partida'] ?? null,
                'existe' => $linea !== null,
                'requerido' => round($monto, 2),
                'vigente' => $linea['vigente'] ?? 0,
                // Comprometido acumulado de la línea (ya incluye lo devengado y lo pagado).
                'comprometido' => round(($linea['comprometido'] ?? 0) + $propio, 2),
                'disponible' => round(($linea['disponible'] ?? 0) - $propio, 2),
                'faltante' => $ok ? 0 : round($monto - ($linea['disponible'] ?? 0), 2),
                'suficiente' => $ok,
            ];
        }

        return [
            'suficiente' => $suficiente,
            'total' => round(array_sum($requerido), 2),
            'partidas' => $partidas,
        ];
    }

    /** Suma neta de modificaciones autorizadas por línea (destino suma, origen resta). */
    private function modificadoPorClave(int $ejercicio): array
    {
        $neto = [];
        foreach (ModificacionPresupuestal::where('estado', 'autorizada')->where('año', $ejercicio)->get() as $m) {
            if ($origen = $m->claveLinea('origen')) {
                $neto[$origen] = ($neto[$origen] ?? 0) - $m->importe;
            }
            if ($destino = $m->claveLinea('destino')) {
                $neto[$destino] = ($neto[$destino] ?? 0) + $m->importe;
            }
        }

        return $neto;
    }

    /**
     * Momentos del gasto por clave de línea, con los importes de los conceptos de cada requisición:
     * en trámite (sin suficiencia), comprometido (con suficiencia, sin factura), devengado (su orden de compra
     * ya tiene factura: su XML o las facturas del trámite de servicios, fondo, combustible o contrato del que
     * salió), ejercido (con CLC emitida y vigente, sin pago) y pagado (con pago registrado).
     *
     * @return array{0: array<string, float>, 1: array<string, float>, 2: array<string, float>, 3: array<string, float>, 4: array<string, float>}
     */
    private function ejercidoPorClave(?int $excluirRequisicion, int $ejercicio): array
    {
        $conPago = Schema::hasColumn('ordenes_compra', 'pago_fecha');
        // Una orden de compra cancelada ya no devenga y una CLC cancelada ya no cuenta como ejercida ni pagada:
        // el importe regresa al momento anterior hasta que se cancela la requisición.
        [$ocVigente, $clcVigente] = Schema::hasColumn('ordenes_compra', 'cancelada_at')
            ? [' AND oc.cancelada_at IS NULL', ' AND oc.clc_cancelada_at IS NULL'] : ['', ''];
        $conFactura = '(oc.xml_uuid IS NOT NULL OR oc.xml_cargado_at IS NOT NULL OR oc.tramite_servicio_id IS NOT NULL)';

        $filas = DB::table('tb_egreso_requisicion_detalle as d')
            ->join('tb_egreso_requisicion as r', 'r.id_tb_egreso_requisicion', '=', 'd.id_tb_egreso_requisicion')
            ->join('cat_egreso_unidad_administrativa as u', 'u.id_cat_egreso_unidad_administrativa', '=', 'r.id_cat_egreso_unidad_administrativa')
            ->leftJoin('ordenes_compra as oc', 'oc.id_tb_egreso_requisicion', '=', 'r.id_tb_egreso_requisicion')
            ->where('r.año', $ejercicio)
            ->whereNotIn('r.id_cat_egreso_requisicion_estado', [4, EgresoRequisicion::CANCELADA]) // rechazada o cancelada no compromete presupuesto
            ->when($excluirRequisicion, fn ($q) => $q->where('r.id_tb_egreso_requisicion', '!=', $excluirRequisicion))
            ->selectRaw('u.clave, d.fuente, d.proyecto, d.partida, r.suficiencia,
                CASE WHEN '.$conFactura.$ocVigente.' THEN 1 ELSE 0 END as devengado,
                CASE WHEN oc.clc_folio_completo IS NOT NULL'.$ocVigente.$clcVigente.' THEN 1 ELSE 0 END as ejercido,
                '.($conPago ? 'CASE WHEN oc.pago_fecha IS NOT NULL'.$ocVigente.$clcVigente.' THEN 1 ELSE 0 END' : '0').' as pagado,
                SUM(COALESCE(d.total, d.sub_total, 0)) as monto')
            ->groupBy('u.clave', 'd.fuente', 'd.proyecto', 'd.partida', 'r.suficiencia', 'devengado', 'ejercido', 'pagado')
            ->get();

        $comprometido = $enTramite = $devengado = $ejercido = $pagado = [];
        foreach ($filas as $f) {
            $clave = self::clave($f->clave, $f->fuente, $f->proyecto, $f->partida);
            $monto = (float) $f->monto;

            if ((int) $f->pagado === 1) {
                $pagado[$clave] = ($pagado[$clave] ?? 0) + $monto;
            } elseif ((int) $f->ejercido === 1) {
                $ejercido[$clave] = ($ejercido[$clave] ?? 0) + $monto;
            } elseif ((int) $f->devengado === 1) {
                $devengado[$clave] = ($devengado[$clave] ?? 0) + $monto;
            } elseif ((int) $f->suficiencia === 1) {
                $comprometido[$clave] = ($comprometido[$clave] ?? 0) + $monto;
            } else {
                $enTramite[$clave] = ($enTramite[$clave] ?? 0) + $monto;
            }
        }

        return [$comprometido, $enTramite, $devengado, $ejercido, $pagado];
    }
}
