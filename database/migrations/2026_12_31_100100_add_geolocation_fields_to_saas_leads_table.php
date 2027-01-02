<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega campos de geolocalización a saas_leads (address y google_maps_url ya existen).
     */
    public function up(): void
    {
        Schema::table('saas_leads', function (Blueprint $table): void {
            if (!Schema::hasColumn('saas_leads', 'google_place_id')) {
                $table->string('google_place_id', 191)->nullable()->index()->after('google_maps_url');
            }

            if (!Schema::hasColumn('saas_leads', 'latitude')) {
                $table->decimal('latitude', 10, 7)->nullable()->after('google_place_id');
            }

            if (!Schema::hasColumn('saas_leads', 'longitude')) {
                $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            }

            $table->index(['latitude', 'longitude'], 'saas_leads_lat_lng_index');
        });
    }

    /**
     * Revierte las columnas de geolocalización agregadas a saas_leads.
     */
    public function down(): void
    {
        Schema::table('saas_leads', function (Blueprint $table): void {
            $table->dropIndex('saas_leads_lat_lng_index');

            $columnsToDrop = [];
            foreach (['google_place_id', 'latitude', 'longitude'] as $column) {
                if (Schema::hasColumn('saas_leads', $column)) {
                    $columnsToDrop[] = $column;
                }
            }

            if ($columnsToDrop !== []) {
                $table->dropColumn($columnsToDrop);
            }
        });
    }
};
