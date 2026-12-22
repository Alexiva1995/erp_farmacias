<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ejecuta las migraciones.
     */
    public function up(): void
    {
        if (!Schema::hasTable('product_suppliers')) {
            return;
        }

        Schema::table('product_suppliers', function (Blueprint $table) {
            if (!Schema::hasColumn('product_suppliers', 'catalog_format')) {
                $table->string('catalog_format', 20)->default('primary')->after('supplier_id');
            }

            if (!Schema::hasColumn('product_suppliers', 'deleted_at')) {
                $table->softDeletes();
            }
        });

        // Agregar índice compuesto si aún no existe para acelerar búsquedas por proveedor y formato
        $hasIndex = collect(Schema::getIndexes('product_suppliers'))
            ->contains(fn (array $index) => ($index['name'] ?? '') === 'ps_supplier_format_deleted_idx');

        if (!$hasIndex) {
            Schema::table('product_suppliers', function (Blueprint $table) {
                $table->index(['supplier_id', 'catalog_format', 'deleted_at'], 'ps_supplier_format_deleted_idx');
            });
        }

        // Saneamiento inicial solo para proveedores de un único formato:
        // archivar productos históricos referenciados en auto_order_details anteriores a la última fecha de carga.
        if (
            Schema::hasTable('auto_order_details')
            && Schema::hasTable('supplier_connections')
            && Schema::hasColumn('product_suppliers', 'deleted_at')
            && Schema::hasColumn('product_suppliers', 'is_active')
        ) {
            $multiFormatSupplierIds = DB::table('supplier_connections')
                ->where(function ($query) {
                    $query->whereNotNull('secondary_structure')
                        ->orWhereNotNull('tertiary_structure');
                })
                ->pluck('supplier_id')
                ->unique()
                ->values()
                ->all();

            $latestDatesQuery = DB::table('product_suppliers')
                ->select('supplier_id', DB::raw('MAX(DATE(created_at)) as max_date'))
                ->whereNull('deleted_at')
                ->groupBy('supplier_id');

            if (!empty($multiFormatSupplierIds)) {
                $latestDatesQuery->whereNotIn('supplier_id', $multiFormatSupplierIds);
            }

            $latestDates = $latestDatesQuery->get();
            $now = now();

            foreach ($latestDates as $row) {
                if (empty($row->max_date)) {
                    continue;
                }

                DB::table('product_suppliers')
                    ->where('supplier_id', $row->supplier_id)
                    ->whereNull('deleted_at')
                    ->whereDate('created_at', '<', $row->max_date)
                    ->whereExists(function ($sub) {
                        $sub->select(DB::raw(1))
                            ->from('auto_order_details')
                            ->whereColumn('auto_order_details.product_suppliers_id', 'product_suppliers.id');
                    })
                    ->update([
                        'is_active' => false,
                        'deleted_at' => $now,
                    ]);
            }
        }
    }

    /**
     * Revierte las migraciones.
     */
    public function down(): void
    {
        if (!Schema::hasTable('product_suppliers')) {
            return;
        }

        $hasIndex = collect(Schema::getIndexes('product_suppliers'))
            ->contains(fn (array $index) => ($index['name'] ?? '') === 'ps_supplier_format_deleted_idx');

        if ($hasIndex) {
            Schema::table('product_suppliers', function (Blueprint $table) {
                $table->dropIndex('ps_supplier_format_deleted_idx');
            });
        }

        Schema::table('product_suppliers', function (Blueprint $table) {
            if (Schema::hasColumn('product_suppliers', 'catalog_format')) {
                $table->dropColumn('catalog_format');
            }

            if (Schema::hasColumn('product_suppliers', 'deleted_at')) {
                $table->dropSoftDeletes();
            }
        });
    }
};
