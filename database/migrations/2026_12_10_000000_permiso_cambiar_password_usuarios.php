<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * "Cambiar contraseña de usuarios" (Consultar usuarios → otras acciones) deja
 * de estar fija para Super Admin y pasa a administrarse en el Gestor de
 * permisos. No se asigna a ningún rol: hasta configurarlo, solo Super Admin
 * (Gate::before le concede todo).
 */
class PermisoCambiarPasswordUsuarios extends Migration
{
    public function up()
    {
        Permission::firstOrCreate(
            ['name' => 'admin.usuarios.cambiar_password', 'guard_name' => 'web'],
            ['desc' => 'Cambiar la contraseña de un usuario']
        );
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down()
    {
        Permission::where('name', 'admin.usuarios.cambiar_password')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
