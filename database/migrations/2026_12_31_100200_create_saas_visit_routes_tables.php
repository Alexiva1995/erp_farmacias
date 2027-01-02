<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea las tablas centrales de rutas planificadas de visita y sus paradas.
     */
    public function up(): void
    {
        if (!Schema::hasTable('saas_visit_routes')) {
            Schema::create('saas_visit_routes', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 180);
                $table->date('planned_date')->index();
                $table->foreignId('seller_id')
                    ->nullable()
                    ->constrained('saas_sellers')
                    ->nullOnDelete();
                $table->string('city', 160)->nullable()->index();
                $table->string('status', 32)->default('draft')->index();
                $table->string('origin_address', 255)->nullable();
                $table->decimal('origin_lat', 10, 7)->nullable();
                $table->decimal('origin_lng', 10, 7)->nullable();
                $table->unsignedInteger('total_distance_meters')->nullable();
                $table->unsignedInteger('total_duration_seconds')->nullable();
                $table->text('encoded_polyline')->nullable();
                $table->text('google_maps_share_url')->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('created_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('saas_visit_route_stops')) {
            Schema::create('saas_visit_route_stops', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('visit_route_id')
                    ->constrained('saas_visit_routes')
                    ->cascadeOnDelete();
                $table->foreignId('lead_id')
                    ->nullable()
                    ->constrained('saas_leads')
                    ->nullOnDelete();
                $table->string('google_place_id', 191)->nullable()->index();
                $table->string('place_name', 200);
                $table->string('address', 255)->nullable();
                $table->string('phone', 80)->nullable();
                $table->decimal('latitude', 10, 7);
                $table->decimal('longitude', 10, 7);
                $table->unsignedSmallInteger('stop_order')->default(1);
                $table->string('status', 32)->default('pending')->index();
                $table->timestamp('visited_at')->nullable();
                $table->foreignId('seller_route_visit_id')
                    ->nullable()
                    ->constrained('saas_seller_route_visits')
                    ->nullOnDelete();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['visit_route_id', 'stop_order'], 'saas_visit_route_stops_order_index');
            });
        }
    }

    /**
     * Revierte las tablas de rutas planificadas y paradas.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_visit_route_stops');
        Schema::dropIfExists('saas_visit_routes');
    }
};
