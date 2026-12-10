<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('products')) {
            return;
        }

        // Eliminar primero los índices que dependen de is_deleted (requerido en SQLite y MySQL)
        if (Schema::hasIndex('products', 'idx_product_deleted')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropIndex('idx_product_deleted');
            });
        }

        if (Schema::hasIndex('products', 'idx_products_stock_deleted_lab')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropIndex('idx_products_stock_deleted_lab');
            });
        }

        if (Schema::hasColumn('products', 'is_deleted')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('is_deleted');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('products')) {
            return;
        }

        if (!Schema::hasColumn('products', 'is_deleted')) {
            Schema::table('products', function (Blueprint $table) {
                $table->boolean('is_deleted')->nullable()->default(false);
            });
        }

        if (Schema::hasColumn('products', 'is_deleted') && !Schema::hasIndex('products', 'idx_product_deleted')) {
            Schema::table('products', function (Blueprint $table) {
                $table->index('is_deleted', 'idx_product_deleted');
            });
        }

        if (
            Schema::hasColumns('products', ['stock', 'is_deleted', 'laboratory_id'])
            && !Schema::hasIndex('products', 'idx_products_stock_deleted_lab')
        ) {
            Schema::table('products', function (Blueprint $table) {
                $table->index(['stock', 'is_deleted', 'laboratory_id'], 'idx_products_stock_deleted_lab');
            });
        }
    }
};
