<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla de historial de cambios de costos y precios de productos.
     */
    public function up(): void
    {
        if (!Schema::hasTable('product_price_histories')) {
            Schema::create('product_price_histories', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->decimal('old_unit_cost', 12, 4)->nullable();
                $table->decimal('new_unit_cost', 12, 4)->nullable();
                $table->decimal('old_sale_price', 12, 4)->nullable();
                $table->decimal('new_sale_price', 12, 4)->nullable();
                $table->string('source', 50)->default('manual');
                $table->string('notes', 255)->nullable();
                $table->timestamps();

                $table->index(['product_id', 'created_at']);
            });
        }
    }

    /**
     * Revierte la creación de la tabla de historial de precios.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_price_histories');
    }
};
