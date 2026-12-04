<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La Unidad de Transparencia (910) no tiene presupuesto de capítulo 1000: su nómina se carga a la Secretaría
 * Particular (120). Mueve a la 120 los departamentos de CONTPAQi que estén asignados a la 910. Solo actualiza datos.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('nomina_departamentos')) {
            return;
        }
        $id = fn (string $clave) => DB::table('cat_egreso_unidad_administrativa')->where('activo', true)
            ->whereRaw('TRIM(clave) = ?', [$clave])->orderByDesc('año')->value('id_cat_egreso_unidad_administrativa');
        [$transparencia, $particular] = [$id('910'), $id('120')];
        if ($transparencia && $particular) {
            DB::table('nomina_departamentos')->where('id_cat_egreso_unidad_administrativa', $transparencia)
                ->update(['id_cat_egreso_unidad_administrativa' => $particular, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Sin vuelta: no se sabe cuáles estaban en la 910.
    }
};
