<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agregar marca de tiempo de última revisión de imagen para evitar re-consultas en el mismo ciclo.
     */
    public function up(): void
    {
        if (!Schema::hasTable('products') || Schema::hasColumn('products', 'image_sync_checked_at')) {
            return;
        }

        Schema::table('products', function (Blueprint $table) {
            $table->timestamp('image_sync_checked_at')->nullable()->index();
        });
    }

    /**
     * Revertir la columna image_sync_checked_at.
     */
    public function down(): void
    {
        if (!Schema::hasTable('products') || !Schema::hasColumn('products', 'image_sync_checked_at')) {
            return;
        }

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['image_sync_checked_at']);
            $table->dropColumn('image_sync_checked_at');
        });
    }
};
