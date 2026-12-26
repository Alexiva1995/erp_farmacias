<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crear tabla central saas_seller_payouts para liquidaciones de comisiones a vendedores.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_seller_payouts')) {
            return;
        }

        Schema::create('saas_seller_payouts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->index();
            $table->date('period_from');
            $table->date('period_to');
            $table->decimal('first_month_usd', 12, 2)->default(0.00);
            $table->decimal('recurring_usd', 12, 2)->default(0.00);
            $table->decimal('bonuses_usd', 12, 2)->default(0.00);
            $table->decimal('total_usd', 12, 2)->default(0.00);
            $table->string('payment_method', 40)->default('transfer');
            $table->string('reference_number', 120)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->unsignedBigInteger('expense_id')->nullable()->index();
            $table->unsignedBigInteger('transaction_id')->nullable()->index();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('paid_by')->nullable();
            $table->timestamps();
        });

        if (DB::getDriverName() !== 'sqlite' && Schema::hasTable('saas_sellers')) {
            Schema::table('saas_seller_payouts', function (Blueprint $table) {
                $table->foreign('seller_id')
                    ->references('id')
                    ->on('saas_sellers')
                    ->cascadeOnDelete();
            });
        }
    }

    /**
     * Eliminar tabla saas_seller_payouts.
     */
    public function down(): void
    {
        Schema::dropIfExists('saas_seller_payouts');
    }
};
