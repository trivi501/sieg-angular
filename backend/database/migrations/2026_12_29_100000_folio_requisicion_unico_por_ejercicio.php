<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El folio de la requisición (REQ-0001) no lleva el año y cada ejercicio empieza de nuevo en 1, pero el índice lo
 * exigía único en toda la tabla: en 2027 la primera requisición chocaba con la REQ-0001 de 2026. Ahora es único por año.
 */
return new class extends Migration
{
    private const ANTERIOR = 'IX_tb_egreso_requisicion';

    private const NUEVO = 'tb_egreso_requisicion_anio_folio_unique';

    public function up(): void
    {
        if (! Schema::hasTable('tb_egreso_requisicion')) {
            return;
        }
        // Primero el nuevo: si hubiera folios repetidos en un mismo año, falla sin quitar el anterior.
        if (! Schema::hasIndex('tb_egreso_requisicion', self::NUEVO)) {
            Schema::table('tb_egreso_requisicion', fn (Blueprint $t) => $t->unique(['año', 'folio_completo'], self::NUEVO));
        }
        if (Schema::hasIndex('tb_egreso_requisicion', self::ANTERIOR)) {
            Schema::table('tb_egreso_requisicion', fn (Blueprint $t) => $t->dropUnique(self::ANTERIOR));
        }
    }

    /** Solo se puede regresar mientras no se repita un folio entre años. */
    public function down(): void
    {
        Schema::table('tb_egreso_requisicion', function (Blueprint $t) {
            $t->unique('folio_completo', self::ANTERIOR);
            $t->dropUnique(self::NUEVO);
        });
    }
};
