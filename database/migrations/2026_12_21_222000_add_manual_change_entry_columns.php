<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('general_settings') && !Schema::hasColumn('general_settings', 'enable_manual_change_entry')) {
            Schema::table('general_settings', function (Blueprint $table) {
                $table->boolean('enable_manual_change_entry')->default(false)->after('enable_custom_change_currency');
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                if (!Schema::hasColumn('orders', 'change_delivered_usd')) {
                    $table->decimal('change_delivered_usd', 14, 2)->default(0)->after('money_returns');
                }
                if (!Schema::hasColumn('orders', 'change_delivered_cop')) {
                    $table->decimal('change_delivered_cop', 14, 2)->default(0)->after('change_delivered_usd');
                }
                if (!Schema::hasColumn('orders', 'change_delivered_bs')) {
                    $table->decimal('change_delivered_bs', 14, 2)->default(0)->after('change_delivered_cop');
                }
                if (!Schema::hasColumn('orders', 'change_rounding_surplus_usd')) {
                    $table->decimal('change_rounding_surplus_usd', 14, 2)->default(0)->after('change_delivered_bs');
                }
            });
        }

        if (Schema::hasTable('credit_payments')) {
            Schema::table('credit_payments', function (Blueprint $table) {
                if (!Schema::hasColumn('credit_payments', 'change_delivered_bs')) {
                    $table->decimal('change_delivered_bs', 14, 2)->default(0)->after('change_amount_cop');
                }
                if (!Schema::hasColumn('credit_payments', 'change_rounding_surplus_usd')) {
                    $table->decimal('change_rounding_surplus_usd', 14, 2)->default(0)->after('change_delivered_bs');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('general_settings') && Schema::hasColumn('general_settings', 'enable_manual_change_entry')) {
            Schema::table('general_settings', function (Blueprint $table) {
                $table->dropColumn('enable_manual_change_entry');
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                foreach (['change_delivered_usd', 'change_delivered_cop', 'change_delivered_bs', 'change_rounding_surplus_usd'] as $column) {
                    if (Schema::hasColumn('orders', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('credit_payments')) {
            Schema::table('credit_payments', function (Blueprint $table) {
                foreach (['change_delivered_bs', 'change_rounding_surplus_usd'] as $column) {
                    if (Schema::hasColumn('credit_payments', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
