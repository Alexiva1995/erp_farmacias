<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX_NAME = 'idx_lot_product_status_exp';

    /**
     * Agrega columnas status y status_reason e índice compuesto en product_lots.
     */
    public function up(): void
    {
        if (!Schema::hasTable('product_lots')) {
            return;
        }

        if (!Schema::hasColumn('product_lots', 'status') || !Schema::hasColumn('product_lots', 'status_reason')) {
            Schema::table('product_lots', function (Blueprint $table) {
                if (!Schema::hasColumn('product_lots', 'status')) {
                    $table->string('status', 32)->default('available')->after('location');
                }
                if (!Schema::hasColumn('product_lots', 'status_reason')) {
                    $table->string('status_reason', 255)->nullable()->after('status');
                }
            });
        }

        if (!$this->indexExists(self::INDEX_NAME)) {
            Schema::table('product_lots', function (Blueprint $table) {
                $table->index(['product_id', 'status', 'expiration_date'], self::INDEX_NAME);
            });
        }
    }

    /**
     * Revierte el índice y las columnas de estado en product_lots.
     */
    public function down(): void
    {
        if (!Schema::hasTable('product_lots')) {
            return;
        }

        if ($this->indexExists(self::INDEX_NAME)) {
            Schema::table('product_lots', function (Blueprint $table) {
                $table->dropIndex(self::INDEX_NAME);
            });
        }

        if (Schema::hasColumn('product_lots', 'status_reason') || Schema::hasColumn('product_lots', 'status')) {
            Schema::table('product_lots', function (Blueprint $table) {
                if (Schema::hasColumn('product_lots', 'status_reason')) {
                    $table->dropColumn('status_reason');
                }
                if (Schema::hasColumn('product_lots', 'status')) {
                    $table->dropColumn('status');
                }
            });
        }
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
