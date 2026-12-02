<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ejecutar la migración para habilitar recaudos de terceros (ej. guías Zoom) en caja.
     */
    public function up(): void
    {
        if (!Schema::hasTable('cash_third_party_collections')) {
            Schema::create('cash_third_party_collections', function (Blueprint $table) {
                $table->id();
                $table->foreignId('cash_closing_id')
                    ->constrained('cash_closing')
                    ->cascadeOnDelete();
                $table->foreignId('user_id')
                    ->constrained('users')
                    ->cascadeOnDelete();
                $table->string('provider', 60)->default('Zoom');
                $table->string('reference', 100);
                $table->string('currency', 10);
                $table->string('payment_method', 20)->default('CASH');
                $table->decimal('amount', 14, 2);
                $table->string('notes', 255)->nullable();
                $table->timestamp('collected_at')->useCurrent();
                $table->timestamps();

                $table->index(['cash_closing_id', 'currency'], 'idx_third_party_closing_currency');
            });
        }

        Schema::table('cash_closing', function (Blueprint $table) {
            if (!Schema::hasColumn('cash_closing', 'usd_third_party_cash')) {
                $table->decimal('usd_third_party_cash', 14, 2)->default(0)->after('usd_delivered');
            }
            if (!Schema::hasColumn('cash_closing', 'cop_third_party_cash')) {
                $table->decimal('cop_third_party_cash', 14, 2)->default(0)->after('cop_delivered');
            }
            if (!Schema::hasColumn('cash_closing', 'bs_third_party_cash')) {
                $table->decimal('bs_third_party_cash', 14, 2)->default(0)->after('bs_delivered');
            }
        });

        Schema::table('daily_closures', function (Blueprint $table) {
            if (!Schema::hasColumn('daily_closures', 'usd_third_party_cash')) {
                $table->decimal('usd_third_party_cash', 14, 2)->default(0)->after('usd_delivered');
            }
            if (!Schema::hasColumn('daily_closures', 'cop_third_party_cash')) {
                $table->decimal('cop_third_party_cash', 14, 2)->default(0)->after('cop_delivered');
            }
            if (!Schema::hasColumn('daily_closures', 'bs_third_party_cash')) {
                $table->decimal('bs_third_party_cash', 14, 2)->default(0)->after('bs_delivered');
            }
        });
    }

    /**
     * Revertir la migración.
     */
    public function down(): void
    {
        Schema::table('daily_closures', function (Blueprint $table) {
            $columns = array_filter([
                Schema::hasColumn('daily_closures', 'usd_third_party_cash') ? 'usd_third_party_cash' : null,
                Schema::hasColumn('daily_closures', 'cop_third_party_cash') ? 'cop_third_party_cash' : null,
                Schema::hasColumn('daily_closures', 'bs_third_party_cash') ? 'bs_third_party_cash' : null,
            ]);
            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });

        Schema::table('cash_closing', function (Blueprint $table) {
            $columns = array_filter([
                Schema::hasColumn('cash_closing', 'usd_third_party_cash') ? 'usd_third_party_cash' : null,
                Schema::hasColumn('cash_closing', 'cop_third_party_cash') ? 'cop_third_party_cash' : null,
                Schema::hasColumn('cash_closing', 'bs_third_party_cash') ? 'bs_third_party_cash' : null,
            ]);
            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });

        Schema::dropIfExists('cash_third_party_collections');
    }
};
