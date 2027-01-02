<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla central saas_meta_integrations con credenciales encriptadas en reposo.
     * Esquema diseñado para reutilizarse en database/migrations/tenant/ cuando se habilite multi-tenant.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_meta_integrations')) {
            return;
        }

        Schema::create('saas_meta_integrations', function (Blueprint $table) {
            $table->id();
            $table->string('owner_scope', 32)->default('central')->index();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->string('name', 120)->default('Cuenta Tova ERP');
            $table->boolean('meta_ads_enabled')->default(false)->index();
            $table->string('ad_account_id', 64)->nullable();
            $table->text('access_token')->nullable();
            $table->string('api_version', 16)->default('v21.0');
            $table->boolean('mcp_enabled')->default(false);
            $table->string('mcp_server_url', 512)->nullable();
            $table->text('mcp_auth_token')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_sync_status', 32)->nullable();
            $table->text('last_sync_error')->nullable();
            $table->timestamps();

            $table->index(['owner_scope', 'tenant_id'], 'saas_meta_integrations_scope_tenant_idx');
        });
    }

    /**
     * Revierte la migración eliminando la tabla saas_meta_integrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_meta_integrations');
    }
};
