<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const STATUS_LOGS_TABLE = 'product_lot_status_logs';
    private const INVOICE_INDEX = 'idx_lot_invoice';

    /**
     * Crea la bitácora de estados sanitarios de lotes y agrega invoice_id a product_lots.
     */
    public function up(): void
    {
        if (!Schema::hasTable(self::STATUS_LOGS_TABLE)) {
            Schema::create(self::STATUS_LOGS_TABLE, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('product_lot_id');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('old_status', 32)->nullable();
                $table->string('new_status', 32);
                $table->text('reason')->nullable();
                $table->decimal('quantity_snapshot', 12, 3)->default(0);
                $table->timestamp('created_at')->useCurrent();

                $table->index(['product_lot_id', 'created_at'], 'idx_lot_status_logs_lot_created');
                $table->foreign('product_lot_id')
                    ->references('id')
                    ->on('product_lots')
                    ->cascadeOnDelete();
            });
        }

        if (Schema::hasTable('product_lots')) {
            if (!Schema::hasColumn('product_lots', 'invoice_id')) {
                $hasSupplier = Schema::hasColumn('product_lots', 'supplier_id');

                Schema::table('product_lots', function (Blueprint $table) use ($hasSupplier) {
                    $column = $table->unsignedBigInteger('invoice_id')->nullable();
                    if ($hasSupplier) {
                        $column->after('supplier_id');
                    }
                });
            }

            if (Schema::hasColumn('product_lots', 'invoice_id') && !$this->indexExists('product_lots', self::INVOICE_INDEX)) {
                Schema::table('product_lots', function (Blueprint $table) {
                    $table->index('invoice_id', self::INVOICE_INDEX);
                });
            }
        }
    }

    /**
     * Revierte los cambios eliminando invoice_id de product_lots y la tabla product_lot_status_logs.
     */
    public function down(): void
    {
        if (Schema::hasTable('product_lots')) {
            if ($this->indexExists('product_lots', self::INVOICE_INDEX)) {
                Schema::table('product_lots', function (Blueprint $table) {
                    $table->dropIndex(self::INVOICE_INDEX);
                });
            }

            if (Schema::hasColumn('product_lots', 'invoice_id')) {
                Schema::table('product_lots', function (Blueprint $table) {
                    $table->dropColumn('invoice_id');
                });
            }
        }

        Schema::dropIfExists(self::STATUS_LOGS_TABLE);
    }

    /**
     * Verifica si el índice existe de forma compatible con MySQL y SQLite.
     */
    private function indexExists(string $table, string $indexName): bool
    {
        $driver = DB::getDriverName();

        if ($driver === 'mysql') {
            return collect(DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$indexName]))
                ->isNotEmpty();
        }

        if ($driver === 'sqlite') {
            return collect(DB::select("PRAGMA index_list('{$table}')"))
                ->contains(fn (object $row): bool => ($row->name ?? null) === $indexName);
        }

        return false;
    }
};
