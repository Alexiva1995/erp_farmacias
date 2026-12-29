<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crear tabla central saas_roadmap_phases para las fases de cada hoja de ruta.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_roadmap_phases')) {
            return;
        }

        Schema::create('saas_roadmap_phases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('roadmap_id')
                ->constrained('saas_roadmaps')
                ->cascadeOnDelete();
            $table->string('title', 180);
            $table->string('date_range_label', 100)->nullable();
            $table->string('goal', 255)->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('color', 30)->default('primary');
            $table->unsignedInteger('sort_order')->default(0)->index();
            $table->timestamps();
        });
    }

    /**
     * Revertir la migración eliminando la tabla saas_roadmap_phases.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_roadmap_phases');
    }
};
