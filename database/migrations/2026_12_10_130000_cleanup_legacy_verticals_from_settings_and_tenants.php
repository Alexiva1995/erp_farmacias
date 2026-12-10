<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reasignar verticales obsoletas (drogueria -> pharmacy, fast_food -> restaurant)
     * y depurar el ENUM de business_type en MySQL.
     */
    public function up(): void
    {
        if (Schema::hasTable('general_settings') && Schema::hasColumn('general_settings', 'business_type')) {
            DB::table('general_settings')
                ->where('business_type', 'drogueria')
                ->update(['business_type' => 'pharmacy']);

            DB::table('general_settings')
                ->where('business_type', 'fast_food')
                ->update(['business_type' => 'restaurant']);

            if (DB::getDriverName() === 'mysql') {
                DB::statement("ALTER TABLE general_settings MODIFY COLUMN business_type ENUM('pharmacy', 'restaurant', 'sports_rental', 'minimarket', 'saas_admin') NOT NULL DEFAULT 'pharmacy'");
            }
        }

        if (Schema::hasTable('tenants') && Schema::hasColumn('tenants', 'vertical')) {
            DB::table('tenants')
                ->where('vertical', 'fast_food')
                ->update(['vertical' => 'restaurant']);

            DB::table('tenants')
                ->where('vertical', 'drogueria')
                ->update(['vertical' => 'pharmacy']);
        }
    }

    /**
     * Restaurar el valor drogueria en el ENUM de general_settings.business_type en MySQL.
     */
    public function down(): void
    {
        if (
            DB::getDriverName() === 'mysql'
            && Schema::hasTable('general_settings')
            && Schema::hasColumn('general_settings', 'business_type')
        ) {
            DB::statement("ALTER TABLE general_settings MODIFY COLUMN business_type ENUM('pharmacy', 'restaurant', 'sports_rental', 'minimarket', 'drogueria', 'saas_admin') NOT NULL DEFAULT 'pharmacy'");
        }
    }
};
