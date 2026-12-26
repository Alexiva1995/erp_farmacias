<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class SyncProductSuppliersToMasterService
{
    public const MIN_GAP_ID = 10000;
    private const LOCK_KEY = 'master_catalog_products_gap_insert_lock';

    /**
     * Sincroniza en lote productos de proveedores con código de barras válido hacia master_catalog.products,
     * evitando duplicados y reutilizando huecos de ID disponibles desde 10000 hacia arriba.
     *
     * @param array<int, array{barcode?: mixed, name?: mixed, laboratory?: mixed, active_ingredient?: mixed}> $items
     * @return array{inserted: int, enriched: int, skipped: int}
     */
    public function syncBatch(array $items): array
    {
        $stats = [
            'inserted' => 0,
            'enriched' => 0,
            'skipped' => 0,
        ];

        $masterConn = $this->resolveMasterConnection();
        if ($masterConn === null) {
            return $stats;
        }

        // 1. Filtrar y deduplicar por código de barras válido
        $candidates = [];
        foreach ($items as $item) {
            $barcode = $this->normalizeBarcode($item['barcode'] ?? null);
            $name = trim((string) ($item['name'] ?? ''));

            if ($barcode === null || $name === '' || $name === '.') {
                $stats['skipped']++;
                continue;
            }

            $labName = $this->normalizeOptionalString($item['laboratory'] ?? null);
            $activeIngredient = $this->normalizeOptionalString($item['active_ingredient'] ?? null);

            if (!isset($candidates[$barcode])) {
                $candidates[$barcode] = [
                    'barcode' => $barcode,
                    'name' => mb_substr($name, 0, 255),
                    'laboratory' => $labName,
                    'active_ingredient' => $activeIngredient,
                ];
            } else {
                // Completar metadatos si el primer registro del lote venía incompleto
                if ($candidates[$barcode]['laboratory'] === null && $labName !== null) {
                    $candidates[$barcode]['laboratory'] = $labName;
                }
                if ($candidates[$barcode]['active_ingredient'] === null && $activeIngredient !== null) {
                    $candidates[$barcode]['active_ingredient'] = $activeIngredient;
                }
            }
        }

        if (empty($candidates)) {
            return $stats;
        }

        $columns = array_flip(Schema::connection($masterConn)->getColumnListing('products'));
        $allBarcodes = array_keys($candidates);

        // 2. Verificar existentes en Master (incluyendo eliminados lógicos y códigos alternos de fusiones para nunca duplicar)
        $existingRows = DB::connection($masterConn)
            ->table('products')
            ->whereIn('barcode', $allBarcodes)
            ->select(array_values(array_filter([
                'id',
                'barcode',
                isset($columns['laboratory_id']) ? 'laboratory_id' : null,
                isset($columns['active_ingredient']) ? 'active_ingredient' : null,
            ])))
            ->get()
            ->keyBy('barcode');

        $alternateBarcodes = [];
        if (Schema::connection($masterConn)->hasTable('product_barcodes')) {
            $alternateBarcodes = DB::connection($masterConn)
                ->table('product_barcodes')
                ->whereIn('barcode', $allBarcodes)
                ->pluck('barcode')
                ->flip()
                ->all();
        }

        // 3. Homologar únicamente laboratorios de productos que realmente requieren lab (nuevos o existentes sin lab)
        $labNames = [];
        foreach ($candidates as $barcode => $candidate) {
            if ($candidate['laboratory'] === null) {
                continue;
            }
            $existing = $existingRows->get($barcode);
            if ($existing) {
                if (isset($columns['laboratory_id']) && empty($existing->laboratory_id)) {
                    $labNames[] = $candidate['laboratory'];
                }
            } elseif (!isset($alternateBarcodes[$barcode])) {
                $labNames[] = $candidate['laboratory'];
            }
        }
        $labMap = $this->resolveLaboratoriesMap($masterConn, array_values(array_unique($labNames)));

        // 4. Enriquecer existentes si les falta laboratorio o principio activo
        $now = now();
        $toInsert = [];

        foreach ($candidates as $barcode => $candidate) {
            $existing = $existingRows->get($barcode);

            if ($existing) {
                $updates = [];
                $labId = $candidate['laboratory'] !== null ? ($labMap[mb_strtolower($candidate['laboratory'])] ?? null) : null;

                if (isset($columns['laboratory_id']) && empty($existing->laboratory_id) && $labId !== null) {
                    $updates['laboratory_id'] = $labId;
                }
                if (isset($columns['active_ingredient']) && empty($existing->active_ingredient) && $candidate['active_ingredient'] !== null) {
                    $updates['active_ingredient'] = $candidate['active_ingredient'];
                }

                if (!empty($updates)) {
                    if (isset($columns['updated_at'])) {
                        $updates['updated_at'] = $now;
                    }
                    DB::connection($masterConn)
                        ->table('products')
                        ->where('id', $existing->id)
                        ->update($updates);
                    $stats['enriched']++;
                }

                continue;
            }

            if (isset($alternateBarcodes[$barcode])) {
                continue;
            }

            $toInsert[$barcode] = $candidate;
        }

        if (empty($toInsert)) {
            return $stats;
        }

        // 5. Insertar nuevos llenando huecos de ID desde 10000 hacia arriba bajo lock
        $insertAction = function () use ($masterConn, $toInsert, $columns, $labMap, $now, &$stats): void {
            // Re-verificar duplicados dentro del lock por si otro worker insertó o fusionó en paralelo
            $alreadyInserted = DB::connection($masterConn)
                ->table('products')
                ->whereIn('barcode', array_keys($toInsert))
                ->pluck('barcode')
                ->flip()
                ->all();

            $alreadyAlt = Schema::connection($masterConn)->hasTable('product_barcodes')
                ? DB::connection($masterConn)
                    ->table('product_barcodes')
                    ->whereIn('barcode', array_keys($toInsert))
                    ->pluck('barcode')
                    ->flip()
                    ->all()
                : [];

            $pending = array_values(array_filter(
                $toInsert,
                static fn (array $item): bool => !isset($alreadyInserted[$item['barcode']]) && !isset($alreadyAlt[$item['barcode']])
            ));

            if (empty($pending)) {
                return;
            }

            $freeIds = $this->allocateFreeIdsFromGap($masterConn, count($pending), self::MIN_GAP_ID);
            $rowsToInsert = [];

            foreach ($pending as $idx => $item) {
                $labId = $item['laboratory'] !== null ? ($labMap[mb_strtolower($item['laboratory'])] ?? null) : null;

                $row = [
                    'id' => $freeIds[$idx],
                    'name' => $item['name'],
                    'barcode' => $item['barcode'],
                ];

                if (isset($columns['active_ingredient'])) {
                    $row['active_ingredient'] = $item['active_ingredient'];
                }
                if (isset($columns['laboratory_id'])) {
                    $row['laboratory_id'] = $labId;
                }
                if (isset($columns['cost_price'])) {
                    $row['cost_price'] = 0;
                }
                if (isset($columns['unit_cost'])) {
                    $row['unit_cost'] = 0;
                }
                if (isset($columns['sale_price'])) {
                    $row['sale_price'] = 0;
                }
                if (isset($columns['stock'])) {
                    $row['stock'] = 0;
                }
                if (isset($columns['iva'])) {
                    $row['iva'] = false;
                }
                if (isset($columns['from_colombia'])) {
                    $row['from_colombia'] = false;
                }
                if (isset($columns['psychotropic'])) {
                    $row['psychotropic'] = false;
                }
                if (isset($columns['created_at'])) {
                    $row['created_at'] = $now;
                }
                if (isset($columns['updated_at'])) {
                    $row['updated_at'] = $now;
                }

                $rowsToInsert[] = $row;
            }

            foreach (array_chunk($rowsToInsert, 250) as $chunk) {
                try {
                    $insertedCount = DB::connection($masterConn)->table('products')->insertOrIgnore($chunk);
                    $stats['inserted'] += (int) $insertedCount;
                } catch (Throwable $e) {
                    Log::warning('SyncProductSuppliersToMaster: Error insertando lote en Master', [
                        'error' => $e->getMessage(),
                        'count' => count($chunk),
                    ]);
                }
            }
        };

        try {
            Cache::lock(self::LOCK_KEY, 30)->block(15, $insertAction);
        } catch (Throwable) {
            // Si el driver de caché no soporta locks atómicos, ejecutar directamente con insertOrIgnore
            $insertAction();
        }

        return $stats;
    }

    /**
     * Calcula los primeros N IDs libres >= $minId (llenando huecos existentes antes de avanzar al máximo).
     *
     * @return array<int, int>
     */
    public function allocateFreeIdsFromGap(string $masterConn, int $needed, int $minId = self::MIN_GAP_ID): array
    {
        if ($needed <= 0) {
            return [];
        }

        $existingIds = DB::connection($masterConn)
            ->table('products')
            ->where('id', '>=', $minId)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $freeIds = [];
        $candidate = $minId;

        foreach ($existingIds as $existingId) {
            while ($candidate < $existingId) {
                $freeIds[] = $candidate;
                $candidate++;
                if (count($freeIds) === $needed) {
                    return $freeIds;
                }
            }

            if ($candidate === $existingId) {
                $candidate++;
            }
        }

        while (count($freeIds) < $needed) {
            $freeIds[] = $candidate;
            $candidate++;
        }

        return $freeIds;
    }

    /**
     * Valida que el código de barras sea un EAN/UPC numérico real (8 a 14 dígitos, no basura).
     */
    public function normalizeBarcode(mixed $raw): ?string
    {
        $barcode = trim((string) $raw);
        if ($barcode === '' || preg_match('/^\d{8,14}$/', $barcode) !== 1) {
            return null;
        }

        // Descartar códigos triviales de relleno (ej: 00000000, 11111111)
        if (preg_match('/^(\d)\1+$/', $barcode) === 1) {
            return null;
        }

        return $barcode;
    }

    private function normalizeOptionalString(mixed $raw): ?string
    {
        $val = trim((string) $raw);
        if ($val === '' || strtoupper($val) === 'N/A' || $val === '.') {
            return null;
        }

        return mb_substr($val, 0, 255);
    }

    /**
     * Homologa nombres de laboratorios contra master_catalog.laboratories usando normalización y alias
     * para evitar crear duplicados (ej. "LABORATORIOS VINCENTI, C.A." -> "VINCENTI").
     *
     * @param array<int, string> $labNames
     * @return array<string, int>
     */
    private function resolveLaboratoriesMap(string $masterConn, array $labNames): array
    {
        if (empty($labNames) || !Schema::connection($masterConn)->hasTable('laboratories')) {
            return [];
        }

        $resolver = app(LaboratoryResolverService::class);
        $resolver->loadFromConnection($masterConn);

        $existing = DB::connection($masterConn)
            ->table('laboratories')
            ->select(['id', 'name'])
            ->get();

        $map = [];
        foreach ($existing as $row) {
            $key = mb_strtolower(trim((string) $row->name));
            if ($key !== '') {
                $map[$key] = (int) $row->id;
            }
        }

        $now = now();
        foreach ($labNames as $name) {
            $key = mb_strtolower(trim($name));
            if ($key === '' || isset($map[$key])) {
                continue;
            }

            // Resolver por nombre normalizado y alias conocidos antes de crear un nuevo laboratorio
            $matched = $resolver->findExisting($name);
            if ($matched !== null) {
                $map[$key] = (int) $matched['id'];
                continue;
            }

            $canonicalName = $resolver->formatCanonicalLabName($name);
            if ($canonicalName === '') {
                continue;
            }

            $canonicalKey = mb_strtolower($canonicalName);
            if (isset($map[$canonicalKey])) {
                $map[$key] = $map[$canonicalKey];
                continue;
            }

            try {
                $newId = DB::connection($masterConn)->table('laboratories')->insertGetId([
                    'name' => $canonicalName,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $map[$key] = (int) $newId;
                $map[$canonicalKey] = (int) $newId;
            } catch (Throwable) {
                // Si hubo carrera con otro worker, consultar el ID recién creado
                $foundId = DB::connection($masterConn)
                    ->table('laboratories')
                    ->where('name', $canonicalName)
                    ->orWhere('name', $name)
                    ->value('id');
                if ($foundId) {
                    $map[$key] = (int) $foundId;
                    $map[$canonicalKey] = (int) $foundId;
                }
            }
        }

        return $map;
    }

    private function resolveMasterConnection(): ?string
    {
        try {
            if (Schema::connection('master_catalog')->hasTable('products')) {
                return 'master_catalog';
            }
        } catch (Throwable $e) {
            Log::debug('SyncProductSuppliersToMaster: master_catalog no disponible', [
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }
}
