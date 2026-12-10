<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('products') && !Schema::hasColumn('products', 'is_pending_approval')) {
            Schema::table('products', function (Blueprint $table) {
                $table->boolean('is_pending_approval')->default(false)->after('is_deleted');
                $table->index('is_pending_approval', 'idx_products_pending_approval');
            });
        }

        // Backfill seguro: productos en cuarentena (is_deleted = 1, deleted_at IS NULL)
        // referenciados en facturas aún no aprobadas/finalizadas ('pending', 'loaded').
        if (Schema::hasTable('products') && Schema::hasTable('invoice_details') && Schema::hasTable('invoices')) {
            $pendingProductIds = DB::table('invoice_details')
                ->join('invoices', 'invoice_details.invoice_id', '=', 'invoices.id')
                ->whereIn('invoices.status', ['pending', 'loaded'])
                ->whereNotNull('invoice_details.product_id')
                ->pluck('invoice_details.product_id')
                ->unique()
                ->values()
                ->all();

            if (!empty($pendingProductIds)) {
                DB::table('products')
                    ->whereIn('id', $pendingProductIds)
                    ->where('is_deleted', 1)
                    ->whereNull('deleted_at')
                    ->update([
                        'is_pending_approval' => 1,
                        'is_deleted' => 0,
                    ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'is_pending_approval')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropIndex('idx_products_pending_approval');
                $table->dropColumn('is_pending_approval');
            });
        }
    }
};
