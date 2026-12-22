<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Models\Product;
use App\Models\ProductSupplier;
use App\Models\Supplier;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DemoProductSupplierSyncService
{
    /**
     * Verifica si el contexto actual corresponde al tenant Demo.
     */
    public function isDemoContext(?string $host = null): bool
    {
        if (!tenancy()->initialized || !tenant()) {
            return false;
        }

        $tenant = tenant();
        $tenantId = strtolower((string) $tenant->getTenantKey());

        if ($tenantId === 'demo') {
            return true;
        }

        if ($host && str_starts_with(strtolower($host), 'demo.')) {
            return true;
        }

        if (method_exists($tenant, 'domains')) {
            return $tenant->domains()
                ->where('domain', 'like', 'demo.%')
                ->exists();
        }

        return false;
    }

    /**
     * Sincroniza en el tenant Demo la lista más reciente de product_suppliers de cada proveedor
     * consultando directamente las bases de datos de los demás tenants.
     *
     * @return array{suppliers_synced: int, products_synced: int, matched_products: int}
     */
    public function syncLatestFromTenants(): array
    {
        $demoTenant = tenant();
        if (!$demoTenant) {
            throw new \RuntimeException('No hay un tenant activo inicializado.');
        }

        $demoTenantId = (string) $demoTenant->getTenantKey();
        $otherTenants = Tenant::query()
            ->where('id', '!=', $demoTenantId)
            ->get();

        // 1. Identificar qué tenant tiene la lista más reciente por cada proveedor
        $bestSources = [];

        foreach ($otherTenants as $sourceTenant) {
            $sourceTenant->run(function () use ($sourceTenant, &$bestSources) {
                if (!Schema::hasTable('suppliers') || !Schema::hasTable('product_suppliers')) {
                    return;
                }

                $stats = DB::table('product_suppliers as ps')
                    ->join('suppliers as s', 's.id', '=', 'ps.supplier_id')
                    ->whereNull('s.deleted_at')
                    ->whereNull('ps.deleted_at')
                    ->where('s.is_active', true)
                    ->where('ps.is_active', true)
                    ->whereNotNull('ps.connection_date')
                    ->groupBy('s.id', 's.name', 's.social_reason', 's.rif', 's.type', 's.credit_days', 's.comparator_discount_mode')
                    ->select([
                        's.id as supplier_id',
                        's.name',
                        's.social_reason',
                        's.rif',
                        's.type',
                        's.credit_days',
                        's.comparator_discount_mode',
                        DB::raw('MAX(ps.connection_date) as latest_date'),
                        DB::raw('COUNT(ps.id) as total_rows'),
                    ])
                    ->get();

                foreach ($stats as $row) {
                    if ((int) $row->total_rows <= 0) {
                        continue;
                    }

                    $key = $this->normalizeSupplierKey($row->rif, $row->name);
                    if ($key === '') {
                        continue;
                    }

                    $latestDate = (string) $row->latest_date;

                    if (!isset($bestSources[$key]) || $latestDate > $bestSources[$key]['latest_date']) {
                        $bestSources[$key] = [
                            'tenant' => $sourceTenant,
                            'supplier_id' => (int) $row->supplier_id,
                            'supplier_data' => [
                                'name' => $row->name,
                                'social_reason' => $row->social_reason,
                                'rif' => $row->rif,
                                'type' => $row->type,
                                'credit_days' => $row->credit_days,
                                'comparator_discount_mode' => $row->comparator_discount_mode ?? 'original',
                            ],
                            'latest_date' => $latestDate,
                        ];
                    }
                }
            });
        }

        if (empty($bestSources)) {
            return [
                'suppliers_synced' => 0,
                'products_synced' => 0,
                'matched_products' => 0,
            ];
        }

        // Pre-cargar mapa barcode => product_id del tenant Demo para evitar consultas N+1
        $demoBarcodes = Product::query()
            ->whereNotNull('barcode')
            ->where('barcode', '!=', '')
            ->pluck('id', 'barcode')
            ->all();

        $suppliersSynced = 0;
        $productsSynced = 0;
        $matchedProducts = 0;
        $now = now();

        // 2. Copiar la lista más actual de cada proveedor hacia el tenant Demo
        foreach ($bestSources as $source) {
            $sourceRows = [];

            $source['tenant']->run(function () use ($source, &$sourceRows) {
                $sourceRows = DB::table('product_suppliers')
                    ->where('supplier_id', $source['supplier_id'])
                    ->whereNull('deleted_at')
                    ->where('is_active', true)
                    ->select([
                        'catalog_format',
                        'barcode_match',
                        'name',
                        'laboratory',
                        'expiration',
                        'lot_number',
                        'credit_days',
                        'unit_cost',
                        'unit_cost_usd',
                        'connection_date',
                        'cod_supplier',
                        'quantity',
                        'unit_cost_with_discount',
                        'unit_cost_usd_with_discount',
                        'active_ingredient',
                        'discount_percentage',
                        'is_ai_matched',
                        'is_active',
                    ])
                    ->get()
                    ->all();
            });

            if (empty($sourceRows)) {
                continue;
            }

            // Contexto restaurado automáticamente al tenant Demo al salir de $source['tenant']->run()
            $demoSupplier = $this->resolveOrCreateDemoSupplier($source['supplier_data']);

            $batch = [];
            foreach ($sourceRows as $item) {
                $barcode = $item->barcode_match ? trim((string) $item->barcode_match) : null;
                $matchedProductId = ($barcode && isset($demoBarcodes[$barcode])) ? (int) $demoBarcodes[$barcode] : null;

                if ($matchedProductId !== null) {
                    $matchedProducts++;
                }

                $batch[] = [
                    'product_id' => $matchedProductId,
                    'supplier_id' => $demoSupplier->id,
                    'catalog_format' => $item->catalog_format ?? 'primary',
                    'barcode_match' => $barcode,
                    'name' => $item->name,
                    'laboratory' => $item->laboratory,
                    'expiration' => $item->expiration,
                    'lot_number' => $item->lot_number,
                    'credit_days' => $item->credit_days,
                    'unit_cost' => $item->unit_cost ?? 0,
                    'unit_cost_usd' => $item->unit_cost_usd ?? 0,
                    'connection_date' => $item->connection_date ?? $now->toDateString(),
                    'cod_supplier' => $item->cod_supplier,
                    'quantity' => $item->quantity ?? 0,
                    'unit_cost_with_discount' => $item->unit_cost_with_discount ?? 0,
                    'unit_cost_usd_with_discount' => $item->unit_cost_usd_with_discount ?? 0,
                    'active_ingredient' => $item->active_ingredient,
                    'discount_percentage' => $item->discount_percentage ?? 0,
                    'is_ai_matched' => (bool) ($item->is_ai_matched ?? false),
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::transaction(function () use ($demoSupplier, $batch) {
                $baseQuery = ProductSupplier::where('supplier_id', $demoSupplier->id);
                (clone $baseQuery)->whereDoesntHave('autoOrderDetails')->forceDelete();
                (clone $baseQuery)->whereHas('autoOrderDetails')->update([
                    'is_active' => false,
                    'deleted_at' => now(),
                ]);

                foreach (array_chunk($batch, 500) as $chunk) {
                    DB::table('product_suppliers')->insert($chunk);
                }
            });

            $suppliersSynced++;
            $productsSynced += count($batch);
        }

        return [
            'suppliers_synced' => $suppliersSynced,
            'products_synced' => $productsSynced,
            'matched_products' => $matchedProducts,
        ];
    }

    /**
     * Genera una clave única normalizada para emparejar proveedores entre tenants.
     */
    private function normalizeSupplierKey(?string $rif, ?string $name): string
    {
        $cleanRif = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $rif));
        if (!empty($cleanRif)) {
            return 'rif:' . $cleanRif;
        }

        $cleanName = mb_strtolower(trim((string) $name));
        return $cleanName !== '' ? 'name:' . $cleanName : '';
    }

    /**
     * Busca o crea el proveedor equivalente dentro del tenant Demo.
     */
    private function resolveOrCreateDemoSupplier(array $data): Supplier
    {
        $rif = trim((string) ($data['rif'] ?? ''));
        $name = trim((string) ($data['name'] ?? ''));

        $supplier = null;
        if ($rif !== '') {
            $supplier = Supplier::withTrashed()->where('rif', $rif)->first();
        }

        if (!$supplier && $name !== '') {
            $supplier = Supplier::withTrashed()
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                ->first();
        }

        if ($supplier) {
            if ($supplier->trashed()) {
                $supplier->restore();
            }
            $supplier->update([
                'is_active' => true,
                'credit_days' => $data['credit_days'] ?? $supplier->credit_days,
                'comparator_discount_mode' => $data['comparator_discount_mode'] ?? $supplier->comparator_discount_mode,
            ]);
            return $supplier;
        }

        return Supplier::create([
            'name' => $name !== '' ? $name : 'Proveedor Demo',
            'social_reason' => $data['social_reason'] ?? ($name !== '' ? $name : 'Proveedor Demo'),
            'rif' => $rif !== '' ? $rif : null,
            'type' => $data['type'] ?? null,
            'credit_days' => $data['credit_days'] ?? 0,
            'comparator_discount_mode' => $data['comparator_discount_mode'] ?? 'original',
            'is_active' => true,
        ]);
    }
}
