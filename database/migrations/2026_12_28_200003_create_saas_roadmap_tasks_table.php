<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crear tabla central saas_roadmap_tasks para las tareas de seguimiento de cada fase.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_roadmap_tasks')) {
            return;
        }

        Schema::create('saas_roadmap_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('phase_id')
                ->constrained('saas_roadmap_phases')
                ->cascadeOnDelete();
            $table->string('title', 255);
            $table->text('details')->nullable();
            $table->string('day_label', 100)->nullable();
            $table->date('scheduled_date')->nullable()->index();
            $table->string('status', 30)->default('pending')->index();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('completed_by')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('sort_order')->default(0)->index();
            $table->timestamps();

            $table->index(['phase_id', 'status', 'sort_order'], 'saas_roadmap_tasks_phase_status_idx');
        });
    }

    /**
     * Revertir la migración eliminando la tabla saas_roadmap_tasks.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_roadmap_tasks');
    }
};
