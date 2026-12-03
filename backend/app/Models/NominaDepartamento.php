<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

/** Departamento de CONTPAQi y la secretaría (unidad administrativa) a la que se carga su nómina. */
class NominaDepartamento extends Model
{
    use Auditable;

    protected $table = 'nomina_departamentos';

    protected $fillable = ['clave', 'nombre', 'id_cat_egreso_unidad_administrativa', 'confirmado'];

    protected function casts(): array
    {
        return ['confirmado' => 'boolean'];
    }

    public function unidadAdministrativa()
    {
        return $this->belongsTo(EgresoUnidadAdministrativa::class, 'id_cat_egreso_unidad_administrativa', 'id_cat_egreso_unidad_administrativa');
    }
}
