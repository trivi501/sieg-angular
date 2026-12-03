<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Concepto de la nómina de CONTPAQi con la partida de la CLC y la fuente con que se paga (archivo de partidas). */
class NominaConceptoPartida extends Model
{
    protected $table = 'nomina_conceptos_partida';

    protected $fillable = ['concepto_id', 'concepto', 'clave', 'partida', 'partida_nombre', 'fuente', 'fondo_iv', 'archivo', 'user_id'];

    protected function casts(): array
    {
        return ['fondo_iv' => 'boolean'];
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
