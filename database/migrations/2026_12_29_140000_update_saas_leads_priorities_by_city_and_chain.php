<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Recalcula la prioridad comercial en saas_leads según ciudad (San Cristóbal) y grupo (chain):
     * - San Cristóbal + con grupo -> alta
     * - San Cristóbal sin grupo -> media
     * - Fuera de San Cristóbal + con grupo -> media
     * - Fuera de San Cristóbal sin grupo -> baja
     */
    public function up(): void
    {
        if (!Schema::hasTable('saas_leads')) {
            return;
        }

        // Fuera de San Cristóbal y sin grupo -> baja
        DB::table('saas_leads')
            ->where(function ($q): void {
                $q->whereNull('city_key')->orWhere('city_key', '!=', 'san-cristobal');
            })
            ->where(function ($q): void {
                $q->whereNull('chain')->orWhere('chain', '');
            })
            ->update(['priority' => 'baja']);

        // San Cristóbal sin grupo -> media
        DB::table('saas_leads')
            ->where('city_key', 'san-cristobal')
            ->where(function ($q): void {
                $q->whereNull('chain')->orWhere('chain', '');
            })
            ->update(['priority' => 'media']);

        // Fuera de San Cristóbal con grupo -> media
        DB::table('saas_leads')
            ->where(function ($q): void {
                $q->whereNull('city_key')->orWhere('city_key', '!=', 'san-cristobal');
            })
            ->whereNotNull('chain')
            ->where('chain', '!=', '')
            ->update(['priority' => 'media']);

        // San Cristóbal con grupo -> alta
        DB::table('saas_leads')
            ->where('city_key', 'san-cristobal')
            ->whereNotNull('chain')
            ->where('chain', '!=', '')
            ->update(['priority' => 'alta']);
    }

    /**
     * Revierte las prioridades a media por defecto.
     */
    public function down(): void
    {
        if (!Schema::hasTable('saas_leads')) {
            return;
        }

        DB::table('saas_leads')->update(['priority' => 'media']);
    }
};
