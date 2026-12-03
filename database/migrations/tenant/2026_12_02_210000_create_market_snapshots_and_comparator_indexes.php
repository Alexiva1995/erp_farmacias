<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('product_market_snapshots')) {
            Schema::create('product_market_snapshots', function (Blueprint $table) {
                $table->id();
                $table->string('barcode', 100)->index();
                $table->string('week_key', 10)->index(); // Ej: 2026-W49
                $table->decimal('min_usd', 12, 4)->default(0);
                $table->decimal('avg_usd', 12, 4)->default(0);
                $table->integer('total_supplier_stock')->default(0);
                $table->unsignedSmallInteger('suppliers_count')->default(0);
                $table->timestamps();

                $table->unique(['barcode', 'week_key'], 'pms_barcode_week_unique');
            });
        }

        if (Schema::hasTable('product_suppliers')) {
            Schema::table('product_suppliers', function (Blueprint $table) {
                $table->index(
                    ['is_active', 'connection_date', 'barcode_match', 'product_id'],
                    'ps_comparator_lookup_idx'
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_market_snapshots');

        if (Schema::hasTable('product_suppliers')) {
            Schema::table('product_suppliers', function (Blueprint $table) {
                $table->dropIndex('ps_comparator_lookup_idx');
            });
        }
    }
};
