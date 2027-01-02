<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla central de configuración encriptada para Google Maps Platform.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_google_maps_integrations')) {
            return;
        }

        Schema::create('saas_google_maps_integrations', function (Blueprint $table): void {
            $table->id();
            $table->string('owner_scope', 32)->default('central')->index();
            $table->boolean('enabled')->default(false);
            $table->text('api_key')->nullable();
            $table->text('browser_api_key')->nullable();
            $table->string('default_country', 10)->default('VE');
            $table->string('default_city', 160)->default('San Cristóbal, Táchira');
            $table->timestamp('last_tested_at')->nullable();
            $table->string('last_test_status', 32)->nullable();
            $table->text('last_test_error')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Revierte la tabla de integración de Google Maps.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_google_maps_integrations');
    }
};
