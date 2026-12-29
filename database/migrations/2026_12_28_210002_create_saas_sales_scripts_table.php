<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crear tabla central saas_sales_scripts para plantillas de WhatsApp
     * y enlace al video ganador de Meta Ads.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_sales_scripts')) {
            return;
        }

        Schema::create('saas_sales_scripts', function (Blueprint $table) {
            $table->id();
            $table->string('title', 160);
            $table->string('stage', 60)->default('first_contact')->index();
            $table->text('body');
            $table->string('media_url', 255)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Revertir la migración eliminando la tabla saas_sales_scripts.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_sales_scripts');
    }
};
