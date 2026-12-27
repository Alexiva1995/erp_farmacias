<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agregar columna exclude_from_inventory_count a la tabla central tenants
     * para excluir sucursales del conteo de productos y stock sin afectar product_suppliers.
     */
    public function up(): void
    {
        if (Schema::hasTable('tenants') && !Schema::hasColumn('tenants', 'exclude_from_inventory_count')) {
            Schema::table('tenants', function (Blueprint $table): void {
                $table->boolean('exclude_from_inventory_count')->default(false)->after('is_demo')->index();
            });
        }
    }

    /**
     * Revertir la columna exclude_from_inventory_count de la tabla central tenants.
     */
    public function down(): void
    {
        if (Schema::hasTable('tenants') && Schema::hasColumn('tenants', 'exclude_from_inventory_count')) {
            Schema::table('tenants', function (Blueprint $table): void {
                $table->dropIndex(['exclude_from_inventory_count']);
                $table->dropColumn('exclude_from_inventory_count');
            });
        }
    }
};
