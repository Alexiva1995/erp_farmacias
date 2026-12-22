<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega las columnas de Biopago en bolívares a las tablas de cierres de caja.
     */
    public function up(): void
    {
        if (Schema::hasTable('cash_closing')) {
            Schema::table('cash_closing', function (Blueprint $table) {
                if (!Schema::hasColumn('cash_closing', 'bs_biopago')) {
                    $table->decimal('bs_biopago', 15, 2)->default(0)->after('bs_mobile');
                }
                if (!Schema::hasColumn('cash_closing', 'bs_biopago_payment_credit')) {
                    $table->decimal('bs_biopago_payment_credit', 15, 2)->default(0)->after('bs_mobile_payment_credit');
                }
            });
        }

        if (Schema::hasTable('daily_closures')) {
            Schema::table('daily_closures', function (Blueprint $table) {
                if (!Schema::hasColumn('daily_closures', 'bs_biopago')) {
                    $table->decimal('bs_biopago', 15, 2)->default(0)->after('bs_mobile');
                }
            });
        }
    }

    /**
     * Revierte las columnas de Biopago en las tablas de cierres de caja.
     */
    public function down(): void
    {
        if (Schema::hasTable('cash_closing')) {
            Schema::table('cash_closing', function (Blueprint $table) {
                $columns = array_values(array_filter([
                    Schema::hasColumn('cash_closing', 'bs_biopago') ? 'bs_biopago' : null,
                    Schema::hasColumn('cash_closing', 'bs_biopago_payment_credit') ? 'bs_biopago_payment_credit' : null,
                ]));
                if (!empty($columns)) {
                    $table->dropColumn($columns);
                }
            });
        }

        if (Schema::hasTable('daily_closures')) {
            Schema::table('daily_closures', function (Blueprint $table) {
                if (Schema::hasColumn('daily_closures', 'bs_biopago')) {
                    $table->dropColumn('bs_biopago');
                }
            });
        }
    }
};
