<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

        // Backfill bidireccional compatible con MySQL y SQLite
        if (Schema::hasColumn('products', 'is_deleted') && Schema::hasColumn('products', 'deleted_at')) {
            if (Schema::hasColumn('products', 'is_pending_approval')) {
                DB::statement(
                    'UPDATE products SET deleted_at = COALESCE(updated_at, CURRENT_TIMESTAMP) '
                    . 'WHERE is_deleted = 1 AND deleted_at IS NULL AND (is_pending_approval = 0 OR is_pending_approval IS NULL)'
                );
            } else {
                DB::statement(
                    'UPDATE products SET deleted_at = COALESCE(updated_at, CURRENT_TIMESTAMP) '
                    . 'WHERE is_deleted = 1 AND deleted_at IS NULL'
                );
            }

            DB::statement(
                'UPDATE products SET is_deleted = 1 '
                . 'WHERE deleted_at IS NOT NULL AND (is_deleted = 0 OR is_deleted IS NULL)'
            );
        }

        // Índices equivalentes sobre deleted_at (verificando existencia previa en MySQL y SQLite)
        if (Schema::hasColumn('products', 'deleted_at') && !Schema::hasIndex('products', 'idx_products_deleted_at')) {
            Schema::table('products', function (Blueprint $table) {
                $table->index(['deleted_at'], 'idx_products_deleted_at');
            });
        }

        if (
            Schema::hasColumns('products', ['stock', 'deleted_at', 'laboratory_id'])
            && !Schema::hasIndex('products', 'idx_products_stock_deleted_at_lab')
        ) {
            Schema::table('products', function (Blueprint $table) {
                $table->index(['stock', 'deleted_at', 'laboratory_id'], 'idx_products_stock_deleted_at_lab');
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

        if (Schema::hasIndex('products', 'idx_products_deleted_at')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropIndex('idx_products_deleted_at');
            });
        }

        if (Schema::hasIndex('products', 'idx_products_stock_deleted_at_lab')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropIndex('idx_products_stock_deleted_at_lab');
            });
        }
    }
};
