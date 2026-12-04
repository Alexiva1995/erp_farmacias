<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Actualizar los precios estándar de los planes SaaS (Básico $30 USD y PRO $50 USD).
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_plans')) {
            DB::table('saas_plans')
                ->where('code', 'basic')
                ->where('price_usd', 29.00)
                ->update(['price_usd' => 30.00, 'updated_at' => now()]);

            DB::table('saas_plans')
                ->where('code', 'pro')
                ->where('price_usd', 49.00)
                ->update(['price_usd' => 50.00, 'updated_at' => now()]);
        }
    }

    /**
     * Revertir los precios a los valores anteriores.
     */
    public function down(): void
    {
        if (Schema::hasTable('saas_plans')) {
            DB::table('saas_plans')
                ->where('code', 'basic')
                ->where('price_usd', 30.00)
                ->update(['price_usd' => 29.00, 'updated_at' => now()]);

            DB::table('saas_plans')
                ->where('code', 'pro')
                ->where('price_usd', 50.00)
                ->update(['price_usd' => 49.00, 'updated_at' => now()]);
        }
    }
};
