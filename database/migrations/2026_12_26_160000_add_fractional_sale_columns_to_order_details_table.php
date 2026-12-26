<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega columnas para trazabilidad analítica de venta fraccionada en order_details.
     */
    public function up(): void
    {
        if (Schema::hasTable('order_details')) {
            Schema::table('order_details', function (Blueprint $table) {
                if (!Schema::hasColumn('order_details', 'is_fractional')) {
                    $table->boolean('is_fractional')->default(false);
                }
                if (!Schema::hasColumn('order_details', 'fractions_sold')) {
                    $table->unsignedInteger('fractions_sold')->nullable()->default(null);
                }
                if (!Schema::hasColumn('order_details', 'box_equivalent_qty')) {
                    $table->decimal('box_equivalent_qty', 12, 4)->nullable()->default(null);
                }
            });
        }
    }

    /**
     * Revierte las columnas de venta fraccionada en order_details de forma segura.
     */
    public function down(): void
    {
        if (Schema::hasTable('order_details')) {
            $columns = [
                'is_fractional',
                'fractions_sold',
                'box_equivalent_qty',
            ];

            $existing = array_values(array_filter(
                $columns,
                fn (string $column): bool => Schema::hasColumn('order_details', $column)
            ));

            if (!empty($existing)) {
                Schema::table('order_details', function (Blueprint $table) use ($existing) {
                    $table->dropColumn($existing);
                });
            }
        }
    }
};
