<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agregar transaction_id en saas_subscription_payments para vincular ingresos en transactions.
     */
    public function up(): void
    {
        if (!Schema::hasTable('saas_subscription_payments')) {
            return;
        }

        Schema::table('saas_subscription_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('saas_subscription_payments', 'transaction_id')) {
                $table->unsignedBigInteger('transaction_id')->nullable()->index()->after('saas_invoice_id');
            }
        });
    }

    /**
     * Revertir transaction_id en saas_subscription_payments.
     */
    public function down(): void
    {
        if (!Schema::hasTable('saas_subscription_payments')) {
            return;
        }

        Schema::table('saas_subscription_payments', function (Blueprint $table) {
            if (Schema::hasColumn('saas_subscription_payments', 'transaction_id')) {
                $table->dropIndex(['transaction_id']);
                $table->dropColumn('transaction_id');
            }
        });
    }
};
