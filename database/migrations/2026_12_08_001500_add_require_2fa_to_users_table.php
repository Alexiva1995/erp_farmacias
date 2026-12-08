<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega columna para controlar si el usuario requiere Google Authenticator (2FA) al iniciar sesión.
     */
    public function up(): void
    {
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (!Schema::hasColumn('users', 'require_2fa')) {
                    $table->boolean('require_2fa')->default(true)->after('token_login');
                }
            });
        }
    }

    /**
     * Revierte la columna require_2fa de la tabla users.
     */
    public function down(): void
    {
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (Schema::hasColumn('users', 'require_2fa')) {
                    $table->dropColumn('require_2fa');
                }
            });
        }
    }
};
