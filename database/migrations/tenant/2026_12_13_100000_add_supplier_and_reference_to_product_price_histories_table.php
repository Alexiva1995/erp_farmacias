<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega proveedor y referencia al historial de precios de productos.
     */
    public function up(): void
    {
        if (!Schema::hasTable('product_price_histories')) {
            return;
        }

        Schema::table('product_price_histories', function (Blueprint $table) {
            if (!Schema::hasColumn('product_price_histories', 'supplier_id')) {
                $table->unsignedBigInteger('supplier_id')->nullable()->after('user_id');
                $table->index('supplier_id', 'idx_pph_supplier_id');
            }

            if (!Schema::hasColumn('product_price_histories', 'reference')) {
                $table->string('reference', 80)->nullable()->after('source');
            }
        });

        if (!Schema::hasIndex('product_price_histories', 'idx_pph_product_source_ref')) {
            Schema::table('product_price_histories', function (Blueprint $table) {
                $table->index(['product_id', 'source', 'reference'], 'idx_pph_product_source_ref');
            });
        }
    }

    /**
     * Revierte las columnas e índices agregados al historial de precios.
     */
    public function down(): void
    {
        if (!Schema::hasTable('product_price_histories')) {
            return;
        }

        if (Schema::hasIndex('product_price_histories', 'idx_pph_product_source_ref')) {
            Schema::table('product_price_histories', function (Blueprint $table) {
                $table->dropIndex('idx_pph_product_source_ref');
            });
        }

        if (Schema::hasIndex('product_price_histories', 'idx_pph_supplier_id')) {
            Schema::table('product_price_histories', function (Blueprint $table) {
                $table->dropIndex('idx_pph_supplier_id');
            });
        }

        Schema::table('product_price_histories', function (Blueprint $table) {
            if (Schema::hasColumn('product_price_histories', 'reference')) {
                $table->dropColumn('reference');
            }

            if (Schema::hasColumn('product_price_histories', 'supplier_id')) {
                $table->dropColumn('supplier_id');
            }
        });
    }
};
