<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crear tabla central saas_roadmaps para hojas de ruta comerciales.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_roadmaps')) {
            return;
        }

        Schema::create('saas_roadmaps', function (Blueprint $table) {
            $table->id();
            $table->string('title', 180);
            $table->text('description')->nullable();
            $table->date('start_date')->nullable()->index();
            $table->date('end_date')->nullable()->index();
            $table->string('global_goal', 255)->nullable();
            $table->string('status', 30)->default('active')->index();
            $table->unsignedBigInteger('owner_user_id')->nullable()->index();
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Revertir la migración eliminando la tabla saas_roadmaps.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_roadmaps');
    }
};
