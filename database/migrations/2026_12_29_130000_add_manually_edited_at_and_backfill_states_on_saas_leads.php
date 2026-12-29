<?php

declare(strict_types=1);

use App\Support\VenezuelaCityStateMap;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega manually_edited_at para proteger leads editados en importaciones
     * y asigna el estado geográfico faltante usando el mapa de ciudades de Venezuela.
     */
    public function up(): void
    {
        if (!Schema::hasTable('saas_leads')) {
            return;
        }

        if (!Schema::hasColumn('saas_leads', 'manually_edited_at')) {
            Schema::table('saas_leads', function (Blueprint $table) {
                $table->dateTime('manually_edited_at')->nullable()->after('last_contact_at')->index();
            });
        }

        // Backfill de state_name para leads ya registrados con ciudad conocida y sin estado
        DB::table('saas_leads')
            ->where(function ($q) {
                $q->whereNull('state_name')->orWhere('state_name', '');
            })
            ->where(function ($q) {
                $q->whereNotNull('city_key')->orWhereNotNull('city');
            })
            ->select(['id', 'city', 'city_key'])
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $state = VenezuelaCityStateMap::resolveState($row->city_key ?: $row->city);
                    if ($state !== null) {
                        DB::table('saas_leads')
                            ->where('id', $row->id)
                            ->update(['state_name' => $state]);
                    }
                }
            });
    }

    /**
     * Revierte la columna manually_edited_at de saas_leads.
     */
    public function down(): void
    {
        if (!Schema::hasTable('saas_leads') || !Schema::hasColumn('saas_leads', 'manually_edited_at')) {
            return;
        }

        Schema::table('saas_leads', function (Blueprint $table) {
            $table->dropColumn('manually_edited_at');
        });
    }
};
