<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Expediente de reparación del taller (Unidad de Control y Mantenimiento Vehicular). Cada mantenimiento
 * (MV-AÑO-0001) es un expediente: solicitud de reparación (folio UCYMV propio), diagnóstico, cotizaciones,
 * requisición/orden de compra/CLC (ya existentes), bitácora del vehículo y, si pasa de $10,000 con IVA,
 * acta de entrega-recepción. Agrega sus columnas, la tabla de cotizaciones, el tipo de documento para
 * configurar sus firmas y el permiso de solo consulta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehiculo_mantenimientos', function (Blueprint $t) {
            // 1. Solicitud de reparación de unidad motriz
            $t->unsignedInteger('ucymv_folio')->nullable()->after('folio_completo');
            $t->unsignedSmallInteger('ucymv_año')->nullable()->after('ucymv_folio');
            $t->string('subdireccion', 200)->nullable();
            $t->string('resguardante', 200)->nullable();
            $t->string('solicitante', 200)->nullable();
            $t->string('autoriza', 200)->nullable();
            $t->string('enlace_administrativo', 200)->nullable();
            // 2. Diagnóstico
            $t->date('diagnostico_fecha')->nullable();
            $t->text('diagnostico')->nullable();
            $t->text('diagnostico_necesario')->nullable();
            $t->string('diagnostica', 200)->nullable();
            // 7. Bitácora
            $t->string('bitacora_forma_pago', 200)->nullable();
            $t->text('bitacora_observaciones')->nullable();
            // Acta de entrega-recepción (expedientes de más de $10,000)
            $t->dateTime('acta_fecha')->nullable();
            $t->string('acta_recibe', 200)->nullable();
            $t->string('acta_entrega', 200)->nullable();
            $t->json('acta_conceptos')->nullable();
            $t->unique(['ucymv_año', 'ucymv_folio']);
        });

        Schema::create('vehiculo_mantenimiento_cotizaciones', function (Blueprint $t) {
            $t->id();
            $t->foreignId('vehiculo_mantenimiento_id');
            $t->foreign('vehiculo_mantenimiento_id', 'vm_cotizaciones_mantenimiento_fk')->references('id')->on('vehiculo_mantenimientos')->cascadeOnDelete();
            $t->string('proveedor', 250);
            $t->decimal('importe', 14, 2);
            $t->string('archivo_path', 300);
            $t->string('archivo_nombre', 250);
            $t->boolean('elegida')->default(false);
            $t->foreignId('user_id')->nullable();
            $t->foreign('user_id', 'vm_cotizaciones_user_fk')->references('id')->on('users')->nullOnDelete();
            $t->timestamps();
        });

        // Tipo de documento para configurar las firmas del taller (catálogo de Firmantes).
        if (Schema::hasTable('tipos_documento') && ! DB::table('tipos_documento')->where('clave', 'taller_vehicular')->exists()) {
            $id = DB::table('tipos_documento')->insertGetId([
                'clave' => 'taller_vehicular', 'nombre' => 'Expediente de taller vehicular', 'prefijo' => 'UCYMV',
                'activo' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (Schema::hasTable('firmantes')) {
                DB::table('firmantes')->insert([
                    'tipo_documento_id' => $id, 'rol' => 'vobo', 'nombre' => 'ING. JUAN JACOBO ENRIQUEZ MARTÍNEZ',
                    'cargo' => 'ENCARGADO DE LA UNIDAD DE CONTROL Y MANTENIMIENTO VEHICULAR',
                    'vigente_desde' => '2024-09-15', 'activo' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        Permission::findOrCreate('vehiculos-expediente-ver', 'web');
        foreach (['Super Admin', 'Admin', 'Taller vehicular'] as $rol) {
            Role::where('name', $rol)->where('guard_name', 'web')->first()?->givePermissionTo('vehiculos-expediente-ver');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('vehiculo_mantenimiento_cotizaciones');
        Schema::table('vehiculo_mantenimientos', function (Blueprint $t) {
            $t->dropUnique(['ucymv_año', 'ucymv_folio']);
            $t->dropColumn(['ucymv_folio', 'ucymv_año', 'subdireccion', 'resguardante', 'solicitante', 'autoriza',
                'enlace_administrativo', 'diagnostico_fecha', 'diagnostico', 'diagnostico_necesario', 'diagnostica',
                'bitacora_forma_pago', 'bitacora_observaciones', 'acta_fecha', 'acta_recibe', 'acta_entrega', 'acta_conceptos']);
        });
    }
};
