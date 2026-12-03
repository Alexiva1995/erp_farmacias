<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega lot_number a product_suppliers y campos de auditoría RNK-1 a auto_order_details.
     */
    public function up(): void
    {
        if (Schema::hasTable('product_suppliers') && !Schema::hasColumn('product_suppliers', 'lot_number')) {
            Schema::table('product_suppliers', function (Blueprint $table) {
                $table->string('lot_number', 100)->nullable()->after('expiration');
            });
        }

        if (Schema::hasTable('auto_order_details')) {
            Schema::table('auto_order_details', function (Blueprint $table) {
                if (!Schema::hasColumn('auto_order_details', 'best_supplier_id')) {
                    $table->unsignedBigInteger('best_supplier_id')->nullable()->after('product_suppliers_id');
                }
                if (!Schema::hasColumn('auto_order_details', 'best_unit_cost_usd')) {
                    $table->decimal('best_unit_cost_usd', 12, 4)->nullable()->after('best_supplier_id');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('product_suppliers') && Schema::hasColumn('product_suppliers', 'lot_number')) {
            Schema::table('product_suppliers', function (Blueprint $table) {
                $table->dropColumn('lot_number');
            });
        }

        if (Schema::hasTable('auto_order_details')) {
            Schema::table('auto_order_details', function (Blueprint $table) {
                $cols = array_filter(['best_supplier_id', 'best_unit_cost_usd'], fn ($c) => Schema::hasColumn('auto_order_details', $c));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
