<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La cotización del taller ahora la elige Recursos Materiales al generar la orden de compra. Antes la primera quedaba
 * elegida sola: se quita esa marca donde el mantenimiento todavía no tiene orden de compra. Solo cambia esa marca.
 */
return new class extends Migration
{
    public function up(): void
    {
        $conOrden = DB::table('ordenes_compra')->select('id_tb_egreso_requisicion');

        DB::table('vehiculo_mantenimiento_cotizaciones')
            ->where('elegida', true)
            ->whereIn('vehiculo_mantenimiento_id', DB::table('vehiculo_mantenimientos')->select('id')
                ->where(fn ($q) => $q->whereNull('id_tb_egreso_requisicion')->orWhereNotIn('id_tb_egreso_requisicion', $conOrden)))
            ->update(['elegida' => false]);
    }

    public function down(): void
    {
        // No se puede saber cuál estaba elegida antes.
    }
};
