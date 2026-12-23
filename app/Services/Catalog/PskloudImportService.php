<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Models\CashClosing;
use App\Models\Category;
use App\Models\Client;
use App\Models\Order;
use App\Models\Product;
use App\Models\Supplier;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ZipArchive;

/**
 * Servicio de importación optimizada del paquete PSKloud 2026+ (.zip o directorio JSONL)
 * hacia las tablas nativas del tenant en ERP Farmacias.
 */
class PskloudImportService
{
    /** @var array<string, float> Tasas Bs/USD ordenadas por fecha */
    private array $ratesByDate = [];

    /** @var array<string> Fechas ordenadas con tasa */
    private array $rateDates = [];

    public function __construct(
        protected MasterCatalogClientService $masterClient,
        protected ProductNameStandardizationService $nameStandardizer
    ) {}

    /**
     * Ejecuta la importación completa o parcial desde un archivo .zip o carpeta extraída.
     *
     * @param array<string, mixed> $options
     * @return array<string, int|float|string>
     */
    public function import(string $sourcePath, array $options = [], ?callable $logger = null): array
    {
        @ini_set('memory_limit', '1024M');
        @set_time_limit(0);

        $dryRun = (bool) ($options['dry_run'] ?? false);
        $syncMaster = (bool) ($options['sync_master'] ?? true);
        $skipOrders = (bool) ($options['skip_orders'] ?? false);
        $skipOrderDetails = (bool) ($options['skip_order_details'] ?? false);
        $sellerId = (int) ($options['seller_id'] ?? 1);
        $chunkSize = max(100, (int) ($options['chunk'] ?? 500));

        [$workDir, $cleanup] = $this->resolveSourceDirectory($sourcePath);

        $stats = [
            'categories' => 0,
            'suppliers' => 0,
            'suppliers_matched_master' => 0,
            'suppliers_registered_master' => 0,
            'clients' => 0,
            'exchange_rates' => 0,
            'products_created' => 0,
            'products_updated' => 0,
            'products_matched_master' => 0,
            'products_registered_master' => 0,
            'lots_created' => 0,
            'invoices_created' => 0,
            'cash_closings_created' => 0,
            'orders_created' => 0,
            'order_details_created' => 0,
            'order_details_skipped' => 0,
        ];

        $log = static function (string $msg) use ($logger): void {
            if ($logger !== null) {
                $logger($msg);
            }
        };

        try {
            // Verificar vendedor por defecto válido en la BD del tenant
            $resolvedSellerId = $this->resolveDefaultSellerId($sellerId);

            // 1. Tasas históricas (Bs/USD) para convertir montos correctamente
            $this->loadExchangeRates($workDir);
            $stats['exchange_rates'] = $this->importExchangeRates($workDir, $dryRun, $log);

            // 2. Categorías (grupos)
            $categoryMap = $this->importCategories($workDir, $dryRun, $stats, $log);

            // 3. Proveedores (suplidor)
            $supplierMap = $this->importSuppliers($workDir, $syncMaster, $dryRun, $stats, $log);

            // 4. Clientes (cliempre)
            $clientMap = $this->importClients($workDir, $dryRun, $stats, $log);
            $genericClientId = $clientMap['__GENERIC__'] ?? 1;

            // 5. Productos y lotes iniciales (articulo + existenc)
            $productMap = $this->importProductsAndLots($workDir, $categoryMap, $syncMaster, $dryRun, $stats, $log);

            // 6. Facturas de compra 2026+ (gastarti)
            $this->importInvoices($workDir, $supplierMap, $resolvedSellerId, $dryRun, $stats, $log);

            // 7. Cierres de caja diarios reconstruidos desde operclit
            $closingMap = $this->importCashClosings($workDir, $resolvedSellerId, $dryRun, $stats, $log);

            // 8. Ventas 2026+ (orders + order_details)
            if (!$skipOrders) {
                $orderMap = $this->importOrders(
                    $workDir,
                    $clientMap,
                    $genericClientId,
                    $closingMap,
                    $resolvedSellerId,
                    $chunkSize,
                    $dryRun,
                    $stats,
                    $log
                );

                if (!$skipOrderDetails) {
                    $this->importOrderDetails(
                        $workDir,
                        $orderMap,
                        $productMap,
                        $chunkSize,
                        $dryRun,
                        $stats,
                        $log
                    );
                }
            }

            return $stats;
        } finally {
            if ($cleanup && is_dir($workDir)) {
                $this->removeDirectory($workDir);
            }
        }
    }

    /**
     * Lee el manifest.json del paquete si existe.
     *
     * @return array<string, mixed>|null
     */
    public function readManifest(string $sourcePath): ?array
    {
        return $this->readJsonFileFromPackage($sourcePath, 'manifest.json');
    }

    /**
     * Lee el audit_report.json del paquete si existe (basura filtrada en la preparación).
     *
     * @return array<string, mixed>|null
     */
    public function readAuditReport(string $sourcePath): ?array
    {
        return $this->readJsonFileFromPackage($sourcePath, 'audit_report.json');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readJsonFileFromPackage(string $sourcePath, string $fileName): ?array
    {
        if (is_dir($sourcePath)) {
            $filePath = rtrim($sourcePath, '/\\') . DIRECTORY_SEPARATOR . $fileName;
            return is_file($filePath) ? json_decode((string) file_get_contents($filePath), true) : null;
        }

        if (is_file($sourcePath) && str_ends_with(strtolower($sourcePath), '.zip')) {
            $zip = new ZipArchive();
            if ($zip->open($sourcePath) === true) {
                $content = $zip->getFromName($fileName);
                $zip->close();
                return $content !== false ? json_decode($content, true) : null;
            }
        }

        return null;
    }

    /**
     * @return array{0: string, 1: bool}
     */
    private function resolveSourceDirectory(string $sourcePath): array
    {
        if (is_dir($sourcePath)) {
            return [rtrim($sourcePath, '/\\'), false];
        }

        if (!is_file($sourcePath)) {
            throw new \RuntimeException("No se encontró la ruta de origen: {$sourcePath}");
        }

        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pskloud_import_' . uniqid();
        if (!mkdir($tmpDir, 0755, true) && !is_dir($tmpDir)) {
            throw new \RuntimeException("No se pudo crear el directorio temporal: {$tmpDir}");
        }

        $zip = new ZipArchive();
        if ($zip->open($sourcePath) !== true) {
            throw new \RuntimeException("No se pudo abrir el archivo ZIP: {$sourcePath}");
        }
        $zip->extractTo($tmpDir);
        $zip->close();

        return [$tmpDir, true];
    }

    private function removeDirectory(string $dir): void
    {
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /**
     * Itera un archivo JSONL en streaming para mantener bajo consumo de memoria.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    private function readJsonl(string $workDir, string $name): \Generator
    {
        $path = $workDir . DIRECTORY_SEPARATOR . "{$name}.jsonl";
        if (!is_file($path)) {
            return;
        }

        $fh = fopen($path, 'rb');
        if ($fh === false) {
            return;
        }

        try {
            while (($line = fgets($fh)) !== false) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $decoded = json_decode($line, true);
                if (is_array($decoded)) {
                    yield $decoded;
                }
            }
        } finally {
            fclose($fh);
        }
    }

    private function resolveDefaultSellerId(int $preferredId): int
    {
        $exists = DB::table('users')->where('id', $preferredId)->exists();
        if ($exists) {
            return $preferredId;
        }
        return (int) (DB::table('users')->orderBy('id')->value('id') ?: $preferredId);
    }

    private function loadExchangeRates(string $workDir): void
    {
        $this->ratesByDate = [];
        foreach ($this->readJsonl($workDir, 'exchange_rates') as $row) {
            $date = (string) ($row['date'] ?? '');
            $rate = (float) ($row['rate'] ?? 0);
            if ($date !== '' && $rate > 0) {
                $this->ratesByDate[$date] = $rate;
            }
        }
        ksort($this->ratesByDate);
        $this->rateDates = array_keys($this->ratesByDate);
    }

    private function getRateForDate(string $date, float $fallback = 0.0): float
    {
        // PSKloud suele guardar factorcamb = 1 en ventas en Bs; solo usar fallback si es una tasa real (> 1)
        if ($fallback > 1.0) {
            return $fallback;
        }
        if (isset($this->ratesByDate[$date])) {
            return $this->ratesByDate[$date];
        }
        // Buscar la última tasa conocida <= $date
        $best = 0.0;
        foreach ($this->rateDates as $d) {
            if ($d <= $date) {
                $best = $this->ratesByDate[$d];
            } else {
                break;
            }
        }
        return $best > 0 ? $best : 1.0;
    }

    private function importExchangeRates(string $workDir, bool $dryRun, callable $log): int
    {
        $latest = null;
        foreach ($this->ratesByDate as $date => $rate) {
            $latest = ['date' => $date, 'rate' => $rate];
        }

        if ($latest === null) {
            return 0;
        }

        $log("Tasa USD más reciente en paquete: {$latest['rate']} ({$latest['date']})");
        if (!$dryRun && Schema::hasTable('exchange_rates')) {
            $exists = DB::table('exchange_rates')
                ->where('currency_code', 'BS')
                ->exists();
            if (!$exists) {
                DB::table('exchange_rates')->insert([
                    'currency_code' => 'BS',
                    'rate' => $latest['rate'],
                    'source' => 'PSKloud',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        return count($this->ratesByDate);
    }

    /**
     * @param array<string, int|float|string> $stats
     * @return array<string, int>
     */
    private function importCategories(string $workDir, bool $dryRun, array &$stats, callable $log): array
    {
        $map = [];
        $existing = Category::query()->pluck('id', 'name')
            ->mapWithKeys(fn ($id, $name) => [mb_strtoupper(trim((string) $name)) => (int) $id])
            ->all();

        $hasType = Schema::hasColumn('categories', 'type');

        foreach ($this->readJsonl($workDir, 'categories') as $row) {
            $code = trim((string) ($row['code'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            if ($code === '' || $name === '') {
                continue;
            }

            $key = mb_strtoupper($name);
            if (isset($existing[$key])) {
                $map[$code] = $existing[$key];
            } elseif ($dryRun) {
                $map[$code] = 0;
            } else {
                $payload = [
                    'name' => $name,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
                if ($hasType) {
                    $payload['type'] = 'inventory';
                }
                $id = (int) DB::table('categories')->insertGetId($payload);
                $existing[$key] = $id;
                $map[$code] = $id;
            }
            $stats['categories']++;
        }

        $log("Categorías procesadas: {$stats['categories']}");
        return $map;
    }

    /**
     * @param array<string, int|float|string> $stats
     * @return array<string, int>
     */
    private function importSuppliers(string $workDir, bool $syncMaster, bool $dryRun, array &$stats, callable $log): array
    {
        $map = [];
        $byRif = [];
        $existingIds = [];
        foreach (Supplier::withTrashed()->select(['id', 'rif'])->get() as $sup) {
            $existingIds[(int) $sup->id] = true;
            $norm = $this->normalizeId((string) $sup->rif);
            if ($norm !== '') {
                $byRif[$norm] = (int) $sup->id;
            }
        }

        foreach ($this->readJsonl($workDir, 'suppliers') as $row) {
            $code = trim((string) ($row['code'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            $rif = trim((string) ($row['rif'] ?? $code));
            if ($code === '' || $name === '') {
                continue;
            }

            $normRif = $this->normalizeId($rif);
            $normCode = $this->normalizeId($code);
            $id = $byRif[$normRif] ?? $byRif[$normCode] ?? null;

            // Homologar o registrar en el Catálogo Maestro por RIF para conservar el ID oficial
            $masterId = null;
            if ($syncMaster && $rif !== '') {
                try {
                    $masterSup = $this->masterClient->findMasterSupplierByRif($rif);
                    if ($masterSup && !empty($masterSup['id'])) {
                        $masterId = (int) $masterSup['id'];
                        $stats['suppliers_matched_master']++;
                    } elseif (!$dryRun) {
                        $createdMaster = $this->masterClient->registerSupplierInMaster([
                            'name' => mb_substr($name, 0, 255),
                            'social_reason' => mb_substr($name, 0, 255),
                            'rif' => mb_substr($rif, 0, 50),
                            'sales_phone' => mb_substr((string) ($row['phone'] ?? ''), 0, 50) ?: null,
                            'payment_email' => mb_substr((string) ($row['email'] ?? ''), 0, 150) ?: null,
                            'address' => mb_substr((string) ($row['address'] ?? ''), 0, 255) ?: null,
                        ]);
                        if ($createdMaster && !empty($createdMaster['id'])) {
                            $masterId = (int) $createdMaster['id'];
                            $stats['suppliers_registered_master']++;
                        }
                    } else {
                        $stats['suppliers_registered_master']++;
                    }
                } catch (\Throwable) {
                    // Continuar localmente si el Master no está disponible
                }
            }

            if ($id === null) {
                if (!$dryRun) {
                    $payload = [
                        'name' => mb_substr($name, 0, 255),
                        'social_reason' => mb_substr($name, 0, 255),
                        'rif' => mb_substr($rif, 0, 50),
                        'sales_phone' => mb_substr((string) ($row['phone'] ?? ''), 0, 50) ?: null,
                        'payment_email' => mb_substr((string) ($row['email'] ?? ''), 0, 150) ?: null,
                        'address' => mb_substr((string) ($row['address'] ?? ''), 0, 255) ?: null,
                        'credit_days' => max(0, (int) ($row['credit_days'] ?? 0)),
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                    if ($masterId !== null) {
                        // Siempre prevalece el ID oficial del Catálogo Maestro
                        $id = $masterId;
                        if (isset($existingIds[$masterId])) {
                            unset($payload['created_at']);
                            DB::table('suppliers')->where('id', $masterId)->update($payload);
                        } else {
                            $payload['id'] = $masterId;
                            DB::table('suppliers')->insert($payload);
                        }
                    } else {
                        $id = (int) DB::table('suppliers')->insertGetId($payload);
                    }
                    $existingIds[$id] = true;
                } else {
                    $id = $masterId ?? 0;
                }
                if ($normRif !== '') {
                    $byRif[$normRif] = $id;
                }
            }

            $map[$code] = $id;
            if ($normRif !== '') {
                $map[$normRif] = $id;
            }
            $stats['suppliers']++;
        }

        $log("Proveedores procesados: {$stats['suppliers']} (Master match: {$stats['suppliers_matched_master']}, nuevos en Master: {$stats['suppliers_registered_master']})");
        return $map;
    }

    /**
     * @param array<string, int|float|string> $stats
     * @return array<string, int>
     */
    private function importClients(string $workDir, bool $dryRun, array &$stats, callable $log): array
    {
        $map = [];
        $byIdNum = [];
        foreach (Client::withTrashed()->select(['id', 'identification', 'identification_type'])->get() as $cli) {
            $norm = $this->normalizeId((string) $cli->identification);
            if ($norm !== '') {
                $byIdNum[$norm] = (int) $cli->id;
            }
        }

        // Asegurar cliente genérico de respaldo
        $genericId = $byIdNum['00000000'] ?? $byIdNum['0'] ?? null;
        if ($genericId === null) {
            $genericRow = DB::table('clients')->orderBy('id')->value('id');
            if ($genericRow !== null) {
                $genericId = (int) $genericRow;
            } elseif (!$dryRun) {
                $genericId = (int) DB::table('clients')->insertGetId([
                    'identification_type' => 'V-',
                    'identification' => '00000000',
                    'name' => 'CLIENTE FINAL',
                    'client_type' => Client::CLIENT_TYPE_NUEVO,
                    'status' => 1,
                    'balance' => 0.0,
                    'is_spe' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $genericId = 1;
            }
        }
        $map['__GENERIC__'] = $genericId;

        foreach ($this->readJsonl($workDir, 'clients') as $row) {
            $code = trim((string) ($row['code'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            $rif = trim((string) ($row['rif'] ?? $code));
            if ($code === '' || $name === '') {
                continue;
            }

            [$idType, $idNum] = $this->splitIdentification($rif);
            $norm = $this->normalizeId($idNum);

            // Descartar identificaciones basura (ej. '.', '?', '-', vacío) y mapearlas al cliente genérico
            if ($norm === '' || $norm === '0') {
                $map[$code] = $genericId;
                $stats['clients']++;
                continue;
            }

            $id = $byIdNum[$norm] ?? null;

            if ($id === null) {
                if (!$dryRun) {
                    try {
                        $id = (int) DB::table('clients')->insertGetId([
                            'identification_type' => $idType,
                            'identification' => mb_substr($idNum, 0, 50),
                            'name' => mb_substr($name, 0, 255),
                            'address' => mb_substr((string) ($row['address'] ?? ''), 0, 255) ?: null,
                            'phone' => mb_substr((string) ($row['phone'] ?? ''), 0, 50) ?: null,
                            'email' => mb_substr((string) ($row['email'] ?? ''), 0, 150) ?: null,
                            'client_type' => Client::CLIENT_TYPE_NUEVO,
                            'status' => ($row['is_active'] ?? true) ? 1 : 0,
                            'balance' => 0.0,
                            'is_spe' => false,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    } catch (\Illuminate\Database\QueryException $e) {
                        if (($e->errorInfo[1] ?? null) === 1062) {
                            $id = (int) (DB::table('clients')->where('identification', mb_substr($idNum, 0, 50))->value('id') ?: $genericId);
                        } else {
                            throw $e;
                        }
                    }
                } else {
                    $id = 0;
                }
                if ($norm !== '') {
                    $byIdNum[$norm] = $id;
                }
            }

            $map[$code] = $id;
            if ($norm !== '') {
                $map[$norm] = $id;
            }
            $stats['clients']++;
        }

        $log("Clientes procesados: {$stats['clients']}");
        return $map;
    }

    /**
     * @param array<string, int> $categoryMap
     * @param array<string, int|float|string> $stats
     * @return array<string, int>
     */
    private function importProductsAndLots(
        string $workDir,
        array $categoryMap,
        bool $syncMaster,
        bool $dryRun,
        array &$stats,
        callable $log
    ): array {
        $map = [];
        $existingByBarcode = [];
        $existingIds = [];
        foreach (Product::withoutGlobalScope('not_pending')->withTrashed()->select(['id', 'barcode'])->get() as $prod) {
            $existingIds[(int) $prod->id] = true;
            $bc = trim((string) $prod->barcode);
            if ($bc !== '') {
                $existingByBarcode[$bc] = (int) $prod->id;
            }
        }
        $productsWithLots = DB::table('product_lots')
            ->distinct()
            ->pluck('product_id')
            ->flip()
            ->all();

        // Pre-cargar filas para consulta bulk contra el Catálogo Maestro
        $rows = [];
        $barcodes = [];
        foreach ($this->readJsonl($workDir, 'products') as $row) {
            $code = trim((string) ($row['code'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            if ($code === '' || $name === '') {
                continue;
            }
            $barcode = trim((string) ($row['barcode'] ?? $code));
            $rows[] = $row;
            if ($barcode !== '') {
                $barcodes[] = $barcode;
            }
        }

        $masterMap = [];
        if ($syncMaster && !empty($barcodes)) {
            $uniqueBarcodes = array_values(array_unique($barcodes));
            foreach (array_chunk($uniqueBarcodes, 500) as $bcChunk) {
                try {
                    $found = $this->masterClient->lookupBulk($bcChunk);
                    if (is_array($found)) {
                        foreach ($found as $bcKey => $masterItem) {
                            $masterMap[(string) $bcKey] = $masterItem;
                        }
                    }
                } catch (\Throwable) {
                    // Continuar si falla la consulta en bloque
                }
            }
        }

        $lotsToInsert = [];
        $now = now();
        $productColumns = array_flip(Schema::getColumnListing('products'));
        $masterLabsCache = [];
        $masterCatsCache = [];
        $masterOriginsCache = [];
        $masterGroupsCache = [];

        foreach ($rows as $row) {
            $code = trim((string) ($row['code'] ?? ''));
            $barcode = trim((string) ($row['barcode'] ?? $code));
            $rawName = trim((string) ($row['name'] ?? ''));
            $rawLab = isset($row['laboratory']) && is_string($row['laboratory']) ? trim($row['laboratory']) : null;
            // Aplicar normalización canónica determinista sobre el nombre del paquete
            $name = $this->nameStandardizer->normalizeDeterministic($rawName, $rawLab);
            if ($name === '') {
                $name = $rawName;
            }

            $costUsd = max(0.0, round((float) ($row['cost_usd'] ?? 0), 4));
            $priceUsd = max(0.0, round((float) ($row['price_usd'] ?? 0), 4));
            $stock = max(0.0, round((float) ($row['stock'] ?? 0), 4));
            $categoryId = $categoryMap[trim((string) ($row['category_code'] ?? ''))] ?? null;
            if ($categoryId === 0) {
                $categoryId = null;
            }

            // 1. Homologar contra el Catálogo Maestro; si no existe el barcode, registrarlo en el Master para obtener su ID oficial
            $masterProduct = $masterMap[$barcode] ?? $masterMap[$code] ?? null;
            if ($syncMaster) {
                if ($masterProduct && !empty($masterProduct['id'])) {
                    $stats['products_matched_master']++;
                } elseif (!$dryRun) {
                    try {
                        $createdMaster = $this->masterClient->registerProductInMaster([
                            'name' => mb_substr($name, 0, 255),
                            'barcode' => mb_substr($barcode, 0, 100),
                            'unit_cost' => $costUsd,
                            'sale_price' => $priceUsd > 0 ? $priceUsd : $costUsd,
                            'unit_of_measure' => 'UND',
                        ]);
                        if ($createdMaster && !empty($createdMaster['id'])) {
                            $masterProduct = $createdMaster;
                            $masterMap[$barcode] = $createdMaster;
                            $stats['products_registered_master']++;
                        }
                    } catch (\Throwable) {
                        // Si el Master falla en un registro puntual, continuar con ID local
                    }
                } else {
                    $stats['products_registered_master']++;
                }
            }

            $masterId = ($masterProduct && !empty($masterProduct['id'])) ? (int) $masterProduct['id'] : null;
            $productId = $existingByBarcode[$barcode] ?? $existingByBarcode[$code] ?? null;

            // Resolver metadatos y catálogos oficiales desde el Master si está disponible
            $finalName = $name;
            $masterMeta = [];
            if (is_array($masterProduct) && !empty($masterProduct['id'])) {
                if (!empty($masterProduct['name'])) {
                    $finalName = trim((string) $masterProduct['name']);
                }
                $masterLabId = !$dryRun
                    ? $this->ensureMasterCatalogRow('laboratories', isset($masterProduct['laboratory_id']) ? (int) $masterProduct['laboratory_id'] : null, $masterProduct['laboratory_name'] ?? null, $masterLabsCache)
                    : (isset($masterProduct['laboratory_id']) ? (int) $masterProduct['laboratory_id'] : null);
                $masterCatId = !$dryRun
                    ? $this->ensureMasterCatalogRow('categories', isset($masterProduct['category_id']) ? (int) $masterProduct['category_id'] : null, $masterProduct['category_name'] ?? null, $masterCatsCache)
                    : (isset($masterProduct['category_id']) ? (int) $masterProduct['category_id'] : null);
                $masterOrigId = !$dryRun
                    ? $this->ensureMasterCatalogRow('origins', isset($masterProduct['origin_id']) ? (int) $masterProduct['origin_id'] : null, $masterProduct['origin_name'] ?? null, $masterOriginsCache)
                    : (isset($masterProduct['origin_id']) ? (int) $masterProduct['origin_id'] : null);
                $masterGroupId = !$dryRun
                    ? $this->ensureMasterCatalogRow('groups_products', isset($masterProduct['group_id']) ? (int) $masterProduct['group_id'] : null, $masterProduct['group_name'] ?? null, $masterGroupsCache)
                    : (isset($masterProduct['group_id']) ? (int) $masterProduct['group_id'] : null);

                if ($masterCatId !== null) {
                    $categoryId = $masterCatId;
                }
                if ($masterLabId !== null) {
                    $masterMeta['laboratory_id'] = $masterLabId;
                }
                if ($masterOrigId !== null) {
                    $masterMeta['origin_id'] = $masterOrigId;
                }
                if ($masterGroupId !== null) {
                    $masterMeta['group_id'] = $masterGroupId;
                }
                foreach (['active_ingredient', 'description', 'presentation', 'unit_of_measure', 'photo_url'] as $metaCol) {
                    if (array_key_exists($metaCol, $masterProduct) && $masterProduct[$metaCol] !== null && $masterProduct[$metaCol] !== '') {
                        $masterMeta[$metaCol] = $masterProduct[$metaCol];
                    }
                }
                if (array_key_exists('psychotropic', $masterProduct)) {
                    $masterMeta['psychotropic'] = (bool) $masterProduct['psychotropic'];
                }
                if (array_key_exists('iva', $masterProduct) && $masterProduct['iva'] !== null) {
                    $masterMeta['iva'] = (float) $masterProduct['iva'];
                }
            }

            // Completar metadatos locales desde el paquete si el Catálogo Maestro no los aportó
            if (empty($masterMeta['active_ingredient']) && !empty($row['active_ingredient'])) {
                $normalizedIng = $this->nameStandardizer->normalizeActiveIngredient((string) $row['active_ingredient']);
                if ($normalizedIng !== null) {
                    $masterMeta['active_ingredient'] = $normalizedIng;
                }
            }
            if (empty($masterMeta['unit_of_measure']) && !empty($row['unit_of_measure'])) {
                $masterMeta['unit_of_measure'] = mb_substr(trim((string) $row['unit_of_measure']), 0, 50);
            }

            if ($productId !== null) {
                if (!$dryRun) {
                    $updatePayload = array_merge($masterMeta, [
                        'name' => mb_substr($finalName, 0, 255),
                        'category_id' => $categoryId,
                        'unit_cost' => $costUsd > 0 ? $costUsd : DB::raw('unit_cost'),
                        'sale_price' => $priceUsd > 0 ? $priceUsd : DB::raw('sale_price'),
                        'stock' => $stock,
                        'lotification_completed' => $stock > 0,
                        'is_active' => (bool) ($row['is_active'] ?? true),
                        'updated_at' => $now,
                    ]);
                    $updatePayload = array_intersect_key($updatePayload, $productColumns);
                    DB::table('products')->where('id', $productId)->update($updatePayload);
                    // Crear lotes iniciales si el producto aún no tiene ningún lote registrado
                    if ($stock > 0 && !isset($productsWithLots[$productId])) {
                        foreach ($this->buildProductLotRows($productId, $row, $stock, $costUsd, $now) as $lotRow) {
                            $lotsToInsert[] = $lotRow;
                        }
                        $productsWithLots[$productId] = true;
                    }
                }
                $stats['products_updated']++;
            } else {
                if (!$dryRun) {
                    $payload = array_merge($masterMeta, [
                        'name' => mb_substr($finalName, 0, 255),
                        'barcode' => mb_substr($barcode, 0, 100),
                        'category_id' => $categoryId,
                        'unit_cost' => $costUsd,
                        'sale_price' => $priceUsd,
                        'stock' => $stock,
                        'is_active' => (bool) ($row['is_active'] ?? true),
                        'is_pending_approval' => false,
                        'lotification_completed' => $stock > 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $payload = array_intersect_key($payload, $productColumns);

                    if ($masterId !== null) {
                        // Siempre prevalece el ID oficial del Catálogo Maestro
                        $productId = $masterId;
                        if (isset($existingIds[$masterId])) {
                            unset($payload['created_at']);
                            DB::table('products')->where('id', $masterId)->update($payload);
                        } else {
                            $payload['id'] = $masterId;
                            DB::table('products')->insert($payload);
                        }
                    } else {
                        $productId = (int) DB::table('products')->insertGetId($payload);
                    }
                    $existingIds[$productId] = true;

                    if ($stock > 0) {
                        foreach ($this->buildProductLotRows($productId, $row, $stock, $costUsd, $now) as $lotRow) {
                            $lotsToInsert[] = $lotRow;
                        }
                    }
                } else {
                    $productId = $masterId ?? 0;
                    if ($stock > 0) {
                        $lotsCount = (isset($row['lots']) && is_array($row['lots']) && !empty($row['lots']))
                            ? count($row['lots'])
                            : 1;
                        $stats['lots_created'] += $lotsCount;
                    }
                }
                $existingByBarcode[$barcode] = $productId;
                $stats['products_created']++;
            }

            $map[$code] = $productId;
            $map[$barcode] = $productId;
        }

        if (!$dryRun && !empty($lotsToInsert)) {
            foreach (array_chunk($lotsToInsert, 500) as $chunk) {
                DB::table('product_lots')->insert($chunk);
                $stats['lots_created'] += count($chunk);
            }
        }

        $log("Productos -> creados: {$stats['products_created']}, actualizados: {$stats['products_updated']}, Master match: {$stats['products_matched_master']}, nuevos en Master: {$stats['products_registered_master']}, lotes: {$stats['lots_created']}");
        return $map;
    }

    /**
     * @param array<string, int> $supplierMap
     * @param array<string, int|float|string> $stats
     */
    private function importInvoices(
        string $workDir,
        array $supplierMap,
        int $sellerId,
        bool $dryRun,
        array &$stats,
        callable $log
    ): void {
        $existing = DB::table('invoices')
            ->select(['supplier_id', 'invoice_number'])
            ->get()
            ->mapWithKeys(fn ($r) => [$r->supplier_id . ':' . trim((string) $r->invoice_number) => true])
            ->all();

        $batch = [];
        $now = now();

        foreach ($this->readJsonl($workDir, 'invoices') as $row) {
            $supCode = trim((string) ($row['supplier_code'] ?? ''));
            $supRif = $this->normalizeId((string) ($row['supplier_rif'] ?? ''));
            $supplierId = $supplierMap[$supCode] ?? $supplierMap[$supRif] ?? null;
            if ($supplierId === null) {
                continue;
            }

            $invNumber = trim((string) ($row['invoice_number'] ?? ''));
            if ($invNumber === '' || isset($existing[$supplierId . ':' . $invNumber])) {
                continue;
            }

            $issuedDate = (string) ($row['issued_date'] ?? '2026-01-01');
            $rate = $this->getRateForDate($issuedDate, (float) ($row['exchange_rate'] ?? 0));
            $total = (float) ($row['total_amount'] ?? 0);
            $totalUsd = (float) ($row['total_usd'] ?? 0);
            if ($totalUsd <= 0 && $total > 0 && $rate > 0) {
                $totalUsd = round($total / $rate, 2);
            }

            $batch[] = [
                'supplier_id' => $supplierId,
                'invoice_number' => mb_substr($invNumber, 0, 100),
                'control_number' => mb_substr((string) ($row['control_number'] ?? $invNumber), 0, 100),
                'created_invoice_date' => $issuedDate,
                'received_date' => (string) ($row['received_date'] ?? $issuedDate),
                'exp_date' => (string) ($row['due_date'] ?? $issuedDate),
                'payment_date' => !empty($row['is_paid']) ? ($row['payment_date'] ?? $issuedDate) : null,
                'currency' => 'BS',
                'is_fiscal' => true,
                'exempt_amount' => round((float) ($row['exempt_amount'] ?? 0), 2),
                'taxable_base' => round((float) ($row['taxable_base'] ?? 0), 2),
                'tax_amount' => round((float) ($row['tax_amount'] ?? 0), 2),
                'total_amount' => round($total, 2),
                'net_payable_amount' => round($total, 2),
                'exchange_rate' => round($rate, 4),
                'total_usd' => round($totalUsd, 2),
                'status' => 'loaded',
                'status_payment' => !empty($row['is_paid']) ? 1 : 0,
                'uploaded_by' => $sellerId,
                'registered_by' => $sellerId,
                'loaded_by' => $sellerId,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $existing[$supplierId . ':' . $invNumber] = true;
            $stats['invoices_created']++;
        }

        if (!$dryRun && !empty($batch)) {
            foreach (array_chunk($batch, 500) as $chunk) {
                DB::table('invoices')->insert($chunk);
            }
        }

        $log("Facturas de compra 2026+ creadas: {$stats['invoices_created']}");
    }

    /**
     * @param array<string, int|float|string> $stats
     * @return array<string, int>
     */
    private function importCashClosings(
        string $workDir,
        int $sellerId,
        bool $dryRun,
        array &$stats,
        callable $log
    ): array {
        $map = [];
        $now = now();

        foreach ($this->readJsonl($workDir, 'cash_closings') as $row) {
            $date = (string) ($row['date'] ?? '');
            if ($date === '') {
                continue;
            }
            $rate = $this->getRateForDate($date);
            $totalBs = (float) ($row['total_bs'] ?? 0);
            $totalUsd = $rate > 0 ? round($totalBs / $rate, 2) : 0.0;
            $cashBs = round((float) ($row['cash_bs'] ?? 0), 2);
            $cardCreditBs = round((float) ($row['card_credit_bs'] ?? 0), 2);
            $cardDebitBs = round((float) ($row['card_debit_bs'] ?? 0), 2);
            $otherBs = round((float) ($row['other_bs'] ?? 0) + (float) ($row['check_bs'] ?? 0), 2);

            if (!$dryRun) {
                $id = (int) DB::table('cash_closing')->insertGetId([
                    'seller_id' => $sellerId,
                    'closing_date' => $date,
                    'status' => CashClosing::CLOSED,
                    'total_sales' => (int) ($row['receipts'] ?? 0),
                    'total_bs' => round($totalBs, 2),
                    'total_usd' => $totalUsd,
                    'bs_cash' => $cashBs,
                    'bs_card_credit' => $cardCreditBs,
                    'bs_card_debito' => $cardDebitBs,
                    'bs_transfer' => $otherBs,
                    'bs_delivered' => $cashBs,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $id = 0;
            }

            if (!isset($map[$date])) {
                $map[$date] = $id;
            }
            $stats['cash_closings_created']++;
        }

        $log("Cierres de caja diarios 2026+ creados: {$stats['cash_closings_created']}");
        return $map;
    }

    /**
     * @param array<string, int> $clientMap
     * @param array<string, int> $closingMap
     * @param array<string, int|float|string> $stats
     * @return array<string, int> Mapa docKey => order_id
     */
    private function importOrders(
        string $workDir,
        array $clientMap,
        int $genericClientId,
        array $closingMap,
        int $sellerId,
        int $chunkSize,
        bool $dryRun,
        array &$stats,
        callable $log
    ): array {
        $orderMap = [];
        $batch = [];
        $batchKeys = [];
        $now = now();

        $flush = function () use (&$batch, &$batchKeys, &$orderMap, $dryRun): void {
            if (empty($batch)) {
                return;
            }
            if (!$dryRun) {
                $firstId = (int) DB::table('orders')->insertGetId($batch[0]);
                $orderMap[$batchKeys[0]] = $firstId;
                $rest = array_slice($batch, 1);
                if (!empty($rest)) {
                    DB::table('orders')->insert($rest);
                    $inserted = DB::table('orders')
                        ->where('id', '>=', $firstId)
                        ->orderBy('id')
                        ->limit(count($batch))
                        ->pluck('id')
                        ->all();
                    foreach ($batchKeys as $idx => $k) {
                        if (isset($inserted[$idx])) {
                            $orderMap[$k] = (int) $inserted[$idx];
                        }
                    }
                }
            } else {
                foreach ($batchKeys as $k) {
                    $orderMap[$k] = 0;
                }
            }
            $batch = [];
            $batchKeys = [];
        };

        foreach ($this->readJsonl($workDir, 'orders') as $row) {
            $docKey = ($row['doc_type'] ?? 'FAC') . ':' . ($row['doc'] ?? '');
            $date = (string) ($row['date'] ?? '2026-01-01');
            $orderDate = (string) ($row['order_date'] ?? "{$date} 00:00:00");
            $rate = $this->getRateForDate($date, (float) ($row['exchange_rate'] ?? 0));

            $totalBs = $this->sanitizeAmount((float) ($row['total_bs'] ?? 0));
            $costBs = $this->sanitizeAmount((float) ($row['cost_bs'] ?? 0));
            $taxableBaseBs = $this->sanitizeAmount((float) ($row['taxable_base_bs'] ?? 0));
            $changeBs = $this->sanitizeAmount((float) ($row['change_bs'] ?? 0), 9999999.99);
            $totalUsd = $rate > 0 ? $this->sanitizeAmount($totalBs / $rate) : 0.0;

            $cliCode = trim((string) ($row['client_code'] ?? ''));
            $cliRif = $this->normalizeId((string) ($row['client_rif'] ?? ''));
            $clientId = $clientMap[$cliCode] ?? $clientMap[$cliRif] ?? $genericClientId;
            if ($clientId === 0) {
                $clientId = $genericClientId;
            }

            $closingId = $closingMap[$date] ?? null;
            if ($closingId === 0) {
                $closingId = null;
            }

            $pay = $row['pay'] ?? null;
            $paymentMethods = is_array($pay) ? [
                ['method' => 'BS_CASH', 'amount' => round((float) ($pay['cash'] ?? 0), 2)],
                ['method' => 'BS_CARD_DEBIT', 'amount' => round((float) ($pay['card_debit'] ?? 0), 2)],
                ['method' => 'BS_CARD_CREDIT', 'amount' => round((float) ($pay['card_credit'] ?? 0), 2)],
                ['method' => 'BS_OTHER', 'amount' => round((float) (($pay['check'] ?? 0) + ($pay['other'] ?? 0)), 2)],
            ] : [['method' => 'BS_CASH', 'amount' => $totalBs]];

            $batch[] = [
                'client_id' => $clientId,
                'seller_id' => $sellerId,
                'cash_closing_id' => $closingId,
                'total_amount' => $totalBs,
                'money_returns' => $changeBs,
                'currency' => 'BS',
                'total_cost' => $costBs,
                'taxable_base' => $taxableBaseBs,
                'order_date' => $this->sanitizeDateTime($orderDate),
                'status' => ($row['status'] ?? 'Completed') === 'Cancelled' ? Order::CANCELLED : Order::COMPLETED,
                'has_multiple_currencies' => false,
                'payment_methods' => json_encode($paymentMethods, JSON_UNESCAPED_UNICODE),
                'usd_conversion' => round($rate, 4),
                'total_amount_usd' => $totalUsd,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $batchKeys[] = $docKey;
            $stats['orders_created']++;

            if (count($batch) >= $chunkSize) {
                $flush();
            }
        }

        $flush();
        $log("Órdenes de venta 2026+ creadas: {$stats['orders_created']}");
        return $orderMap;
    }

    /**
     * @param array<string, int> $orderMap
     * @param array<string, int> $productMap
     * @param array<string, int|float|string> $stats
     */
    private function importOrderDetails(
        string $workDir,
        array $orderMap,
        array $productMap,
        int $chunkSize,
        bool $dryRun,
        array &$stats,
        callable $log
    ): void {
        $batch = [];
        $now = now();

        foreach ($this->readJsonl($workDir, 'order_details') as $row) {
            $docKey = ($row['doc_type'] ?? 'FAC') . ':' . ($row['doc'] ?? '');
            $code = trim((string) ($row['code'] ?? ''));

            if (!isset($orderMap[$docKey]) || !isset($productMap[$code])) {
                $stats['order_details_skipped']++;
                continue;
            }

            $qty = (float) ($row['qty'] ?? 0);
            if ($qty <= 0) {
                $stats['order_details_skipped']++;
                continue;
            }

            $priceBs = round((float) ($row['unit_price_bs'] ?? 0), 4);
            $costBs = round((float) ($row['unit_cost_bs'] ?? 0), 4);

            $batch[] = [
                'order_id' => $orderMap[$docKey],
                'product_id' => $productMap[$code],
                'product_type' => 'normal',
                'quantity' => $qty,
                'price' => $priceBs,
                'price_bs' => $priceBs,
                'unit_cost' => $costBs,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $stats['order_details_created']++;

            if (count($batch) >= $chunkSize) {
                if (!$dryRun) {
                    DB::table('order_details')->insert($batch);
                }
                $batch = [];
            }
        }

        if (!$dryRun && !empty($batch)) {
            DB::table('order_details')->insert($batch);
        }

        $log("Renglones de venta creados: {$stats['order_details_created']} (omitidos: {$stats['order_details_skipped']})");
    }

    private function normalizeId(string $value): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($value))) ?? '';
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitIdentification(string $raw): array
    {
        $clean = strtoupper(trim($raw));
        // Tipos permitidos por el ENUM de clients.identification_type: V-, J-, G-, E- (P/pasaporte -> E-)
        foreach (['V', 'J', 'G', 'E', 'P'] as $prefix) {
            $mappedType = $prefix === 'P' ? Client::IDENTIFICATION_TYPE_EXTRANJERO : $prefix . '-';
            if (str_starts_with($clean, $prefix . '-')) {
                return [$mappedType, substr($clean, 2)];
            }
            if (str_starts_with($clean, $prefix) && strlen($clean) > 1 && ctype_digit($clean[1])) {
                return [$mappedType, substr($clean, 1)];
            }
        }
        return [Client::IDENTIFICATION_TYPE_VENEZOLANO, ltrim($clean, '-') ?: '00000000'];
    }

    private function sanitizeDateTime(string $value): string
    {
        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return '2026-01-01 00:00:00';
        }
    }

    private function sanitizeAmount(float $value, float $max = 99999999.99): float
    {
        if (!is_finite($value) || $value < 0 || $value > $max) {
            return 0.0;
        }
        return round($value, 2);
    }

    /**
     * Construye las filas de product_lots desde los lotes explícitos del paquete o el lote inicial por defecto.
     *
     * @param array<string, mixed> $row
     * @return array<int, array<string, mixed>>
     */
    private function buildProductLotRows(int $productId, array $row, float $stock, float $costUsd, Carbon $now): array
    {
        $explicitLots = $row['lots'] ?? null;
        if (is_array($explicitLots) && !empty($explicitLots)) {
            $rows = [];
            foreach ($explicitLots as $lot) {
                if (!is_array($lot)) {
                    continue;
                }
                $qty = max(0.0, round((float) ($lot['quantity'] ?? 0), 4));
                if ($qty <= 0) {
                    continue;
                }
                $lotNum = trim((string) ($lot['lot_number'] ?? ''));
                if ($lotNum === '' || $lotNum === '-' || $lotNum === '.') {
                    $lotNum = 'SIN-LOTE';
                }
                $expDate = trim((string) ($lot['expiration_date'] ?? ''));
                $expDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $expDate) ? $expDate : null;
                $lotCost = max(0.0, round((float) ($lot['unit_cost'] ?? $costUsd), 4));

                $rows[] = [
                    'product_id' => $productId,
                    'lot_number' => mb_substr($lotNum, 0, 100),
                    'expiration_date' => $expDate,
                    'quantity' => $qty,
                    'status' => \App\Enums\ProductLotStatusEnum::AVAILABLE->value,
                    'unit_cost' => $lotCost,
                    'amount_usd' => round($lotCost * $qty, 2),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            if (!empty($rows)) {
                return $rows;
            }
        }

        return [[
            'product_id' => $productId,
            'lot_number' => 'PSK-INICIAL',
            'expiration_date' => null,
            'quantity' => $stock,
            'status' => \App\Enums\ProductLotStatusEnum::AVAILABLE->value,
            'unit_cost' => $costUsd,
            'amount_usd' => round($costUsd * $stock, 2),
            'created_at' => $now,
            'updated_at' => $now,
        ]];
    }

    /**
     * Asegura que una entidad auxiliar del Master (laboratories, categories, origins) exista localmente con su ID oficial.
     *
     * @param array<int, bool> $cache
     */
    private function ensureMasterCatalogRow(string $table, ?int $id, ?string $name, array &$cache): ?int
    {
        if ($id === null || $id <= 0 || empty($name) || !Schema::hasTable($table)) {
            return null;
        }
        if (isset($cache[$id])) {
            return $id;
        }
        $now = now();
        $exists = DB::table($table)->where('id', $id)->exists();
        if (!$exists) {
            $payload = [
                'id' => $id,
                'name' => mb_substr(trim($name), 0, 255),
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if ($table === 'categories' && Schema::hasColumn('categories', 'type')) {
                $payload['type'] = 'inventory';
            }
            DB::table($table)->insert($payload);
        }
        $cache[$id] = true;
        return $id;
    }
}
