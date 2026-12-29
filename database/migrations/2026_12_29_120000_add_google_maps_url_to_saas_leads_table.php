<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega el enlace de ubicación de Google Maps a la tabla central saas_leads.
     */
    public function up(): void
    {
        if (!Schema::hasTable('saas_leads') || Schema::hasColumn('saas_leads', 'google_maps_url')) {
            return;
        }

        Schema::table('saas_leads', function (Blueprint $table) {
            $table->string('google_maps_url', 1000)->nullable()->after('address');
        });
    }

    /**
     * Revierte la columna google_maps_url de saas_leads.
     */
    public function down(): void
    {
        if (!Schema::hasTable('saas_leads') || !Schema::hasColumn('saas_leads', 'google_maps_url')) {
            return;
        }

        Schema::table('saas_leads', function (Blueprint $table) {
            $table->dropColumn('google_maps_url');
        });
    }
};
