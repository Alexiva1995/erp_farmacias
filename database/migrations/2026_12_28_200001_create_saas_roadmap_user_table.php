<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crear tabla pivote central saas_roadmap_user para controlar qué usuarios
     * tienen acceso a cada hoja de ruta y si pueden editar sus tareas.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_roadmap_user')) {
            return;
        }

        Schema::create('saas_roadmap_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('roadmap_id')
                ->constrained('saas_roadmaps')
                ->cascadeOnDelete();
            $table->unsignedBigInteger('user_id')->index();
            $table->boolean('can_edit_tasks')->default(true);
            $table->unsignedBigInteger('assigned_by')->nullable();
            $table->timestamps();

            $table->unique(['roadmap_id', 'user_id'], 'saas_roadmap_user_unique');
        });
    }

    /**
     * Revertir la migración eliminando la tabla saas_roadmap_user.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_roadmap_user');
    }
};
