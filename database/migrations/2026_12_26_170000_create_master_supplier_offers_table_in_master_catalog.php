<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla consolidada master_supplier_offers en la conexión master_catalog.
     */
    public function up(): void
    {
        if (!config('database.connections.master_catalog')) {
            return;
        }

        try {
            $schema = Schema::connection('master_catalog');
        } catch (\Throwable) {
            return;
        }

        if ($schema->hasTable('master_supplier_offers')) {
            return;
        }

        $schema->create('master_supplier_offers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('master_product_id')->index();
            $table->unsignedBigInteger('master_supplier_id')->index();
            $table->string('supplier_name', 255);
            $table->string('supplier_rif', 50)->nullable();
            $table->string('catalog_format', 20)->default('primary');
            $table->string('barcode', 100)->nullable()->index();
            $table->decimal('quantity', 14, 2)->default(0);
            $table->decimal('unit_cost_usd', 14, 4)->nullable();
            $table->decimal('unit_cost_usd_with_discount', 14, 4)->nullable();
            $table->dateTime('catalog_date')->index();
            $table->string('source_branch', 100)->nullable();
            $table->timestamps();

            $table->unique(
                ['master_product_id', 'master_supplier_id', 'catalog_format'],
                'mso_prod_sup_fmt_unique'
            );
            $table->index(
                ['master_supplier_id', 'catalog_format', 'catalog_date'],
                'mso_sup_fmt_date_idx'
            );
            $table->index(
                ['master_product_id', 'catalog_date', 'quantity'],
                'mso_prod_date_qty_idx'
            );
        });
    }

    /**
     * Elimina la tabla master_supplier_offers de master_catalog.
     */
    public function down(): void
    {
        if (!config('database.connections.master_catalog')) {
            return;
        }

        try {
            Schema::connection('master_catalog')->dropIfExists('master_supplier_offers');
        } catch (\Throwable) {
        }
    }
};
