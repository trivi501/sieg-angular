<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fuente 62A (homologación de sueldo de la Policía Metropolitana) como está en SIEG: la fuente, su proyecto
 * B12001 y la línea 710 · 1598 en $0, para que salga en las modificaciones presupuestales. El dinero entra
 * con una ampliación. Lo que ya exista no se toca.
 */
return new class extends Migration
{
    private const NOMBRE = 'HOMOLOGACION DE SUELDO POLICIA METROPOLITANA';

    public function up(): void
    {
        if (! Schema::hasTable('presupuesto 2024') || ! Schema::hasTable('cat_egreso_fuente_financiamiento') || ! Schema::hasTable('cat_egreso_proyecto')) {
            return;
        }

        $this->catalogo('cat_egreso_fuente_financiamiento', '62A');
        $this->catalogo('cat_egreso_proyecto', 'B12001');

        $linea = ['ejercicio' => 2026, 'CLAVE' => '710', 'CLAVE3' => '62A', 'CLAVE6' => 'B12001', 'PARTIDA' => '1598'];
        // Sin presupuesto cargado (instalación nueva) no hay nada que completar.
        if (! DB::table('presupuesto 2024')->where('ejercicio', 2026)->exists() || DB::table('presupuesto 2024')->where($linea)->exists()) {
            return;
        }

        DB::table('presupuesto 2024')->insert([
            ...$linea,
            'UNIDAD_ADMINISTRATIVA' => DB::table('presupuesto 2024')->where('CLAVE', '710')->value('UNIDAD_ADMINISTRATIVA') ?? 'DIRECCIÓN DE SEGURIDAD PÚBLICA MUNICIPAL',
            'FUENTE_DE_FINANCIAMIENTO' => self::NOMBRE,
            'PROYECTO' => self::NOMBRE,
            'capitulo' => '1000',
            'TIPO_DE_GASTO' => '1',
            'NOMBRE_PARTIDA' => 'BONO MENSUAL',
            'IMPORTE_TOTAL' => 0,
            ...array_fill_keys(['ENERO', 'FEBRERO', 'MARZO', 'ABRIL', 'MAYO', 'JUNIO', 'JULIO', 'AGOSTO', 'SEP', 'OCTUBRE', 'NOV', 'DIC'], 0),
        ]);
    }

    /** Alta en el catálogo si no existe la clave (su llave no es autoincremental). */
    private function catalogo(string $tabla, string $clave): void
    {
        if (! DB::table($tabla)->where('clave', $clave)->exists()) {
            DB::table($tabla)->insert(["id_{$tabla}" => (int) DB::table($tabla)->max("id_{$tabla}") + 1, 'clave' => $clave, 'nombre' => self::NOMBRE, 'activo' => true]);
        }
    }

    /** No se quita: puede tener modificaciones registradas. */
    public function down(): void {}
};
