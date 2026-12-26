<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PurgeProductsWithoutTraceabilityCommand extends Command
{
    /**
     * Firma y opciones del comando.
     *
     * @var string
     */
    protected $signature = 'products:purge-without-traceability
                            {--tenant= : ID del tenant sobre el cual ejecutar la limpieza (omitir para la BD actual)}
                            {--only-kardex : Verifica únicamente la tabla inventory_movements (Kardex) ignorando el resto de tablas}
                            {--ignore-stock : Permite eliminar productos aunque tengan stock positivo en la columna products.stock}
                            {--dry-run : Solo analiza y muestra los productos que se eliminarían sin modificar la BD}
                            {--hard-delete : Elimina físicamente los registros en lugar de aplicar borrado lógico (SoftDeletes)}
                            {--force : Omite la confirmación interactiva}';

    /**
     * Descripción del comando.
     *
     * @var string
     */
    protected $description = 'Elimina los productos de la farmacia/tenant que no tienen historial de trazabilidad ni stock';

    /**
     * Tablas que representan historial operativo o trazabilidad de un producto.
     * Se omiten tablas auxiliares de catálogo como product_suppliers o product_barcodes.
     *
     * @var array<int, string>
     */
    private const TRACEABILITY_TABLES = [
        'product_lots',
        'inventory_movements',
        'order_details',
        'invoice_details',
        'returns',
        'invoices_returns',
        'expired_logs',
        'expirations',
        'product_counts',
        'invoices_counts',
        'sales_counts',
        'psychotropic_controls',
        'fiscal_history_details',
        'price_adjustment_logs',
        'product_price_histories',
        'product_failures',
        'product_stockouts',
        'quotation_products',
        'auto_order_details',
        'chronic_patient_contacts',
        'dish_ingredients',
        'product_pack_items',
        'inventory_snapshot_items',
        'inventory_book_entries',
        'inventory_book_movements',
        'kitchen_wastes',
    ];

    /**
     * Ejecuta el comando.
     */
    public function handle(): int
    {
        $tenantId = $this->option('tenant');
        $initializedTenant = false;

        try {
            if (!empty($tenantId)) {
                $tenant = Tenant::find((string) $tenantId);
                if (!$tenant) {
                    $this->error("No se encontró el tenant '{$tenantId}'.");
                    return self::FAILURE;
                }

                tenancy()->initialize($tenant);
                $initializedTenant = true;
                $this->info("Tenant inicializado: {$tenant->id}");
            }

            return $this->runPurge();
        } finally {
            if ($initializedTenant) {
                tenancy()->end();
            }
        }
    }

    /**
     * Ejecuta la validación, reporte y limpieza en la conexión activa.
     */
    private function runPurge(): int
    {
        $currentDb = DB::connection()->getDatabaseName();
        $masterDb = (string) config('database.connections.master_catalog.database', '');

        // Evitar ejecutar la limpieza si la conexión activa y master_catalog apuntan a la misma BD
        if ($masterDb !== '' && $currentDb === $masterDb) {
            $this->error("Operación bloqueada: la base de datos activa ('{$currentDb}') es igual a 'master_catalog'.");
            $this->line('Configura primero DB_MASTER_DATABASE en el .env y ejecuta php artisan config:clear && php artisan config:cache.');
            return self::FAILURE;
        }

        if (!Schema::hasTable('products')) {
            $this->error("La tabla 'products' no existe en la base de datos '{$currentDb}'.");
            return self::FAILURE;
        }

        $activeTables = $this->resolveExistingTraceabilityTables();

        if ($this->option('only-kardex') && empty($activeTables)) {
            $this->error("La tabla 'inventory_movements' (con columna 'product_id') no existe en '{$currentDb}'.");
            return self::FAILURE;
        }

        $totalActiveProducts = DB::table('products')->whereNull('deleted_at')->count();

        $query = $this->buildOrphanProductsQuery($activeTables);
        $toDeleteCount = (clone $query)->count();
        $toKeepCount = max(0, $totalActiveProducts - $toDeleteCount);

        $isDryRun = (bool) $this->option('dry-run');
        $isHardDelete = (bool) $this->option('hard-delete');
        $modeLabel = $isDryRun
            ? 'DRY-RUN (solo simulación)'
            : ($isHardDelete ? 'BORRADO FÍSICO (hard-delete)' : 'BORRADO LÓGICO (SoftDeletes)');

        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Base de datos activa', $currentDb],
                ['Base de datos master_catalog', $masterDb !== '' ? $masterDb : '(no definida)'],
                ['Modo', $modeLabel],
                ['Tablas de trazabilidad verificadas', count($activeTables)],
                ['Productos activos actuales', $totalActiveProducts],
                ['Productos CON trazabilidad o stock (se conservan)', $toKeepCount],
                ['Productos SIN trazabilidad (a eliminar)', $toDeleteCount],
            ]
        );

        $this->line('Tablas verificadas: ' . implode(', ', $activeTables));

        if ($toDeleteCount === 0) {
            $this->info('No hay productos sin historial de trazabilidad para eliminar.');
            return self::SUCCESS;
        }

        // Mostrar muestra de productos a eliminar para verificación rápida
        $sample = (clone $query)
            ->select(['id', 'barcode', 'name', 'stock'])
            ->orderByDesc('id')
            ->limit(15)
            ->get()
            ->map(static fn (object $row): array => [
                $row->id,
                $row->barcode ?? '-',
                mb_substr((string) ($row->name ?? ''), 0, 50),
                $row->stock ?? 0,
            ])
            ->toArray();

        $this->warn('Muestra de productos a eliminar (máx. 15):');
        $this->table(['ID', 'Barcode', 'Nombre', 'Stock'], $sample);

        if ($isDryRun) {
            $this->info('Simulación finalizada. No se modificó ningún registro.');
            return self::SUCCESS;
        }

        $actionText = $isHardDelete ? 'ELIMINAR FÍSICAMENTE' : 'enviar a papelera (SoftDeletes)';
        if (!$this->option('force') && !$this->confirm("¿Deseas {$actionText} {$toDeleteCount} productos sin trazabilidad en '{$currentDb}'?", false)) {
            $this->warn('Operación cancelada por el usuario.');
            return self::SUCCESS;
        }

        $affected = 0;

        // Procesar en lotes para evitar bloqueos prolongados en tablas grandes
        (clone $query)
            ->select('id')
            ->orderBy('id')
            ->chunkById(500, function ($rows) use (&$affected, $isHardDelete): void {
                $ids = $rows->pluck('id')->all();
                if (empty($ids)) {
                    return;
                }

                if ($isHardDelete) {
                    $affected += DB::table('products')->whereIn('id', $ids)->delete();
                } else {
                    $affected += DB::table('products')
                        ->whereIn('id', $ids)
                        ->whereNull('deleted_at')
                        ->update([
                            'deleted_at' => now(),
                            'updated_at' => now(),
                        ]);
                }
            });

        $this->info("Proceso completado. Productos afectados: {$affected}.");

        Log::info('[PurgeProductsWithoutTraceability] Limpieza ejecutada.', [
            'database' => $currentDb,
            'mode' => $isHardDelete ? 'hard_delete' : 'soft_delete',
            'affected' => $affected,
            'tables_checked' => $activeTables,
        ]);

        return self::SUCCESS;
    }

    /**
     * Filtra las tablas de trazabilidad que realmente existen y tienen columna product_id.
     *
     * @return array<int, string>
     */
    private function resolveExistingTraceabilityTables(): array
    {
        $sourceTables = $this->option('only-kardex')
            ? ['inventory_movements']
            : self::TRACEABILITY_TABLES;

        $existing = [];

        foreach ($sourceTables as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'product_id')) {
                $existing[] = $table;
            }
        }

        return $existing;
    }

    /**
     * Construye la consulta de productos activos sin stock y sin registros en las tablas de trazabilidad.
     *
     * @param array<int, string> $activeTables
     */
    private function buildOrphanProductsQuery(array $activeTables): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('products')->whereNull('products.deleted_at');

        // Proteger productos que aún reflejen stock positivo o lotes con cantidad > 0
        if (!$this->option('ignore-stock')) {
            if (Schema::hasColumn('products', 'stock')) {
                $query->where(function ($q): void {
                    $q->whereNull('products.stock')
                        ->orWhere('products.stock', '<=', 0);
                });
            }

            if (Schema::hasTable('product_lots')
                && Schema::hasColumn('product_lots', 'product_id')
                && Schema::hasColumn('product_lots', 'quantity')) {
                $query->whereNotExists(function ($subQuery): void {
                    $subQuery->select(DB::raw(1))
                        ->from('product_lots')
                        ->whereColumn('product_lots.product_id', 'products.id')
                        ->where('product_lots.quantity', '>', 0);
                });
            }
        }

        foreach ($activeTables as $table) {
            $query->whereNotExists(function ($subQuery) use ($table): void {
                $subQuery->select(DB::raw(1))
                    ->from($table)
                    ->whereColumn("{$table}.product_id", 'products.id');
            });
        }

        return $query;
    }
}
