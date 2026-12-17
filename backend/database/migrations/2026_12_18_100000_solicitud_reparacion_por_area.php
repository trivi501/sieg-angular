<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * La solicitud de reparación la hace cada área (secretaría o dirección) para los vehículos que tiene en
 * resguardo; el taller la recibe cuando llega el vehículo. El mantenimiento nace en estado "solicitado"
 * (sin fecha de recepción) y pasa a "en_taller" al recibirlo. Los que ya existían se toman como solicitados
 * el mismo día en que se recibieron.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehiculo_mantenimientos', function (Blueprint $t) {
            $t->date('fecha_solicitud')->nullable()->after('departamento_id');
            $t->foreignId('solicito_user_id')->nullable()->after('user_id');
            $t->foreign('solicito_user_id', 'vm_solicito_user_fk')->references('id')->on('users')->nullOnDelete();
            $t->date('fecha_recepcion')->nullable()->change();
        });
        DB::table('vehiculo_mantenimientos')->whereNull('fecha_solicitud')->update(['fecha_solicitud' => DB::raw('fecha_recepcion')]);

        Permission::findOrCreate('vehiculos-solicitar', 'web');
        foreach (['Super Admin', 'Admin', 'Área solicitante'] as $rol) {
            Role::where('name', $rol)->where('guard_name', 'web')->first()?->givePermissionTo('vehiculos-solicitar');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('vehiculo_mantenimientos', function (Blueprint $t) {
            $t->dropForeign('vm_solicito_user_fk');
            $t->dropColumn(['fecha_solicitud', 'solicito_user_id']);
        });
    }
};
