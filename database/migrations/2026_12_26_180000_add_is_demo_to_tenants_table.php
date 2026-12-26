<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agregar columna is_demo a la tabla central tenants para excluir entornos de demostración de cobros y métricas comerciales.
     */
    public function up(): void
    {
        if (Schema::hasTable('tenants') && !Schema::hasColumn('tenants', 'is_demo')) {
            Schema::table('tenants', function (Blueprint $table): void {
                $table->boolean('is_demo')->default(false)->after('is_master')->index();
            });
        }
    }

    /**
     * Revertir la columna is_demo de la tabla central tenants.
     */
    public function down(): void
    {
        if (Schema::hasTable('tenants') && Schema::hasColumn('tenants', 'is_demo')) {
            Schema::table('tenants', function (Blueprint $table): void {
                $table->dropIndex(['is_demo']);
                $table->dropColumn('is_demo');
            });
        }
    }
};
