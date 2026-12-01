<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tablas secundarias que recibirán product_variant_id nullable.
     *
     * @var array<string, string>
     */
    private array $variantForeignTables = [
        'order_details' => 'product_id',
        'invoice_details' => 'product_id',
        'inventory_movements' => 'product_lot_id',
        'returns' => 'product_id',
        'invoice_returns' => 'product_id',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('product_variants')) {
            Schema::table('product_variants', function (Blueprint $table) {
                if (!Schema::hasColumn('product_variants', 'barcode')) {
                    $table->string('barcode')->nullable()->after('sku');
                    $table->index('barcode', 'product_variants_barcode_index');
                }
                if (!Schema::hasColumn('product_variants', 'is_active')) {
                    $table->boolean('is_active')->default(true)->after('stock');
                }
                if (!Schema::hasColumn('product_variants', 'deleted_at')) {
                    $table->softDeletes();
                }
            });
        }

        if (Schema::hasTable('product_lots') && !Schema::hasColumn('product_lots', 'product_variant_id')) {
            Schema::table('product_lots', function (Blueprint $table) {
                $table->foreignId('product_variant_id')
                    ->nullable()
                    ->after('product_id')
                    ->constrained('product_variants')
                    ->nullOnDelete();
                $table->index(['product_id', 'product_variant_id'], 'product_lots_product_variant_index');
            });
        }

        foreach ($this->variantForeignTables as $tableName => $afterColumn) {
            if (Schema::hasTable($tableName) && !Schema::hasColumn($tableName, 'product_variant_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName, $afterColumn) {
                    $column = $table->foreignId('product_variant_id')->nullable();
                    if (Schema::hasColumn($tableName, $afterColumn)) {
                        $column->after($afterColumn);
                    }
                    $column->constrained('product_variants')->nullOnDelete();
                });
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (array_keys($this->variantForeignTables) as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'product_variant_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropForeign(['product_variant_id']);
                    $table->dropColumn('product_variant_id');
                });
            }
        }

        if (Schema::hasTable('product_lots') && Schema::hasColumn('product_lots', 'product_variant_id')) {
            Schema::table('product_lots', function (Blueprint $table) {
                $table->dropIndex('product_lots_product_variant_index');
                $table->dropForeign(['product_variant_id']);
                $table->dropColumn('product_variant_id');
            });
        }

        if (Schema::hasTable('product_variants')) {
            Schema::table('product_variants', function (Blueprint $table) {
                if (Schema::hasColumn('product_variants', 'deleted_at')) {
                    $table->dropSoftDeletes();
                }
                if (Schema::hasColumn('product_variants', 'is_active')) {
                    $table->dropColumn('is_active');
                }
                if (Schema::hasColumn('product_variants', 'barcode')) {
                    $table->dropIndex('product_variants_barcode_index');
                    $table->dropColumn('barcode');
                }
            });
        }
    }
};
