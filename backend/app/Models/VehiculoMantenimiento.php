<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Notifications\TallerAvisoNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Throwable;

/** Recepción de un vehículo en el taller (folio MV-AÑO-0001) y su requisición. */
class VehiculoMantenimiento extends Model
{
    use Auditable;

    /** Revisión: apretón de tuercas, relleno de fluidos…; si surge una falla se registra el hallazgo y sigue como reparación. */
    public const TIPOS = ['preventivo' => 'Preventivo', 'correctivo' => 'Correctivo', 'revision' => 'Revisión'];

    /**
     * solicitado: el área lo pidió; aprobado: el taller lo aceptó y agendó cuándo llevar el vehículo (ya se puede cotizar,
     * hacer requisición y orden de compra); no_procede: el taller la revocó con un motivo; cancelado: el área la canceló.
     */
    public const ESTADOS = ['solicitado' => 'Solicitado', 'aprobado' => 'Aprobado', 'en_taller' => 'En taller', 'entregado' => 'Entregado',
        'cancelado' => 'Cancelado', 'no_procede' => 'No procede'];

    /** Resultado de una revisión. */
    public const RESULTADOS_REVISION = ['sin_hallazgos' => 'Sin hallazgos', 'con_hallazgo' => 'Con hallazgo'];

    /** Estados en que el vehículo está comprometido: no se puede pedir ni recibir otra vez. */
    public const ABIERTOS = ['solicitado', 'aprobado', 'en_taller'];

    /** Antes de que llegue el vehículo: el taller la aprueba o la revoca (no procede). */
    public const POR_RECIBIR = ['solicitado', 'aprobado'];

    /** Con la solicitud aprobada (o el vehículo en el taller) ya se cotiza y se hacen requisición y orden de compra. */
    public const EN_TRAMITE = ['aprobado', 'en_taller'];

    /** Únicas partidas permitidas en la requisición de un mantenimiento vehicular. */
    public const PARTIDAS = ['2961', '2981', '3551', '3571', '2614'];

    /**
     * El taller (vehiculos-mantenimiento) hace en las requisiciones de mantenimiento lo que en las demás hace
     * Recursos Materiales: enviarla, recibirla, cotizarla, generar la orden de compra y cargar la factura.
     * La aprobación (Admin), la suficiencia (Control Presupuestal) y la CLC (el área de resguardo) no cambian.
     */
    public static function delTaller(?User $user, int|string|null $idRequisicion): bool
    {
        return $user !== null && $idRequisicion !== null && $user->can('vehiculos-mantenimiento')
            && static::where('id_tb_egreso_requisicion', $idRequisicion)->exists();
    }

    protected $table = 'vehiculo_mantenimientos';

    protected $fillable = [
        'vehiculo_id', 'folio', 'año', 'folio_completo', 'id_cat_egreso_unidad_administrativa', 'departamento_id',
        'fecha_solicitud', 'solicito_user_id', 'fecha_recepcion', 'kilometraje', 'tipo', 'descripcion', 'entrega', 'user_id', 'estado',
        'fecha_entrega', 'recibe_entrega', 'observaciones_entrega', 'id_tb_egreso_requisicion',
        // Expediente de taller
        'ucymv_folio', 'ucymv_año', 'subdireccion', 'resguardante', 'solicitante', 'autoriza', 'enlace_administrativo',
        'diagnostico_fecha', 'diagnostico', 'diagnostico_necesario', 'diagnostica', 'bitacora_forma_pago', 'bitacora_observaciones',
        'acta_fecha', 'acta_recibe', 'acta_entrega', 'acta_conceptos',
        // Aprobación, revocación y revisión
        'fecha_programada', 'aprobado_at', 'aprobo_user_id', 'no_procede_motivo', 'no_procede_at', 'no_procede_user_id',
        'revision_resultado', 'hallazgo', 'hallazgo_at',
    ];

    /** Desde este importe (con IVA) el expediente lleva acta de entrega-recepción (hoja de adquisiciones). */
    public const MONTO_ACTA = 10000;

    protected function casts(): array
    {
        return ['fecha_solicitud' => 'date:Y-m-d', 'fecha_recepcion' => 'date:Y-m-d', 'fecha_entrega' => 'date:Y-m-d', 'kilometraje' => 'integer',
            'diagnostico_fecha' => 'date:Y-m-d', 'acta_fecha' => 'datetime', 'acta_conceptos' => 'array',
            'fecha_programada' => 'datetime', 'aprobado_at' => 'datetime', 'no_procede_at' => 'datetime', 'hallazgo_at' => 'datetime'];
    }

    public function vehiculo()
    {
        return $this->belongsTo(Vehiculo::class);
    }

    public function unidadAdministrativa()
    {
        return $this->belongsTo(EgresoUnidadAdministrativa::class, 'id_cat_egreso_unidad_administrativa', 'id_cat_egreso_unidad_administrativa');
    }

    public function departamento()
    {
        return $this->belongsTo(Departamento::class);
    }

    public function requisicion()
    {
        return $this->belongsTo(EgresoRequisicion::class, 'id_tb_egreso_requisicion', 'id_tb_egreso_requisicion');
    }

    public function cotizaciones()
    {
        return $this->hasMany(VehiculoMantenimientoCotizacion::class)->orderBy('id');
    }

    public function fotos()
    {
        return $this->hasMany(VehiculoMantenimientoFoto::class)->orderBy('id');
    }

    /** Día y hora agendados para llevar el vehículo, en hora local: "lunes 21/12/2026 09:00". */
    public function textoProgramada(): ?string
    {
        return $this->fecha_programada?->setTimezone('America/Mexico_City')->locale('es')->isoFormat('dddd DD/MM/YYYY HH:mm');
    }

    /**
     * A quién se avisa en el área: quien hizo la solicitud; si la capturó el taller (urgencia), los usuarios de esa
     * secretaría o dirección que solicitan reparaciones.
     *
     * @return Collection<int, User>
     */
    public function destinatariosArea()
    {
        if ($this->solicito) {
            return collect([$this->solicito]);
        }

        return User::permission('vehiculos-solicitar')
            ->whereIn('id_cat_egreso_unidad_administrativa', EgresoUnidadAdministrativa::idsMismaClave($this->id_cat_egreso_unidad_administrativa) ?: [0])
            ->get();
    }

    /** Aviso en el sistema (y por correo) al área. Que falle el correo no detiene el trámite. */
    public function avisarArea(string $asunto, array $lineas = []): int
    {
        $destinatarios = $this->destinatariosArea();
        try {
            Notification::send($destinatarios, new TallerAvisoNotification($this, $asunto, $lineas));
        } catch (Throwable $e) {
            report($e);
        }

        return $destinatarios->count();
    }

    /** Folio de la solicitud de reparación: 0001/2026-UCYMV (consecutivo propio por año). */
    public function folioUcymv(): ?string
    {
        return $this->ucymv_folio ? sprintf('%04d/%d-UCYMV', $this->ucymv_folio, $this->ucymv_año) : null;
    }

    /** Lleva acta de entrega-recepción: el costo (OC; sin OC, total de la requisición) pasa de $10,000 con IVA. */
    public function requiereActa(): bool
    {
        return $this->costo()[0] > self::MONTO_ACTA;
    }

    public function solicito()
    {
        return $this->belongsTo(User::class, 'solicito_user_id');
    }

    /**
     * Folios al nacer el expediente: MV-AÑO-0001 (expediente) y 0001/AÑO-UCYMV (solicitud), consecutivos por año.
     * Llamar dentro de una transacción.
     */
    public static function siguientesFolios(int $año): array
    {
        $mv = (static::where('año', $año)->lockForUpdate()->max('folio') ?? 0) + 1;
        $ucymv = (static::where('ucymv_año', $año)->lockForUpdate()->max('ucymv_folio') ?? 0) + 1;

        return ['folio' => $mv, 'año' => $año, 'folio_completo' => sprintf('MV-%d-%04d', $año, $mv), 'ucymv_folio' => $ucymv, 'ucymv_año' => $año];
    }

    /**
     * Ids de las unidades administrativas cuyos vehículos ve el usuario (las de su misma clave); null = todas
     * (Admin, Super Admin, el taller y quien consulta expedientes).
     */
    public static function unidadesVisibles(User $user): ?array
    {
        if ($user->hasRole(['Super Admin', 'Admin']) || $user->canAny(['vehiculos-mantenimiento', 'vehiculos-expediente-ver'])) {
            return null;
        }

        return EgresoUnidadAdministrativa::idsMismaClave($user->id_cat_egreso_unidad_administrativa);
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Costo del mantenimiento y de dónde sale: el importe de su orden de compra (pagado o comprometido); si aún no
     * hay orden, el total de la requisición (estimado); cero si no tiene requisición o se canceló. Requiere
     * requisicion.ordenCompra cargado.
     *
     * @return array{0: float, 1: string, 2: ?OrdenCompra}
     */
    public function costo(): array
    {
        $req = $this->requisicion;
        // Una orden cancelada no cuenta: si la requisición sigue viva, vale su total (estimado).
        $orden = $req?->ordenCompra && ! $req->ordenCompra->cancelada_at ? $req->ordenCompra : null;
        [$costo, $situacion] = match (true) {
            $req === null => [0.0, 'sin_requisicion'],
            $req->cancelada_at !== null => [0.0, 'cancelado'],
            $orden && $orden->pago_registrado_at => [(float) $orden->importe, 'pagado'],
            $orden !== null => [(float) $orden->importe, 'comprometido'],
            default => [(float) $req->total, 'estimado'],
        };

        return [round($costo, 2), $situacion, $orden];
    }

    /** Texto corto del vehículo para el concepto de la requisición y las listas. */
    public function textoVehiculo(): string
    {
        $v = $this->vehiculo;

        return trim('ECO '.$v?->numero_economico.($v?->placas ? " · PLACAS {$v->placas}" : '').' · '.trim(($v?->marca ?? '').' '.($v?->linea ?? '').' '.($v?->modelo ?? '')));
    }
}
