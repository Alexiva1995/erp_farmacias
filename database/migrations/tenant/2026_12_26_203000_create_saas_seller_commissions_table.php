<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crear tabla ledger saas_seller_commissions para registrar comisiones individuales
     * devengadas por vendedor (1.er mes, recurrente, bonos por hito y viáticos),
     * con soporte para cierre mensual el día 5 e idempotencia al regenerar pendientes.
     * Sin foreign keys cruzadas para compatibilidad total entre MySQL y SQLite en multi-BD.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_seller_commissions')) {
            return;
        }

        Schema::create('saas_seller_commissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->index();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->string('client_name', 180)->nullable();
            $table->unsignedBigInteger('saas_invoice_id')->nullable()->index();
            $table->unsignedBigInteger('saas_subscription_payment_id')->nullable()->index();
            $table->unsignedBigInteger('route_log_id')->nullable()->index();
            $table->unsignedInteger('milestone_number')->nullable();
            $table->string('concept', 40)->index();
            $table->string('description', 255)->nullable();
            $table->string('period', 7)->index();
            $table->timestamp('earned_at')->nullable()->index();
            $table->date('cutoff_date')->nullable()->index();
            $table->decimal('base_amount_usd', 12, 2)->default(0.00);
            $table->decimal('rate_percent', 6, 2)->nullable();
            $table->decimal('commission_usd', 12, 2)->default(0.00);
            $table->string('status', 30)->default('pending')->index();
            $table->unsignedBigInteger('payout_id')->nullable()->index();
            $table->timestamps();

            $table->index(['seller_id', 'status'], 'saas_seller_commissions_seller_status_idx');
            $table->unique(
                ['seller_id', 'saas_subscription_payment_id', 'concept'],
                'saas_seller_commissions_payment_unique'
            );
            $table->unique(
                ['seller_id', 'route_log_id'],
                'saas_seller_commissions_route_unique'
            );
            $table->unique(
                ['seller_id', 'milestone_number'],
                'saas_seller_commissions_milestone_unique'
            );
        });
    }

    /**
     * Eliminar tabla saas_seller_commissions.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_seller_commissions');
    }
};
