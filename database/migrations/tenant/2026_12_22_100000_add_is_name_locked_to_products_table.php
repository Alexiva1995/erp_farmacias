<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agregar bandera de bloqueo para impedir modificaciones automáticas en el producto.
     */
    public function up(): void
    {
        if (!Schema::hasTable('products') || Schema::hasColumn('products', 'is_name_locked')) {
            return;
        }

        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_name_locked')->default(false)->index();
        });
    }

    /**
     * Revertir la columna is_name_locked.
     */
    public function down(): void
    {
        if (!Schema::hasTable('products') || !Schema::hasColumn('products', 'is_name_locked')) {
            return;
        }

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['is_name_locked']);
            $table->dropColumn('is_name_locked');
        });
    }
};
