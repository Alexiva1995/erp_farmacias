<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX_NAME = 'idx_lot_product_qty_exp';

    /**
     * Agrega un índice compuesto covering en product_lots para optimizar el agregado de stock y vencimiento.
     */
    public function up(): void
    {
        if (!Schema::hasTable('product_lots') || $this->indexExists(self::INDEX_NAME)) {
            return;
        }

        Schema::table('product_lots', function (Blueprint $table) {
            $table->index(['product_id', 'quantity', 'expiration_date'], self::INDEX_NAME);
        });
    }

    /**
     * Revierte el índice compuesto en product_lots si existe.
     */
    public function down(): void
    {
        if (!Schema::hasTable('product_lots') || !$this->indexExists(self::INDEX_NAME)) {
            return;
        }

        Schema::table('product_lots', function (Blueprint $table) {
            $table->dropIndex(self::INDEX_NAME);
        });
    }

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
