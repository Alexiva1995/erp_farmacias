<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crear tabla de solicitudes de cambio sobre la ficha maestra de productos (Tenant -> Master).
     * Compatible con MySQL y SQLite.
     */
    public function up(): void
    {
        $createTable = static function (?string $connectionName = null): void {
            $schema = $connectionName ? Schema::connection($connectionName) : Schema::getFacadeRoot();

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
        };

        $createTable(null);

        if (config('database.connections.master_catalog')) {
            try {
                $createTable('master_catalog');
            } catch (\Throwable) {
                // Silenciar si master_catalog no está accesible en este entorno
            }
        }
    }

    /**
     * Revertir la tabla master_product_change_requests.
     */
    public function down(): void
    {
        Schema::dropIfExists('master_product_change_requests');

        if (config('database.connections.master_catalog')) {
            try {
                Schema::connection('master_catalog')->dropIfExists('master_product_change_requests');
            } catch (\Throwable) {
                // Silenciar si master_catalog no está accesible en este entorno
            }
        }
    }
};
