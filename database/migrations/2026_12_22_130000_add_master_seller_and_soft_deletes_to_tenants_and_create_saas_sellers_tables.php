<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agregar identidad maestra y vendedor a tenants/suscripciones y crear catálogo de vendedores e historial.
     */
    public function up(): void
    {
        if (Schema::hasTable('tenants')) {
            Schema::table('tenants', function (Blueprint $table) {
                if (!Schema::hasColumn('tenants', 'is_master')) {
                    $table->boolean('is_master')->default(false)->index();
                }
                if (!Schema::hasColumn('tenants', 'seller_id')) {
                    $table->unsignedBigInteger('seller_id')->nullable()->index();
                }
                if (!Schema::hasColumn('tenants', 'deleted_at')) {
                    $table->softDeletes();
                }
            });
        }

        if (!Schema::hasTable('saas_sellers')) {
            Schema::create('saas_sellers', function (Blueprint $table) {
                $table->id();
                $table->string('code', 50)->unique();
                $table->string('name', 150);
                $table->string('email', 150)->nullable();
                $table->string('phone', 50)->nullable();
                $table->string('commission_type', 20)->default('percentage');
                $table->decimal('commission_value', 12, 2)->default(0.00);
                $table->decimal('monthly_goal_usd', 12, 2)->default(0.00);
                $table->boolean('is_active')->default(true)->index();
                $table->text('notes')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (!Schema::hasTable('saas_seller_assignments')) {
            Schema::create('saas_seller_assignments', function (Blueprint $table) {
                $table->id();
                $table->string('tenant_id', 100)->index();
                $table->unsignedBigInteger('previous_seller_id')->nullable()->index();
                $table->unsignedBigInteger('new_seller_id')->nullable()->index();
                $table->string('reason', 255)->nullable();
                $table->unsignedBigInteger('assigned_by')->nullable();
                $table->string('assigned_by_name', 150)->nullable();
                $table->timestamp('assigned_at')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('saas_subscriptions') && !Schema::hasColumn('saas_subscriptions', 'seller_id')) {
            Schema::table('saas_subscriptions', function (Blueprint $table) {
                $table->unsignedBigInteger('seller_id')->nullable()->index();
            });
        }
    }

    /**
     * Revertir los cambios del esquema de Tenant Maestro y vendedores SaaS.
     */
    public function down(): void
    {
        if (Schema::hasTable('saas_subscriptions') && Schema::hasColumn('saas_subscriptions', 'seller_id')) {
            Schema::table('saas_subscriptions', function (Blueprint $table) {
                $table->dropIndex(['seller_id']);
                $table->dropColumn('seller_id');
            });
        }

        Schema::dropIfExists('saas_seller_assignments');
        Schema::dropIfExists('saas_sellers');

        if (Schema::hasTable('tenants')) {
            Schema::table('tenants', function (Blueprint $table) {
                if (Schema::hasColumn('tenants', 'is_master')) {
                    $table->dropIndex(['is_master']);
                    $table->dropColumn('is_master');
                }
                if (Schema::hasColumn('tenants', 'seller_id')) {
                    $table->dropIndex(['seller_id']);
                    $table->dropColumn('seller_id');
                }
                if (Schema::hasColumn('tenants', 'deleted_at')) {
                    $table->dropSoftDeletes();
                }
            });
        }
    }
};
