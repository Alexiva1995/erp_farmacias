<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agregar columna logo_path a la tabla central tenants para uso exclusivo en consola SaaS.
     */
    public function up(): void
    {
        if (Schema::hasTable('tenants') && !Schema::hasColumn('tenants', 'logo_path')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->string('logo_path', 500)->nullable()->after('company_name');
            });
        }
    }

    /**
     * Revertir la columna logo_path de la tabla central tenants.
     */
    public function down(): void
    {
        if (Schema::hasTable('tenants') && Schema::hasColumn('tenants', 'logo_path')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->dropColumn('logo_path');
            });
        }
    }
};
