<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega umbrales de stock, venta fraccionada y tabla de códigos de barra alternos.
     */
    public function up(): void
    {
        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                if (!Schema::hasColumn('products', 'min_stock')) {
                    $table->decimal('min_stock', 12, 3)->nullable()->default(null);
                }
                if (!Schema::hasColumn('products', 'max_stock')) {
                    $table->decimal('max_stock', 12, 3)->nullable()->default(null);
                }
                if (!Schema::hasColumn('products', 'reorder_point')) {
                    $table->decimal('reorder_point', 12, 3)->nullable()->default(null);
                }
                if (!Schema::hasColumn('products', 'allow_fractional_sale')) {
                    $table->boolean('allow_fractional_sale')->default(false);
                }
                if (!Schema::hasColumn('products', 'fraction_unit_name')) {
                    $table->string('fraction_unit_name', 50)->nullable()->default(null);
                }
                if (!Schema::hasColumn('products', 'fractions_per_box')) {
                    $table->unsignedSmallInteger('fractions_per_box')->nullable()->default(null);
                }
                if (!Schema::hasColumn('products', 'fraction_sale_price')) {
                    $table->decimal('fraction_sale_price', 12, 4)->nullable()->default(null);
                }
            });
        }

        if (!Schema::hasTable('product_barcodes')) {
            Schema::create('product_barcodes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->string('barcode', 100)->unique();
                $table->string('label', 80)->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * Revierte los cambios de forma segura.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_barcodes');

        if (Schema::hasTable('products')) {
            $columns = [
                'min_stock',
                'max_stock',
                'reorder_point',
                'allow_fractional_sale',
                'fraction_unit_name',
                'fractions_per_box',
                'fraction_sale_price',
            ];

            $existing = array_values(array_filter(
                $columns,
                fn (string $col) => Schema::hasColumn('products', $col)
            ));

            if (!empty($existing)) {
                Schema::table('products', function (Blueprint $table) use ($existing) {
                    $table->dropColumn($existing);
                });
            }
        }
    }
};
