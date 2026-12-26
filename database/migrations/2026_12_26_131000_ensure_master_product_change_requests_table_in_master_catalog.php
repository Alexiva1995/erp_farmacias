<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Garantizar que la tabla master_product_change_requests exista en master_catalog
     * al ejecutar php artisan migrate estándar.
     */
    public function up(): void
    {
        if (!config('database.connections.master_catalog')) {
            return;
        }

        $schema = Schema::connection('master_catalog');

        if ($schema->hasTable('master_product_change_requests')) {
            return;
        }

        $schema->create('master_product_change_requests', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 100)->nullable()->index();
            $table->unsignedBigInteger('master_product_id')->nullable()->index();
            $table->unsignedBigInteger('tenant_product_id')->nullable();
            $table->string('barcode', 100)->nullable()->index();
            $table->json('previous_values')->nullable();
            $table->json('proposed_changes');
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedBigInteger('requested_by_user_id')->nullable();
            $table->string('requested_by_name', 255)->nullable();
            $table->unsignedBigInteger('reviewed_by_user_id')->nullable();
            $table->string('reviewed_by_name', 255)->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Sin reversión destructiva para evitar borrar solicitudes existentes.
     */
    public function down(): void
    {
        // Intencionalmente vacío: la eliminación vive en la migración inicial
    }
};
