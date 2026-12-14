<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Permite valores nulos en expiration_date de product_lots para productos no perecederos.
     */
    public function up(): void
    {
        if (!Schema::hasTable('product_lots') || !Schema::hasColumn('product_lots', 'expiration_date')) {
            return;
        }

        Schema::table('product_lots', function (Blueprint $table) {
            $table->date('expiration_date')->nullable()->change();
        });
    }

    /**
     * Normaliza fechas nulas antes de revertir expiration_date a no nulo.
     */
    public function down(): void
    {
        if (!Schema::hasTable('product_lots') || !Schema::hasColumn('product_lots', 'expiration_date')) {
            return;
        }

        DB::table('product_lots')
            ->whereNull('expiration_date')
            ->update(['expiration_date' => now()->addYear()->toDateString()]);

        Schema::table('product_lots', function (Blueprint $table) {
            $table->date('expiration_date')->nullable(false)->change();
        });
    }
};
