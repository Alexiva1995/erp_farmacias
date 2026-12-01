<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductVariant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReconcileVariantStockCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'inventory:reconcile-variants {--dry-run : Simular sin modificar la base de datos}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sincroniza el stock de product_variants con product_lots sin duplicar existencias';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (function_exists('tenancy') && !tenancy()->initialized && class_exists(\App\Models\Tenant::class)) {
            $tenants = \App\Models\Tenant::all();
            if ($tenants->isNotEmpty()) {
                foreach ($tenants as $tenant) {
                    $this->info("=== Tenant: {$tenant->id} ===");
                    tenancy()->initialize($tenant);
                    $this->reconcileCurrentDatabase($dryRun);
                    tenancy()->end();
                }

                return self::SUCCESS;
            }
        }

        $this->reconcileCurrentDatabase($dryRun);

        return self::SUCCESS;
    }

    /**
     * Reconcilia las variantes de la conexión actual.
     */
    private function reconcileCurrentDatabase(bool $dryRun): void
    {
        if (!Schema::hasTable('product_variants') || !Schema::hasColumn('product_lots', 'product_variant_id')) {
            $this->warn('Las tablas o columnas de variantes aún no están migradas en esta base de datos.');
            return;
        }

        $products = Product::whereHas('variants')->with('variants')->get();
        if ($products->isEmpty()) {
            $this->line('No hay productos con variantes para reconciliar.');
            return;
        }

        $updatedCount = 0;

        foreach ($products as $product) {
            DB::transaction(function () use ($product, $dryRun, &$updatedCount) {
                foreach ($product->variants as $variant) {
                    $lotSum = (int) round((float) ProductLot::where('product_id', $product->id)
                        ->where('product_variant_id', $variant->id)
                        ->where('quantity', '>', 0)
                        ->sum('quantity'));

                    // Si la variante tiene stock en columna pero aún no tiene lotes vinculados
                    if ($lotSum === 0 && (int) $variant->stock > 0) {
                        $needed = (int) $variant->stock;
                        $this->line("[{$product->name} - {$variant->attribute_value}] Creando lote vinculado por {$needed} u.");

                        if (!$dryRun) {
                            // Descontar primero de lotes generales sin variante para no duplicar stock total
                            $generalLots = ProductLot::where('product_id', $product->id)
                                ->whereNull('product_variant_id')
                                ->where('quantity', '>', 0)
                                ->orderBy('id', 'asc')
                                ->get();

                            $remainingToTransfer = (float) $needed;
                            foreach ($generalLots as $gLot) {
                                if ($remainingToTransfer <= 0) {
                                    break;
                                }
                                $take = min((float) $gLot->quantity, $remainingToTransfer);
                                $gLot->quantity = round((float) $gLot->quantity - $take, 4);
                                $gLot->saveQuietly();
                                $remainingToTransfer = round($remainingToTransfer - $take, 4);
                            }

                            ProductLot::create([
                                'product_id' => $product->id,
                                'product_variant_id' => $variant->id,
                                'lot_number' => 'LOTE-REC-' . $variant->id,
                                'quantity' => $needed,
                                'unit_cost' => $product->unit_cost ?? 0,
                                'expiration_date' => now()->addYears(5)->format('Y-m-d'),
                                'location' => 'PRINCIPAL',
                            ]);
                        }
                        $updatedCount++;
                        continue;
                    }

                    if ($lotSum !== (int) $variant->stock) {
                        $this->line("[{$product->name} - {$variant->attribute_value}] Ajustando variant.stock: {$variant->stock} -> {$lotSum}");
                        if (!$dryRun) {
                            ProductVariant::where('id', $variant->id)->update(['stock' => max(0, $lotSum)]);
                        }
                        $updatedCount++;
                    }
                }
            });
        }

        $this->info($dryRun
            ? "Simulación completada. Variantes con ajustes detectados: {$updatedCount}."
            : "Reconciliación completada. Variantes actualizadas: {$updatedCount}.");
    }
}
