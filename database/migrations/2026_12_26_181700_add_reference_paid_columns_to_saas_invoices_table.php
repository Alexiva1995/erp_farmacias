<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agregar columnas de pago referencial en saas_invoices (tabla central).
     */
    public function up(): void
    {
        if (!Schema::hasTable('saas_invoices')) {
            return;
        }

        Schema::table('saas_invoices', function (Blueprint $table) {
            if (!Schema::hasColumn('saas_invoices', 'is_reference_paid')) {
                $table->boolean('is_reference_paid')->default(false)->index()->after('status');
            }

            if (!Schema::hasColumn('saas_invoices', 'reference_paid_at')) {
                $table->timestamp('reference_paid_at')->nullable()->after('is_reference_paid');
            }

            if (!Schema::hasColumn('saas_invoices', 'reference_paid_by')) {
                $table->unsignedBigInteger('reference_paid_by')->nullable()->after('reference_paid_at');
            }

            if (!Schema::hasColumn('saas_invoices', 'reference_paid_reason')) {
                $table->string('reference_paid_reason', 255)->nullable()->after('reference_paid_by');
            }
        });
    }

    /**
     * Revertir columnas de pago referencial en saas_invoices.
     */
    public function down(): void
    {
        if (!Schema::hasTable('saas_invoices')) {
            return;
        }

        Schema::table('saas_invoices', function (Blueprint $table) {
            if (Schema::hasColumn('saas_invoices', 'is_reference_paid')) {
                $table->dropIndex(['is_reference_paid']);
            }

            $columns = array_values(array_filter([
                Schema::hasColumn('saas_invoices', 'is_reference_paid') ? 'is_reference_paid' : null,
                Schema::hasColumn('saas_invoices', 'reference_paid_at') ? 'reference_paid_at' : null,
                Schema::hasColumn('saas_invoices', 'reference_paid_by') ? 'reference_paid_by' : null,
                Schema::hasColumn('saas_invoices', 'reference_paid_reason') ? 'reference_paid_reason' : null,
            ]));

            if (!empty($columns)) {
                $table->dropColumn($columns);
            }
        });
    }
};
