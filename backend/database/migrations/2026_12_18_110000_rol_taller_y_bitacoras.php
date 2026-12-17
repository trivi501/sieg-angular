<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Rol "Taller y bitácoras": solo el taller vehicular (recibir vehículos, expediente completo con su bitácora,
 * requisición de la reparación) y las bitácoras de combustible (verlas y llenarlas). Solo agrega: no quita permisos
 * ni toca usuarios.
 */
return new class extends Migration
{
    public const PERMISOS = [
        'vehiculos-mantenimiento', 'vehiculos-expediente-ver', 'catalogos-vehiculos-index',
        'requisiciones-index', 'requisiciones-create',
        'combustible-index', 'combustible-create',
    ];

    public function up(): void
    {
        Role::findOrCreate('Taller y bitácoras', 'web')
            ->givePermissionTo(array_map(fn ($p) => Permission::findOrCreate($p, 'web'), self::PERMISOS));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Solo se borra si nadie lo tiene asignado.
        $rol = Role::where('name', 'Taller y bitácoras')->where('guard_name', 'web')->first();
        if ($rol && $rol->users()->doesntExist()) {
            $rol->delete();
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
