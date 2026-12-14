<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COVERING_INDEX = 'idx_lot_prod_status_qty_exp';
    private const STATUS_EXP_QTY_INDEX = 'idx_lot_status_exp_qty';

    /**
     * Índices prefijo redundantes cubiertos por idx_lot_prod_status_qty_exp.
     *
     * @var array<string, array<int, string>>
     */
    private const REDUNDANT_INDEXES = [
        'idx_lot_product' => ['product_id'],
        'idx_lot_product_exp' => ['product_id', 'expiration_date'],
        'idx_lot_product_qty_exp' => ['product_id', 'quantity', 'expiration_date'],
        'idx_lot_product_status_exp' => ['product_id', 'status', 'expiration_date'],
    ];

    /**
     * Normaliza status heredados, crea índices covering compuestos y elimina índices prefijo redundantes.
     */
    public function up(): void
    {
        if (!Schema::hasTable('product_lots')) {
            return;
        }

        if (Schema::hasColumn('product_lots', 'status')) {
            DB::table('product_lots')
                ->whereNull('status')
                ->update(['status' => 'available']);
        }

        // Crear primero los índices nuevos que inician con product_id antes de eliminar los previos (FK en MySQL)
        Schema::table('product_lots', function (Blueprint $table) {
            if (!$this->indexExists(self::COVERING_INDEX)) {
                $table->index(['product_id', 'status', 'quantity', 'expiration_date'], self::COVERING_INDEX);
            }

            if (!$this->indexExists(self::STATUS_EXP_QTY_INDEX)) {
                $table->index(['status', 'expiration_date', 'quantity'], self::STATUS_EXP_QTY_INDEX);
            }
        });

        Schema::table('product_lots', function (Blueprint $table) {
            foreach (array_keys(self::REDUNDANT_INDEXES) as $indexName) {
                if ($this->indexExists($indexName)) {
                    $table->dropIndex($indexName);
                }
            }
        });
    }

    /**
     * Restaura los índices anteriores antes de eliminar los índices covering.
     */
    public function down(): void
    {
        if (!Schema::hasTable('product_lots')) {
            return;
        }

        // Restaurar primero los índices previos que cubren product_id antes de eliminar el covering (FK en MySQL)
        Schema::table('product_lots', function (Blueprint $table) {
            foreach (self::REDUNDANT_INDEXES as $indexName => $columns) {
                if ($indexName === 'idx_lot_product_status_exp' && !Schema::hasColumn('product_lots', 'status')) {
                    continue;
                }

                if (!$this->indexExists($indexName)) {
                    $table->index($columns, $indexName);
                }
            }
        });

        Schema::table('product_lots', function (Blueprint $table) {
            if ($this->indexExists(self::COVERING_INDEX)) {
                $table->dropIndex(self::COVERING_INDEX);
            }

            if ($this->indexExists(self::STATUS_EXP_QTY_INDEX)) {
                $table->dropIndex(self::STATUS_EXP_QTY_INDEX);
            }
        });
    }

    /**
     * Verifica si el índice existe de forma compatible con MySQL y SQLite.
     */
    private function indexExists(string $indexName): bool
    {
        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            return collect(DB::select('SHOW INDEX FROM `product_lots` WHERE Key_name = ?', [$indexName]))
                ->isNotEmpty();
        }

        if ($driver === 'sqlite') {
            return collect(DB::select("PRAGMA index_list('product_lots')"))
                ->contains(fn (object $row): bool => ($row->name ?? null) === $indexName);
        }

        return false;
    }
};
