<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * CLC de nómina por secretaría (nuevo): Recursos Humanos sube la lista de raya de CONTPAQi y el sistema la acomoda por
 * secretaría, partida y fuente con dos catálogos que se guardan aquí:
 *  - nomina_conceptos_partida: qué concepto de nómina va en cada partida (se carga del Excel "Para Nuevo Programa"),
 *    con la fuente de cada concepto (Fondo IV para Seguridad Pública operativa, Participaciones para el resto).
 *  - nomina_departamentos: a qué unidad administrativa (secretaría) pertenece cada departamento de CONTPAQi.
 * Solo agrega tablas y un permiso.
 */
return new class extends Migration
{
    private const PERMISO = 'nomina-clc-secretaria';

    private const ROLES = ['Super Admin', 'Admin', 'Recursos Humanos'];

    public function up(): void
    {
        if (! Schema::hasTable('nomina_conceptos_partida')) {
            Schema::create('nomina_conceptos_partida', function (Blueprint $table) {
                $table->id();
                $table->string('concepto_id', 20)->nullable(); // ID del concepto en CONTPAQi
                $table->string('concepto', 200);
                $table->string('clave', 200)->unique(); // nombre normalizado, para cruzar con los encabezados de la nómina
                $table->string('partida', 10);
                $table->string('partida_nombre', 200);
                $table->string('fuente', 10);
                $table->boolean('fondo_iv')->default(false);
                $table->string('archivo', 255)->nullable();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('nomina_departamentos')) {
            Schema::create('nomina_departamentos', function (Blueprint $table) {
                $table->id();
                $table->string('clave', 20)->unique(); // número de departamento en CONTPAQi
                $table->string('nombre', 200);
                $table->unsignedInteger('id_cat_egreso_unidad_administrativa')->nullable();
                $table->boolean('confirmado')->default(false); // false: equivalencia sugerida por el sistema
                $table->timestamps();
                $table->index('id_cat_egreso_unidad_administrativa');
            });
        }

        Permission::findOrCreate(self::PERMISO, 'web')->forceFill([
            ...(Schema::hasColumn('permissions', 'nombre_mostrar') ? ['nombre_mostrar' => 'Generar CLC de nómina por secretaría desde la lista de raya de CONTPAQi (Recursos Humanos)'] : []),
            ...(Schema::hasColumn('permissions', 'categoria') ? ['categoria' => 'Nómina'] : []),
        ])->save();
        foreach (self::ROLES as $rol) {
            Role::findOrCreate($rol, 'web')->givePermissionTo(self::PERMISO);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('nomina_departamentos');
        Schema::dropIfExists('nomina_conceptos_partida');
        Permission::where('name', self::PERMISO)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
