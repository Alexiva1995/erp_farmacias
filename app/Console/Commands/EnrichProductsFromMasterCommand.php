<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sincroniza catálogos base (laboratorios, categorías, orígenes, grupos) y enriquece
 * los productos de un tenant con los metadatos oficiales del Catálogo Maestro por ID,
 * sin modificar stock, costos ni precios de venta.
 */
class EnrichProductsFromMasterCommand extends Command
{
    protected $signature = 'catalog:enrich-from-master
                            {--tenant= : ID del tenant destino}
                            {--dry-run : Simular sin modificar registros}';

    protected $description = 'Sincroniza laboratorios, categorías, orígenes, grupos, fotos, nombres y demás metadatos desde el Master hacia un tenant por ID.';

    public function handle(): int
    {
        $tenantId = $this->option('tenant') ? (string) $this->option('tenant') : null;
        $dryRun = (bool) $this->option('dry-run');
        $masterConn = $this->resolveMasterConnection();

        $this->info("Conexión Master: {$masterConn}");
        if ($dryRun) {
            $this->warn('MODO DRY-RUN: no se escribirán cambios en la base de datos.');
        }

        if ($tenantId !== null) {
            $tenant = Tenant::find($tenantId);
            if (!$tenant) {
                $this->error("No se encontró el tenant: {$tenantId}");
                return self::FAILURE;
            }

            $this->info("Procesando tenant: {$tenant->id}");
            return $tenant->run(fn (): int => $this->enrichCurrentTenant($masterConn, $dryRun));
        }

        return $this->enrichCurrentTenant($masterConn, $dryRun);
    }

    private function resolveMasterConnection(): string
    {
        $conn = 'master_catalog';
        try {
            if (Schema::connection($conn)->hasTable('products')) {
                return $conn;
            }
        } catch (\Throwable) {
            // Fallback a conexión central
        }

        return (string) config('tenancy.database.central_connection', 'mysql');
    }

    private function enrichCurrentTenant(string $masterConn, bool $dryRun): int
    {
        $stats = [
            'laboratories_synced' => 0,
            'categories_synced' => 0,
            'origins_synced' => 0,
            'groups_synced' => 0,
            'products_evaluated' => 0,
            'products_enriched' => 0,
        ];

        $now = now();

        if (!$dryRun) {
            DB::statement('SET FOREIGN_KEY_CHECKS=0;');
        }

        try {
            // 1. Sincronizar catálogos auxiliares conservando sus IDs oficiales del Master
            foreach (['laboratories', 'categories', 'origins', 'groups_products'] as $table) {
                if (!Schema::connection($masterConn)->hasTable($table) || !Schema::hasTable($table)) {
                    continue;
                }

                $masterRows = DB::connection($masterConn)->table($table)->select(['id', 'name'])->get();
                $existingIds = DB::table($table)->pluck('id')->flip()->all();
                $hasType = $table === 'categories' && Schema::hasColumn($table, 'type');
                $batch = [];

                foreach ($masterRows as $row) {
                    $id = (int) $row->id;
                    if (isset($existingIds[$id])) {
                        continue;
                    }
                    $payload = [
                        'id' => $id,
                        'name' => mb_substr(trim((string) $row->name), 0, 255),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    if ($hasType) {
                        $payload['type'] = 'inventory';
                    }
                    $batch[] = $payload;
                    $stats["{$table}_synced"]++;
                }

                if (!$dryRun && !empty($batch)) {
                    foreach (array_chunk($batch, 500) as $chunk) {
                        DB::table($table)->insertOrIgnore($chunk);
                    }
                }
            }

            // 2. Enriquecer productos del tenant cruzando por ID oficial del Master
            $tenantCols = array_flip(Schema::getColumnListing('products'));
            $masterCols = array_flip(Schema::connection($masterConn)->getColumnListing('products'));

            $syncFields = array_values(array_filter([
                'name',
                'active_ingredient',
                'laboratory_id',
                'category_id',
                'group_id',
                'origin_id',
                'photo_url',
                'description',
                'presentation',
                'unit_of_measure',
                'psychotropic',
                'iva',
            ], fn (string $col): bool => isset($tenantCols[$col]) && isset($masterCols[$col])));

            $selectMaster = array_merge(['id'], $syncFields);
            $tenantIds = DB::table('products')->orderBy('id')->pluck('id')->all();
            $stats['products_evaluated'] = count($tenantIds);

            $bar = $this->output->createProgressBar(count($tenantIds));
            $bar->start();

            foreach (array_chunk($tenantIds, 500) as $idChunk) {
                $masterProducts = DB::connection($masterConn)
                    ->table('products')
                    ->select($selectMaster)
                    ->whereIn('id', $idChunk)
                    ->get();

                foreach ($masterProducts as $m) {
                    $update = [];
                    foreach ($syncFields as $col) {
                        $val = $m->{$col} ?? null;
                        if ($col === 'name' || $col === 'photo_url') {
                            if (is_string($val) && trim($val) !== '') {
                                $update[$col] = $val;
                            }
                        } elseif ($col === 'psychotropic') {
                            $update[$col] = (bool) $val;
                        } elseif ($col === 'iva') {
                            if ($val !== null) {
                                $update[$col] = (float) $val;
                            }
                        } elseif ($val !== null) {
                            $update[$col] = $val;
                        }
                    }

                    if (!empty($update)) {
                        if (!$dryRun) {
                            $update['updated_at'] = $now;
                            DB::table('products')->where('id', (int) $m->id)->update($update);
                        }
                        $stats['products_enriched']++;
                    }
                }

                $bar->advance(count($idChunk));
            }

            $bar->finish();
            $this->newLine(2);
        } finally {
            if (!$dryRun) {
                DB::statement('SET FOREIGN_KEY_CHECKS=1;');
            }
        }

        $this->info('=== SINCRONIZACIÓN COMPLETADA ===');
        $rows = [];
        foreach ($stats as $key => $val) {
            $rows[] = [$key, number_format($val)];
        }
        $this->table(['Métrica', 'Total'], $rows);

        return self::SUCCESS;
    }
}
