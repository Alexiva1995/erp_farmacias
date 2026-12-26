<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agregar vínculo de usuario de acceso y reglas de compensación comercial
     * en las tablas centrales saas_sellers y saas_settings.
     *
     * Justificación:
     * - saas_sellers.user_id: vincula el vendedor con su usuario de acceso en contexto Maestro
     *   sin foreign key cruzada (compatible con multi-BD MySQL y SQLite).
     * - saas_sellers.access_enabled: controla el estado de acceso del vendedor a su cartera.
     * - saas_sellers.compensation_rules: override opcional JSON por vendedor sobre los defaults globales.
     * - saas_settings.commercial_compensation_rules: configuración global JSON editable desde el panel Maestro.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_sellers')) {
            Schema::table('saas_sellers', function (Blueprint $table) {
                if (!Schema::hasColumn('saas_sellers', 'user_id')) {
                    $table->unsignedBigInteger('user_id')->nullable()->index();
                }
                if (!Schema::hasColumn('saas_sellers', 'access_enabled')) {
                    $table->boolean('access_enabled')->default(false)->index();
                }
                if (!Schema::hasColumn('saas_sellers', 'compensation_rules')) {
                    $table->json('compensation_rules')->nullable();
                }
            });
        }

        if (Schema::hasTable('saas_settings')) {
            Schema::table('saas_settings', function (Blueprint $table) {
                if (!Schema::hasColumn('saas_settings', 'commercial_compensation_rules')) {
                    $table->json('commercial_compensation_rules')->nullable();
                }
            });
        }
    }

    /**
     * Revertir columnas de acceso y compensación comercial.
     */
    public function down(): void
    {
        if (Schema::hasTable('saas_sellers')) {
            Schema::table('saas_sellers', function (Blueprint $table) {
                if (Schema::hasColumn('saas_sellers', 'user_id')) {
                    $table->dropIndex(['user_id']);
                    $table->dropColumn('user_id');
                }
                if (Schema::hasColumn('saas_sellers', 'access_enabled')) {
                    $table->dropIndex(['access_enabled']);
                    $table->dropColumn('access_enabled');
                }
                if (Schema::hasColumn('saas_sellers', 'compensation_rules')) {
                    $table->dropColumn('compensation_rules');
                }
            });
        }

        if (Schema::hasTable('saas_settings')) {
            Schema::table('saas_settings', function (Blueprint $table) {
                if (Schema::hasColumn('saas_settings', 'commercial_compensation_rules')) {
                    $table->dropColumn('commercial_compensation_rules');
                }
            });
        }
    }
};
