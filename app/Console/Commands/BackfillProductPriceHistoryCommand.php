<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ProductPriceHistory;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BackfillProductPriceHistoryCommand extends Command
{
    /**
     * Firma del comando Artisan.
     *
     * @var string
     */
    protected $signature = 'products:backfill-price-history {--dry-run : Muestra cuántos registros se insertarían sin escribir}';

    /**
     * Descripción del comando Artisan.
     *
     * @var string
     */
    protected $description = 'Puebla de forma idempotente el historial de precios de productos a partir de facturas de compra aprobadas';

    /**
     * Ejecuta el backfill histórico en chunks cronológicos.
     */
    public function handle(): int
    {
        if (
            !Schema::hasTable('product_price_histories')
            || !Schema::hasTable('invoices')
            || !Schema::hasTable('invoice_details')
        ) {
            $this->error('Las tablas requeridas (product_price_histories, invoices, invoice_details) no existen.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $hasSupplierCol = Schema::hasColumn('product_price_histories', 'supplier_id');
        $hasReferenceCol = Schema::hasColumn('product_price_histories', 'reference');

        if (!$hasReferenceCol) {
            $this->error('La columna reference no existe en product_price_histories. Ejecute las migraciones primero.');

            return self::FAILURE;
        }

        // Estados de facturas de compra aprobadas/finalizadas (excluye pending, loaded, deleted)
        $approvedStatuses = ['to_order', 'ordered'];

        $query = DB::table('invoice_details')
            ->join('invoices', 'invoices.id', '=', 'invoice_details.invoice_id')
            ->join('products', 'products.id', '=', 'invoice_details.product_id')
            ->whereIn('invoices.status', $approvedStatuses)
            ->where(function ($q) {
                $q->whereNull('invoices.is_expense')
                    ->orWhere('invoices.is_expense', false);
            })
            ->select([
                'invoice_details.id as detail_id',
                'invoice_details.product_id',
                'invoice_details.unit_cost',
                'invoices.id as invoice_id',
                'invoices.invoice_number',
                'invoices.supplier_id',
                'invoices.currency',
                'invoices.exchange_rate',
                'invoices.ordered_by',
                'invoices.registered_by',
                'invoices.created_invoice_date',
                'invoices.created_at as invoice_created_at',
            ])
            ->orderByRaw('COALESCE(invoices.created_invoice_date, invoices.created_at) ASC')
            ->orderBy('invoices.id')
            ->orderBy('invoice_details.id');

        $inserted = 0;
        $skipped = 0;
        $lastCostByProduct = [];
        $seenKeys = [];

        $query->chunk(500, function ($rows) use (
            $dryRun,
            $hasSupplierCol,
            &$inserted,
            &$skipped,
            &$lastCostByProduct,
            &$seenKeys
        ) {
            foreach ($rows as $row) {
                $productId = (int) $row->product_id;
                $reference = !empty($row->invoice_number)
                    ? substr(trim((string) $row->invoice_number), 0, 80)
                    : ('INV-' . $row->invoice_id);

                $rawCost = (float) ($row->unit_cost ?? 0);
                $rate = (float) ($row->exchange_rate ?? 0);
                $normalizedCost = ($row->currency !== 'USD' && $rate > 0)
                    ? round($rawCost / $rate, 4)
                    : round($rawCost, 4);

                $dedupKey = $productId . '|' . $reference;

                $alreadyExists = isset($seenKeys[$dedupKey]) || ProductPriceHistory::query()
                    ->where('product_id', $productId)
                    ->where('source', 'purchase')
                    ->where('reference', $reference)
                    ->exists();

                if ($alreadyExists) {
                    $skipped++;
                    $lastCostByProduct[$productId] = $normalizedCost;
                    $seenKeys[$dedupKey] = true;
                    continue;
                }

                $previousCost = $lastCostByProduct[$productId] ?? null;
                $seenKeys[$dedupKey] = true;
                $lastCostByProduct[$productId] = $normalizedCost;

                if ($dryRun) {
                    $inserted++;
                    continue;
                }

                $timestamp = $this->resolveSafeTimestamp(
                    $row->created_invoice_date,
                    $row->invoice_created_at
                );

                $payload = [
                    'product_id' => $productId,
                    'user_id' => $row->ordered_by ?? $row->registered_by,
                    'old_unit_cost' => $previousCost,
                    'new_unit_cost' => $normalizedCost,
                    'old_sale_price' => null,
                    'new_sale_price' => null,
                    'source' => 'purchase',
                    'reference' => $reference,
                    'notes' => 'Backfill compra histórica (' . $reference . ')',
                ];

                if ($hasSupplierCol) {
                    $payload['supplier_id'] = $row->supplier_id ? (int) $row->supplier_id : null;
                }

                $history = new ProductPriceHistory($payload);
                $history->created_at = $timestamp;
                $history->updated_at = $timestamp;
                $history->save();

                $inserted++;
            }
        });

        if ($dryRun) {
            $this->info("[DRY-RUN] Se insertarían {$inserted} registros en product_price_histories (omitidos por existir: {$skipped}).");
        } else {
            $this->info("Backfill completado: {$inserted} registros insertados, {$skipped} omitidos por existir.");
        }

        return self::SUCCESS;
    }

    /**
     * Resuelve un timestamp seguro dentro del rango válido de MySQL TIMESTAMP (2000–2037).
     */
    private function resolveSafeTimestamp(mixed $invoiceDate, mixed $fallbackCreatedAt): Carbon
    {
        foreach ([$invoiceDate, $fallbackCreatedAt] as $candidate) {
            if ($candidate === null) {
                continue;
            }

            $value = trim((string) $candidate);
            if ($value === '' || str_starts_with($value, '0000-00-00')) {
                continue;
            }

            try {
                $parsed = Carbon::parse($value);
                if ($parsed->year >= 2000 && $parsed->year <= 2037) {
                    return $parsed;
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        return now();
    }
}
