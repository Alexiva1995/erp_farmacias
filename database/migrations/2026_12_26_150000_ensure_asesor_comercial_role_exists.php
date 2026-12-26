<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Garantiza la existencia del rol Asesor Comercial (id 6) en la tabla roles.
     */
    public function up(): void
    {
        if (!Schema::hasTable('roles')) {
            return;
        }

        $roleId = RoleEnum::ASESOR_COMERCIAL->value;
        $roleName = RoleEnum::ASESOR_COMERCIAL->label();

        $exists = DB::table('roles')->where('id', $roleId)->exists();
        if (!$exists) {
            $payload = [
                'id' => $roleId,
                'name' => $roleName,
                'created_at' => now(),
                'updated_at' => now(),
            ];

            if (Schema::hasColumn('roles', 'menu_permissions')) {
                $payload['menu_permissions'] = null;
            }

            DB::table('roles')->insert($payload);
        }
    }

    /**
     * No elimina el rol en rollback para evitar romper claves foráneas de usuarios existentes.
     */
    public function down(): void
    {
        // Intencionalmente sin operación.
    }
};
