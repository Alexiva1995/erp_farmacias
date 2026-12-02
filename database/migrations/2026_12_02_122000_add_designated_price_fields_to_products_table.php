<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega campos de precio designado fijo (USD y COP) a la tabla de productos.
     */
    public function up(): void
    {
        if (Schema::hasTable('products')) {
            $missingDesignatedUsd = !Schema::hasColumn('products', 'designated_price');
            $missingDesignatedCop = !Schema::hasColumn('products', 'designated_price_cop');

            if ($missingDesignatedUsd || $missingDesignatedCop) {
                Schema::table('products', function (Blueprint $table) use ($missingDesignatedUsd, $missingDesignatedCop) {
                    if ($missingDesignatedUsd) {
                        $table->decimal('designated_price', 15, 4)->nullable()->after('sale_price');
                    }
                    if ($missingDesignatedCop) {
                        $afterCol = $missingDesignatedUsd ? 'designated_price' : 'sale_price';
                        $table->decimal('designated_price_cop', 14, 2)->nullable()->after($afterCol);
                    }
                });
            }
        }
    }

    /**
     * Revierte los campos de precio designado en la tabla de productos.
     */
    public function down(): void
    {
        if (Schema::hasTable('products')) {
            $columnsToDrop = [];
            if (Schema::hasColumn('products', 'designated_price_cop')) {
                $columnsToDrop[] = 'designated_price_cop';
            }
            if (Schema::hasColumn('products', 'designated_price')) {
                $columnsToDrop[] = 'designated_price';
            }

            if (!empty($columnsToDrop)) {
                Schema::table('products', function (Blueprint $table) use ($columnsToDrop) {
                    $table->dropColumn($columnsToDrop);
                });
            }
        }
    }
};
