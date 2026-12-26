<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crear tablas para trazabilidad de jornadas de ruta y liquidación de hitos comerciales,
     * además de la columna payment_cycle_type en saas_subscription_payments.
     *
     * Justificación:
     * - saas_seller_route_logs: registra jornadas diarias y visitas en campo para validar viáticos reales.
     * - saas_seller_milestone_settlements: registra hitos de cartera ya liquidados para impedir doble pago.
     * - saas_subscription_payments.payment_cycle_type: clasifica explícitamente cada pago como
     *   'first_month' o 'recurring' (nullable para retrocompatibilidad con pagos históricos).
     * Sin foreign keys cruzadas para compatibilidad total entre MySQL y SQLite en multi-BD.
     */
    public function up(): void
    {
        if (!Schema::hasTable('saas_seller_route_logs')) {
            Schema::create('saas_seller_route_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('seller_id')->index();
                $table->date('route_date')->index();
                $table->unsignedInteger('visits_count')->default(0);
                $table->string('zone', 120)->nullable();
                $table->text('notes')->nullable();
                $table->string('status', 20)->default('pending')->index();
                $table->unsignedBigInteger('validated_by')->nullable();
                $table->timestamp('validated_at')->nullable();
                $table->timestamps();

                $table->unique(['seller_id', 'route_date'], 'saas_seller_route_logs_seller_date_unique');
            });
        }

        if (!Schema::hasTable('saas_seller_milestone_settlements')) {
            Schema::create('saas_seller_milestone_settlements', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('seller_id')->index();
                $table->unsignedInteger('milestone_number');
                $table->string('period', 7)->index();
                $table->unsignedInteger('active_clients_count')->default(0);
                $table->decimal('bonus_usd', 12, 2)->default(0.00);
                $table->unsignedBigInteger('settled_by')->nullable();
                $table->timestamp('settled_at')->nullable();
                $table->timestamps();

                $table->unique(['seller_id', 'milestone_number'], 'saas_seller_milestones_seller_num_unique');
            });
        }

        if (Schema::hasTable('saas_subscription_payments')) {
            Schema::table('saas_subscription_payments', function (Blueprint $table) {
                if (!Schema::hasColumn('saas_subscription_payments', 'payment_cycle_type')) {
                    $table->string('payment_cycle_type', 20)->nullable()->index();
                }
            });
        }
    }

    /**
     * Revertir tablas de jornadas e hitos y columna payment_cycle_type.
     */
    public function down(): void
    {
        if (Schema::hasTable('saas_subscription_payments')) {
            Schema::table('saas_subscription_payments', function (Blueprint $table) {
                if (Schema::hasColumn('saas_subscription_payments', 'payment_cycle_type')) {
                    $table->dropIndex(['payment_cycle_type']);
                    $table->dropColumn('payment_cycle_type');
                }
            });
        }

        Schema::dropIfExists('saas_seller_milestone_settlements');
        Schema::dropIfExists('saas_seller_route_logs');
    }
};
