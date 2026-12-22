<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ejecutar la migración.
     */
    public function up(): void
    {
        if (Schema::hasTable('quotations')) {
            Schema::table('quotations', function (Blueprint $table) {
                if (!Schema::hasColumn('quotations', 'status')) {
                    $table->string('status', 30)->default('open')->after('total');
                    $table->index(['status', 'created_at'], 'idx_quotations_status_created_at');
                }
                if (!Schema::hasColumn('quotations', 'order_id')) {
                    $table->foreignId('order_id')->nullable()->after('client_id')->constrained('orders')->nullOnDelete();
                }
                if (!Schema::hasColumn('quotations', 'locked_by')) {
                    $table->foreignId('locked_by')->nullable()->after('order_id')->constrained('users')->nullOnDelete();
                }
                if (!Schema::hasColumn('quotations', 'locked_at')) {
                    $table->timestamp('locked_at')->nullable()->after('locked_by');
                }
                if (!Schema::hasColumn('quotations', 'completed_at')) {
                    $table->timestamp('completed_at')->nullable()->after('locked_at');
                }
                if (!Schema::hasColumn('quotations', 'cancelled_at')) {
                    $table->timestamp('cancelled_at')->nullable()->after('completed_at');
                }
                if (!Schema::hasColumn('quotations', 'parent_quotation_id')) {
                    $table->foreignId('parent_quotation_id')->nullable()->after('cancelled_at')->constrained('quotations')->nullOnDelete();
                }
                if (!Schema::hasColumn('quotations', 'notes')) {
                    $table->string('notes', 500)->nullable()->after('parent_quotation_id');
                }
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                if (!Schema::hasColumn('orders', 'quotation_id')) {
                    $table->foreignId('quotation_id')->nullable()->after('parent_order_id')->constrained('quotations')->nullOnDelete();
                }
                if (!Schema::hasColumn('orders', 'quoted_by')) {
                    $table->foreignId('quoted_by')->nullable()->after('quotation_id')->constrained('users')->nullOnDelete();
                }
            });
        }

        if (Schema::hasTable('general_settings') && !Schema::hasColumn('general_settings', 'tpv_sales_flow')) {
            Schema::table('general_settings', function (Blueprint $table) {
                $table->string('tpv_sales_flow', 30)->default('classic')->after('tpv_mode');
            });
        }
    }

    /**
     * Revertir la migración.
     */
    public function down(): void
    {
        if (Schema::hasTable('general_settings') && Schema::hasColumn('general_settings', 'tpv_sales_flow')) {
            Schema::table('general_settings', function (Blueprint $table) {
                $table->dropColumn('tpv_sales_flow');
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                if (Schema::hasColumn('orders', 'quoted_by')) {
                    $table->dropConstrainedForeignId('quoted_by');
                }
                if (Schema::hasColumn('orders', 'quotation_id')) {
                    $table->dropConstrainedForeignId('quotation_id');
                }
            });
        }

        if (Schema::hasTable('quotations')) {
            Schema::table('quotations', function (Blueprint $table) {
                if (Schema::hasColumn('quotations', 'notes')) {
                    $table->dropColumn('notes');
                }
                if (Schema::hasColumn('quotations', 'parent_quotation_id')) {
                    $table->dropConstrainedForeignId('parent_quotation_id');
                }
                if (Schema::hasColumn('quotations', 'cancelled_at')) {
                    $table->dropColumn('cancelled_at');
                }
                if (Schema::hasColumn('quotations', 'completed_at')) {
                    $table->dropColumn('completed_at');
                }
                if (Schema::hasColumn('quotations', 'locked_at')) {
                    $table->dropColumn('locked_at');
                }
                if (Schema::hasColumn('quotations', 'locked_by')) {
                    $table->dropConstrainedForeignId('locked_by');
                }
                if (Schema::hasColumn('quotations', 'order_id')) {
                    $table->dropConstrainedForeignId('order_id');
                }
                if (Schema::hasColumn('quotations', 'status')) {
                    $table->dropIndex('idx_quotations_status_created_at');
                    $table->dropColumn('status');
                }
            });
        }
    }
};
