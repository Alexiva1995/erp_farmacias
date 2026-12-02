<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Permitir devoluciones de ítems sin product_id (platos, canchas/servicios) asociándolos al detalle de orden.
     */
    public function up(): void
    {
        Schema::table('returns', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->nullable()->change();

            if (!Schema::hasColumn('returns', 'order_detail_id')) {
                $table->unsignedBigInteger('order_detail_id')->nullable()->after('order_id')->index();
            }
            if (!Schema::hasColumn('returns', 'dish_id')) {
                $table->unsignedBigInteger('dish_id')->nullable()->after('product_id')->index();
            }
            if (!Schema::hasColumn('returns', 'court_id')) {
                $table->unsignedBigInteger('court_id')->nullable()->after('dish_id')->index();
            }
        });
    }

    /**
     * Revertir columnas agregadas.
     */
    public function down(): void
    {
        Schema::table('returns', function (Blueprint $table) {
            foreach (['order_detail_id', 'dish_id', 'court_id'] as $col) {
                if (Schema::hasColumn('returns', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
