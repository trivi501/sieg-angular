<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/** Cotización de un proveedor adjunta al expediente de taller; una se marca como la elegida. */
class VehiculoMantenimientoCotizacion extends Model
{
    use Auditable;

    protected $table = 'vehiculo_mantenimiento_cotizaciones';

    protected $fillable = ['vehiculo_mantenimiento_id', 'proveedor', 'importe', 'archivo_path', 'archivo_nombre', 'elegida', 'user_id'];

    protected $hidden = ['archivo_path'];

    protected function casts(): array
    {
        return ['importe' => 'float', 'elegida' => 'boolean'];
    }

    public function mantenimiento()
    {
        return $this->belongsTo(VehiculoMantenimiento::class, 'vehiculo_mantenimiento_id');
    }
}
