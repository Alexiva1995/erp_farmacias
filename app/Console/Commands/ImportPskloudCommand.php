<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Catalog\PskloudImportService;
use Illuminate\Console\Command;

/**
 * Importa el paquete optimizado de PSKloud 2026+ (.zip o carpeta JSONL) en un tenant.
 */
class ImportPskloudCommand extends Command
{
    protected $signature = 'catalog:import-pskloud
                            {path : Ruta del archivo .zip o carpeta extraída del paquete PSKloud 2026+}
                            {--tenant= : ID o subdominio del tenant destino (opcional si se ejecuta con tenants:run)}
                            {--seller=1 : ID del usuario vendedor/operador por defecto en el tenant}
                            {--chunk=500 : Tamaño de lote para inserciones masivas}
                            {--no-master : Omitir homologación y registro en el Catálogo Maestro}
                            {--skip-orders : Omitir importación de ventas históricas 2026+}
                            {--skip-order-details : Importar encabezados de ventas sin renglones (order_details)}
                            {--dry-run : Simular la importación sin escribir en la base de datos}';

    protected $description = 'Importa el paquete optimizado PSKloud 2026+ (catálogo, clientes, proveedores, compras, cierres y ventas).';

    public function handle(PskloudImportService $importService): int
    {
        $sourcePath = (string) $this->argument('path');
        if (!file_exists($sourcePath) && file_exists(base_path($sourcePath))) {
            $sourcePath = base_path($sourcePath);
        }

        if (!file_exists($sourcePath)) {
            $this->error("No se encontró el paquete PSKloud en: {$sourcePath}");
            return self::FAILURE;
        }

        $manifest = $importService->readManifest($sourcePath);
        if ($manifest !== null) {
            $this->info('=== MANIFIESTO DEL PAQUETE ===');
            $this->line('Origen : ' . ($manifest['source'] ?? 'PSKloud'));
            $this->line('Desde  : ' . ($manifest['min_date'] ?? '2026-01-01'));
            foreach (($manifest['counts'] ?? []) as $entity => $count) {
                $this->line(sprintf('  - %-18s: %s', $entity, number_format((int) $count)));
            }
            $this->newLine();
        }

        $options = [
            'dry_run' => (bool) $this->option('dry-run'),
            'sync_master' => !$this->option('no-master'),
            'skip_orders' => (bool) $this->option('skip-orders'),
            'skip_order_details' => (bool) $this->option('skip-order-details'),
            'seller_id' => (int) $this->option('seller'),
            'chunk' => (int) $this->option('chunk'),
        ];

        if ($options['dry_run']) {
            $this->warn('MODO DRY-RUN: no se escribirán registros en la base de datos.');
        }

        $runner = function () use ($importService, $sourcePath, $options): array {
            return $importService->import(
                $sourcePath,
                $options,
                fn (string $msg) => $this->line("<info>[PSK]</info> {$msg}")
            );
        };

        $tenantOption = $this->option('tenant');

        try {
            if (!empty($tenantOption)) {
                $tenantId = (string) $tenantOption;
                $tenant = Tenant::find($tenantId) ?? Tenant::where('id', 'like', "%{$tenantId}%")->first();
                if (!$tenant) {
                    $this->error("No se encontró el tenant con identificador: {$tenantId}");
                    return self::FAILURE;
                }
                $this->info("Conectando al tenant: {$tenant->id}...");
                $stats = $tenant->run($runner);
            } else {
                $this->info('Ejecutando en la conexión de base de datos activa...');
                $stats = $runner();
            }
        } catch (\Throwable $e) {
            $this->error('Error durante la importación PSKloud: ' . $e->getMessage());
            $this->line($e->getTraceAsString());
            return self::FAILURE;
        }

        $this->newLine();
        $this->info('=== RESUMEN DE IMPORTACIÓN PSKLOUD ===');
        $rows = [];
        foreach ($stats as $key => $val) {
            $rows[] = [$key, is_numeric($val) ? number_format((float) $val) : (string) $val];
        }
        $this->table(['Métrica', 'Valor'], $rows);

        return self::SUCCESS;
    }
}
