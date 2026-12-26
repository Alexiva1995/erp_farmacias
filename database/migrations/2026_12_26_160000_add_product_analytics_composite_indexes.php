<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Definición de índices compuestos para analítica de producto.
     *
     * @var array<string, array{index: string, columns: array<int, string>}>
     */
    private const ANALYTICS_INDEXES = [
        'orders' => [
            'index' => 'idx_orders_status_date_id',
            'columns' => ['status', 'order_date', 'id'],
        ],
        'inventory_movements' => [
            'index' => 'idx_inv_mov_prod_type_date_qty',
            'columns' => ['product_id', 'movement_type', 'movement_date', 'quantity'],
        ],
        'order_details' => [
            'index' => 'idx_order_det_prod_ord_qty_price_cost',
            'columns' => ['product_id', 'order_id', 'quantity', 'unit_price_usd', 'unit_cost'],
        ],
    ];

    /**
     * Crea los índices compuestos de analítica validando tablas, columnas y existencia previa.
     */
    public function up(): void
    {
        foreach (self::ANALYTICS_INDEXES as $tableName => $definition) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            if (!$this->hasAllColumns($tableName, $definition['columns'])) {
                continue;
            }

            if ($this->indexExists($tableName, $definition['index'])) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($definition): void {
                $table->index($definition['columns'], $definition['index']);
            });
        }
    }

    /**
     * Elimina los índices compuestos de analítica si existen.
     */
    public function down(): void
    {
        foreach (self::ANALYTICS_INDEXES as $tableName => $definition) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            if (!$this->indexExists($tableName, $definition['index'])) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($definition): void {
                $table->dropIndex($definition['index']);
            });
        }
    }

    /**
     * Verifica que todas las columnas requeridas existan en la tabla.
     *
     * @param  array<int, string>  $columns
     */
    private function hasAllColumns(string $tableName, array $columns): bool
    {
        foreach ($columns as $column) {
            if (!Schema::hasColumn($tableName, $column)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Verifica si el índice existe de forma compatible con MySQL y SQLite.
     */
    private function indexExists(string $tableName, string $indexName): bool
    {
        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            return collect(DB::select("SHOW INDEX FROM `{$tableName}` WHERE Key_name = ?", [$indexName]))
                ->isNotEmpty();
        }

        if ($driver === 'sqlite') {
            return collect(DB::select("PRAGMA index_list('{$tableName}')"))
                ->contains(fn (object $row): bool => ($row->name ?? null) === $indexName);
        }

        return false;
    }
};
