<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crear tabla central saas_seller_route_visits para almacenar la evidencia
     * (nombre, hora, foto) de cada farmacia visitada en una jornada de ruta.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_seller_route_visits')) {
            return;
        }

        Schema::create('saas_seller_route_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('route_log_id')
                ->constrained('saas_seller_route_logs')
                ->cascadeOnDelete();
            $table->unsignedBigInteger('lead_id')->nullable()->index();
            $table->string('pharmacy_name', 180);
            $table->string('visited_at', 20)->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Revertir la migración eliminando la tabla saas_seller_route_visits.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_seller_route_visits');
    }
};
