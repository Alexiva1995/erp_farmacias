<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class MasterLaboratoryDeduplicationService
{
    /**
     * Laboratorios protegidos contra eliminación automática aunque tengan 0 productos.
     *
     * @var array<int, string>
     */
    private const PROTECTED_EMPTY_NAMES = [
        'GENERALES',
        'GENERAL',
    ];

    /**
     * Palabras genéricas o sufijos legales ignorados al comparar núcleos de nombres de laboratorios.
     *
     * @var array<int, string>
     */
    private const FUZZY_STOPWORDS = [
        'DE', 'DEL', 'LA', 'LAS', 'EL', 'LOS', 'Y', 'AND', 'OF', 'THE', 'EN', 'CON',
        'CA', 'C', 'A', 'SA', 'S', 'SRL', 'RL', 'SL', 'LTDA', 'LTD', 'INC', 'LLC', 'CIA', 'CORP', 'CORPORATION', 'CO',
        'LAB', 'LABS', 'LABORATORIO', 'LABORATORIOS', 'LABORATORY', 'LABORATORIES',
        'PHARMA', 'FARMA', 'FARMACEUTICA', 'FARMACEUTICAS', 'FARMACEUTICO', 'FARMACEUTICOS', 'PHARMACEUTICAL', 'PHARMACEUTICALS',
        'INTERNACIONAL', 'INTERNATIONAL', 'NACIONAL', 'NATIONAL',
        'VENEZUELA', 'VZLA', 'COLOMBIA', 'MEXICO', 'PANAMA', 'USA', 'LATAM', 'GLOBAL', 'WORLDWIDE',
        'GRUPO', 'GROUP', 'DROGUERIA', 'DISTRIBUIDORA', 'IMPORTADORA', 'COMERCIAL', 'COMERCIALIZADORA',
        'INVERSIONES', 'REPRESENTACIONES', 'SOLUCIONES', 'INDUSTRIA', 'INDUSTRIAS', 'PRODUCTS', 'PRODUCTOS',
        'MEDICAL', 'MEDICA', 'MEDICAMENTOS', 'HEALTH', 'HEALTHCARE', 'CARE', 'SALUD', 'BIO', 'BIOTECH',
    ];

    /**
     * Tabla que persiste los pares descartados manualmente como no coincidentes.
     */
    private const REJECTIONS_TABLE = 'master_laboratory_duplicate_rejections';

    public function __construct(
        private readonly LaboratoryResolverService $laboratoryResolver
    ) {
    }

    /**
     * Obtener el nombre de la conexión al catálogo maestro sin fallback silencioso a central.
     */
    public function getMasterConnection(): string
    {
        $conn = 'master_catalog';
        try {
            if (config("database.connections.{$conn}") && Schema::connection($conn)->hasTable('laboratories')) {
                return $conn;
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("MasterLaboratoryDeduplicationService: conexión '{$conn}' no disponible: " . $e->getMessage());
            throw new \RuntimeException("La conexión '{$conn}' no está disponible.");
        }

        \Illuminate\Support\Facades\Log::warning("MasterLaboratoryDeduplicationService: tabla 'laboratories' no disponible en '{$conn}'.");
        throw new \RuntimeException("La conexión '{$conn}' no está inicializada.");
    }

    /**
     * Analizar duplicados, renombrados canónicos y laboratorios en 0 productos sin modificar la BD.
     *
     * @return array{
     *     total_laboratories: int,
     *     merge_groups: array<int, array<string, mixed>>,
     *     fuzzy_candidates: array<int, array<string, mixed>>,
     *     ai_candidates: array<int, array<string, mixed>>,
     *     renames: array<int, array{id: int, from: string, to: string, products_count: int}>,
     *     empty_labs: array<int, array{id: int, name: string}>,
     *     protected_empty_labs: array<int, array{id: int, name: string}>
     * }
     */
    public function analyze(
        ?string $connection = null,
        bool $includeAi = false,
        ?string $apiKey = null,
        bool $protectGenerales = true
    ): array {
        $conn = $connection ?? $this->getMasterConnection();
        $this->laboratoryResolver->loadFromConnection($conn);

        $labs = DB::connection($conn)
            ->table('laboratories')
            ->select(['id', 'name'])
            ->orderBy('id')
            ->get();

        // Conteo total de productos por laboratorio (incluye deleted_at para no romper integridad histórica)
        $productCounts = DB::connection($conn)
            ->table('products')
            ->selectRaw('laboratory_id, COUNT(*) as total')
            ->whereNotNull('laboratory_id')
            ->groupBy('laboratory_id')
            ->pluck('total', 'laboratory_id')
            ->map(static fn ($v): int => (int) $v)
            ->toArray();

        $groupsByKey = [];
        $allLabsList = [];

        foreach ($labs as $lab) {
            $id = (int) $lab->id;
            $rawName = trim((string) ($lab->name ?? ''));
            $count = $productCounts[$id] ?? 0;
            $normalized = $this->laboratoryResolver->normalize($rawName);
            $canonicalKey = $this->resolveAliasKey($normalized);

            $item = [
                'id' => $id,
                'name' => $rawName,
                'normalized' => $normalized,
                'canonical_key' => $canonicalKey,
                'products_count' => $count,
            ];

            $allLabsList[$id] = $item;

            if ($canonicalKey !== '') {
                $groupsByKey[$canonicalKey][] = $item;
            }
        }

        $mergeGroups = [];
        $renames = [];
        $loserIds = [];
        $canonicalGroupsForFuzzy = [];
        $rejectedPairs = $this->getRejectedPairsMap($conn);

        foreach ($groupsByKey as $canonicalKey => $members) {
            $canonicalKey = (string) $canonicalKey;
            // Ordenar para elegir ganador: más productos -> nombre más corto/limpio -> ID más bajo
            usort($members, static function (array $a, array $b): int {
                if ($a['products_count'] !== $b['products_count']) {
                    return $b['products_count'] <=> $a['products_count'];
                }

                $lenA = mb_strlen($a['name']);
                $lenB = mb_strlen($b['name']);
                if ($lenA !== $lenB) {
                    return $lenA <=> $lenB;
                }

                return $a['id'] <=> $b['id'];
            });

            $winner = $members[0];
            $canonicalName = $this->laboratoryResolver->formatCanonicalLabName($winner['name']);
            $canonicalGroupsForFuzzy[] = [
                'id' => $winner['id'],
                'name' => $canonicalName,
                'key' => $canonicalKey,
                'products_count' => array_sum(array_column($members, 'products_count')),
            ];

            if (count($members) > 1) {
                $losers = array_values(array_filter(
                    array_slice($members, 1),
                    fn (array $loser): bool => !$this->isPairRejected($winner['id'], $loser['id'], $rejectedPairs)
                ));

                if (!empty($losers)) {
                    foreach ($losers as $loser) {
                        $loserIds[$loser['id']] = true;
                    }

                    $mergeGroups[] = [
                        'source' => 'exact_normalized',
                        'confidence' => 'high',
                        'canonical_key' => $canonicalKey,
                        'winner_id' => $winner['id'],
                        'winner_name' => $winner['name'],
                        'canonical_name' => $canonicalName,
                        'winner_products' => $winner['products_count'],
                        'losers' => $losers,
                        'total_products_moved' => array_sum(array_column($losers, 'products_count')),
                    ];
                }
            } elseif ($rawName = $winner['name']) {
                if ($canonicalName !== '' && $canonicalName !== $rawName && !$this->laboratoryResolver->isGenericName($rawName)) {
                    $renames[] = [
                        'id' => $winner['id'],
                        'from' => $rawName,
                        'to' => $canonicalName,
                        'products_count' => $winner['products_count'],
                    ];
                }
            }
        }

        // Nivel 2: candidatos fuzzy (solo para reporte / revisión manual)
        $fuzzyCandidates = $this->detectFuzzyCandidates($canonicalGroupsForFuzzy, $rejectedPairs);

        // Nivel 3: candidatos detectados por IA (opcional)
        $aiCandidates = [];
        if ($includeAi && $apiKey !== null && trim($apiKey) !== '') {
            $aiCandidates = $this->detectAiDuplicates($canonicalGroupsForFuzzy, trim($apiKey), $rejectedPairs);
        }

        // Identificar laboratorios en 0 productos (excluyendo los ya marcados como perdedores de fusión)
        $emptyLabs = [];
        $protectedEmptyLabs = [];

        foreach ($allLabsList as $id => $lab) {
            if (isset($loserIds[$id])) {
                continue;
            }

            if ($lab['products_count'] === 0) {
                $upperName = Str::upper(Str::ascii(trim($lab['name'])));
                if ($protectGenerales && in_array($upperName, self::PROTECTED_EMPTY_NAMES, true)) {
                    $protectedEmptyLabs[] = [
                        'id' => $id,
                        'name' => $lab['name'],
                    ];
                    continue;
                }

                $emptyLabs[] = [
                    'id' => $id,
                    'name' => $lab['name'],
                ];
            }
        }

        return [
            'total_laboratories' => $labs->count(),
            'merge_groups' => $mergeGroups,
            'fuzzy_candidates' => $fuzzyCandidates,
            'ai_candidates' => $aiCandidates,
            'renames' => $renames,
            'empty_labs' => $emptyLabs,
            'protected_empty_labs' => $protectedEmptyLabs,
        ];
    }

    /**
     * Aplicar fusiones exactas y opcionalmente los grupos AI de confianza alta.
     *
     * @param array<int, array<string, mixed>> $mergeGroups
     * @param array<int, array{id: int, from: string, to: string, products_count: int}> $renames
     * @return array{merged_groups: int, deleted_losers: int, products_moved: int, renamed: int}
     */
    public function applyMerges(array $mergeGroups, array $renames = [], ?string $connection = null): array
    {
        $conn = $connection ?? $this->getMasterConnection();

        $mergedGroups = 0;
        $deletedLosers = 0;
        $productsMoved = 0;
        $renamed = 0;

        $hasStaging = Schema::connection($conn)->hasTable('product_name_standardizations');
        $hasSupplierLabs = Schema::connection($conn)->hasTable('supplier_laboratories');
        $hasEmployeeLabs = Schema::connection($conn)->hasTable('employee_laboratory');

        foreach ($mergeGroups as $group) {
            $winnerId = (int) $group['winner_id'];
            $canonicalName = (string) ($group['canonical_name'] ?? $group['winner_name']);
            $losers = $group['losers'] ?? [];

            if (empty($losers)) {
                continue;
            }

            DB::connection($conn)->transaction(function () use (
                $conn,
                $winnerId,
                $canonicalName,
                $losers,
                $hasStaging,
                $hasSupplierLabs,
                $hasEmployeeLabs,
                &$deletedLosers,
                &$productsMoved
            ): void {
                // Asegurar nombre canónico limpio en el ganador
                DB::connection($conn)
                    ->table('laboratories')
                    ->where('id', $winnerId)
                    ->update([
                        'name' => $canonicalName,
                        'updated_at' => now(),
                    ]);

                foreach ($losers as $loser) {
                    $loserId = (int) $loser['id'];
                    if ($loserId === $winnerId) {
                        continue;
                    }

                    // Reasignar productos (activos y eliminados lógicamente)
                    $moved = DB::connection($conn)
                        ->table('products')
                        ->where('laboratory_id', $loserId)
                        ->update(['laboratory_id' => $winnerId]);
                    $productsMoved += $moved;

                    // Reasignar referencias en staging de estandarización si existe
                    if ($hasStaging) {
                        DB::connection($conn)
                            ->table('product_name_standardizations')
                            ->where('original_laboratory_id', $loserId)
                            ->update(['original_laboratory_id' => $winnerId]);

                        DB::connection($conn)
                            ->table('product_name_standardizations')
                            ->where('resolved_laboratory_id', $loserId)
                            ->update(['resolved_laboratory_id' => $winnerId]);
                    }

                    // Migrar pivote supplier_laboratories evitando colisiones del índice único
                    if ($hasSupplierLabs) {
                        $this->reassignPivotTable($conn, 'supplier_laboratories', 'supplier_id', $loserId, $winnerId);
                    }

                    // Migrar pivote employee_laboratory evitando colisiones del índice único
                    if ($hasEmployeeLabs) {
                        $this->reassignPivotTable($conn, 'employee_laboratory', 'employee_id', $loserId, $winnerId);
                    }

                    DB::connection($conn)
                        ->table('laboratories')
                        ->where('id', $loserId)
                        ->delete();
                    $deletedLosers++;
                }
            });

            $mergedGroups++;
        }

        // Aplicar estandarización de nombre a ganadores sin duplicados
        foreach ($renames as $rename) {
            $updated = DB::connection($conn)
                ->table('laboratories')
                ->where('id', $rename['id'])
                ->update([
                    'name' => $rename['to'],
                    'updated_at' => now(),
                ]);
            if ($updated > 0) {
                $renamed++;
            }
        }

        return [
            'merged_groups' => $mergedGroups,
            'deleted_losers' => $deletedLosers,
            'products_moved' => $productsMoved,
            'renamed' => $renamed,
        ];
    }

    /**
     * Eliminar de forma segura los laboratorios que tienen 0 productos asociados.
     *
     * @return array{deleted: int, names: array<int, string>}
     */
    public function purgeEmptyLaboratories(bool $protectGenerales = true, ?string $connection = null): array
    {
        $conn = $connection ?? $this->getMasterConnection();

        $usedLabIds = DB::connection($conn)
            ->table('products')
            ->whereNotNull('laboratory_id')
            ->distinct()
            ->pluck('laboratory_id')
            ->map(static fn ($v): int => (int) $v)
            ->toArray();

        $query = DB::connection($conn)
            ->table('laboratories')
            ->select(['id', 'name'])
            ->orderBy('id');

        if (!empty($usedLabIds)) {
            $query->whereNotIn('id', $usedLabIds);
        }

        $candidates = $query->get();
        $toDeleteIds = [];
        $deletedNames = [];

        foreach ($candidates as $lab) {
            $upperName = Str::upper(Str::ascii(trim((string) ($lab->name ?? ''))));
            if ($protectGenerales && in_array($upperName, self::PROTECTED_EMPTY_NAMES, true)) {
                continue;
            }

            $toDeleteIds[] = (int) $lab->id;
            $deletedNames[] = "[{$lab->id}] " . trim((string) ($lab->name ?? ''));
        }

        if (empty($toDeleteIds)) {
            return ['deleted' => 0, 'names' => []];
        }

        $hasSupplierLabs = Schema::connection($conn)->hasTable('supplier_laboratories');
        $hasEmployeeLabs = Schema::connection($conn)->hasTable('employee_laboratory');

        DB::connection($conn)->transaction(function () use (
            $conn,
            $toDeleteIds,
            $hasSupplierLabs,
            $hasEmployeeLabs
        ): void {
            if ($hasSupplierLabs) {
                DB::connection($conn)
                    ->table('supplier_laboratories')
                    ->whereIn('laboratory_id', $toDeleteIds)
                    ->delete();
            }

            if ($hasEmployeeLabs) {
                DB::connection($conn)
                    ->table('employee_laboratory')
                    ->whereIn('laboratory_id', $toDeleteIds)
                    ->delete();
            }

            // Eliminar en bloques para evitar límites de parámetros en consultas grandes
            foreach (array_chunk($toDeleteIds, 200) as $chunk) {
                DB::connection($conn)
                    ->table('laboratories')
                    ->whereIn('id', $chunk)
                    ->delete();
            }
        });

        return [
            'deleted' => count($toDeleteIds),
            'names' => $deletedNames,
        ];
    }

    /**
     * Exportar a CSV el reporte completo de fusiones, candidatos fuzzy/IA, renombrados y laboratorios en 0.
     *
     * @param array<string, mixed> $analysis
     */
    public function exportReportCsv(array $analysis, string $filePath): int
    {
        $dir = dirname($filePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $handle = fopen($filePath, 'w');
        if ($handle === false) {
            throw new \RuntimeException("No se pudo crear el archivo CSV: {$filePath}");
        }

        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, [
            'tipo',
            'confianza',
            'winner_id',
            'winner_name',
            'loser_id',
            'loser_name',
            'productos_afectados',
            'detalle',
        ]);

        $written = 0;

        foreach ($analysis['merge_groups'] as $group) {
            foreach ($group['losers'] as $loser) {
                fputcsv($handle, [
                    'fusion_exacta',
                    $group['confidence'],
                    $group['winner_id'],
                    $group['canonical_name'],
                    $loser['id'],
                    $loser['name'],
                    $loser['products_count'],
                    "Clave normalizada: {$group['canonical_key']}",
                ]);
                $written++;
            }
        }

        foreach ($analysis['fuzzy_candidates'] as $candidate) {
            fputcsv($handle, [
                'candidato_fuzzy',
                'medium',
                $candidate['a_id'],
                $candidate['a_name'],
                $candidate['b_id'],
                $candidate['b_name'],
                $candidate['a_products'] + $candidate['b_products'],
                $candidate['reason'],
            ]);
            $written++;
        }

        foreach ($analysis['ai_candidates'] as $candidate) {
            fputcsv($handle, [
                'candidato_ia',
                $candidate['confidence'],
                $candidate['winner_id'],
                $candidate['winner_name'],
                implode('|', array_column($candidate['losers'], 'id')),
                implode(' | ', array_column($candidate['losers'], 'name')),
                $candidate['total_products_moved'],
                'Detectado por Gemini',
            ]);
            $written++;
        }

        foreach ($analysis['renames'] as $rename) {
            fputcsv($handle, [
                'renombrar_canonico',
                'high',
                $rename['id'],
                $rename['to'],
                '',
                $rename['from'],
                $rename['products_count'],
                'Limpieza de formato',
            ]);
            $written++;
        }

        foreach ($analysis['empty_labs'] as $lab) {
            fputcsv($handle, [
                'eliminar_en_cero',
                'high',
                '',
                '',
                $lab['id'],
                $lab['name'],
                0,
                'Sin productos asociados',
            ]);
            $written++;
        }

        fclose($handle);

        return $written;
    }

    /**
     * Resolver clave canónica aplicando alias conocidos del resolvedor.
     */
    private function resolveAliasKey(string $normalized): string
    {
        if ($normalized === '') {
            return '';
        }

        $matched = $this->laboratoryResolver->findExisting($normalized);
        if ($matched !== null) {
            return $this->laboratoryResolver->normalize($matched['name']);
        }

        return $normalized;
    }

    /**
     * Reasignar filas de una tabla pivote evitando violaciones de índice único.
     */
    private function reassignPivotTable(
        string $connection,
        string $table,
        string $ownerColumn,
        int $loserId,
        int $winnerId
    ): void {
        $existingWinnerOwners = DB::connection($connection)
            ->table($table)
            ->where('laboratory_id', $winnerId)
            ->pluck($ownerColumn)
            ->toArray();

        $loserRows = DB::connection($connection)
            ->table($table)
            ->where('laboratory_id', $loserId)
            ->select(['id', $ownerColumn])
            ->get();

        foreach ($loserRows as $row) {
            if (in_array($row->$ownerColumn, $existingWinnerOwners, true)) {
                DB::connection($connection)
                    ->table($table)
                    ->where('id', $row->id)
                    ->delete();
            } else {
                DB::connection($connection)
                    ->table($table)
                    ->where('id', $row->id)
                    ->update(['laboratory_id' => $winnerId]);
            }
        }
    }

    /**
     * Registra uno o varios pares de laboratorios como rechazados (no coincidentes)
     * para excluirlos de futuros análisis de duplicados.
     *
     * @param array<int, int> $labBIds
     * @return array{rejected_count: int, pairs: array<int, array{laboratory_a_id: int, laboratory_b_id: int}>}
     */
    public function rejectDuplicatePairs(
        int $labAId,
        array $labBIds,
        string $source = 'fuzzy',
        ?int $rejectedBy = null,
        ?string $reason = null,
        ?string $connection = null
    ): array {
        $conn = $connection ?? $this->getMasterConnection();

        if (!Schema::connection($conn)->hasTable(self::REJECTIONS_TABLE)) {
            throw new \RuntimeException('La tabla de pares rechazados no existe aún en master_catalog. Ejecute las migraciones.');
        }

        $now = now();
        $rows = [];
        $seen = [];

        foreach ($labBIds as $rawBId) {
            $labBId = (int) $rawBId;
            if ($labBId <= 0 || $labBId === $labAId) {
                continue;
            }

            $minId = min($labAId, $labBId);
            $maxId = max($labAId, $labBId);
            $pairKey = "{$minId}:{$maxId}";

            if (isset($seen[$pairKey])) {
                continue;
            }
            $seen[$pairKey] = true;

            $rows[] = [
                'laboratory_a_id' => $minId,
                'laboratory_b_id' => $maxId,
                'source' => $source,
                'rejected_by' => $rejectedBy,
                'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if (empty($rows)) {
            return ['rejected_count' => 0, 'pairs' => []];
        }

        DB::connection($conn)
            ->table(self::REJECTIONS_TABLE)
            ->upsert(
                $rows,
                ['laboratory_a_id', 'laboratory_b_id'],
                ['source', 'rejected_by', 'reason', 'updated_at']
            );

        return [
            'rejected_count' => count($rows),
            'pairs' => array_map(
                static fn (array $row): array => [
                    'laboratory_a_id' => $row['laboratory_a_id'],
                    'laboratory_b_id' => $row['laboratory_b_id'],
                ],
                $rows
            ),
        ];
    }

    /**
     * Obtiene el mapa en memoria de pares rechazados para consulta O(1).
     *
     * @return array<string, true>
     */
    private function getRejectedPairsMap(string $connection): array
    {
        try {
            if (!Schema::connection($connection)->hasTable(self::REJECTIONS_TABLE)) {
                return [];
            }

            $rows = DB::connection($connection)
                ->table(self::REJECTIONS_TABLE)
                ->select(['laboratory_a_id', 'laboratory_b_id'])
                ->get();

            $map = [];
            foreach ($rows as $row) {
                $minId = min((int) $row->laboratory_a_id, (int) $row->laboratory_b_id);
                $maxId = max((int) $row->laboratory_a_id, (int) $row->laboratory_b_id);
                $map["{$minId}:{$maxId}"] = true;
            }

            return $map;
        } catch (\Throwable $e) {
            Log::warning('MasterLaboratoryDeduplicationService: error leyendo pares rechazados: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Verifica si un par de laboratorios fue marcado previamente como no coincidente.
     *
     * @param array<string, true> $rejectedPairs
     */
    private function isPairRejected(int $idA, int $idB, array $rejectedPairs): bool
    {
        if (empty($rejectedPairs)) {
            return false;
        }

        $minId = min($idA, $idB);
        $maxId = max($idA, $idB);

        return isset($rejectedPairs["{$minId}:{$maxId}"]);
    }

    /**
     * Detectar pares similares por Levenshtein, mismo nombre base o tokens contenidos para revisión manual.
     *
     * @param array<int, array{id: int, name: string, key: string, products_count: int}> $groups
     * @param array<string, true> $rejectedPairs
     * @return array<int, array<string, mixed>>
     */
    private function detectFuzzyCandidates(array $groups, array $rejectedPairs = []): array
    {
        $candidates = [];
        $count = count($groups);
        $stopwordsMap = array_fill_keys(self::FUZZY_STOPWORDS, true);

        // Precalcular metadatos normalizados para evitar recomputación O(n²)
        $meta = [];
        foreach ($groups as $idx => $g) {
            $key = (string) ($g['key'] ?? '');
            $tokens = $this->extractSignificantTokens((string) ($g['name'] ?? ''), $stopwordsMap);
            $meta[$idx] = [
                'key' => $key,
                'len' => mb_strlen($key),
                'tokens' => $tokens,
                'token_set' => array_fill_keys($tokens, true),
                'first_token' => $tokens[0] ?? '',
                'core_key' => implode(' ', $tokens),
            ];
        }

        for ($i = 0; $i < $count; $i++) {
            $a = $groups[$i];
            $mA = $meta[$i];
            if ($mA['len'] < 4 && $mA['core_key'] === '') {
                continue;
            }

            for ($j = $i + 1; $j < $count; $j++) {
                $b = $groups[$j];
                $mB = $meta[$j];
                if ($mB['len'] < 4 && $mB['core_key'] === '') {
                    continue;
                }

                if ($this->isPairRejected($a['id'], $b['id'], $rejectedPairs)) {
                    continue;
                }

                $reason = null;
                $priority = 0;

                // 1. Mismo núcleo significativo ignorando sufijos legales/genéricos (ej. CALOX vs CALOX INTERNACIONAL, C.A)
                if ($mA['core_key'] !== '' && $mA['core_key'] === $mB['core_key'] && mb_strlen($mA['core_key']) >= 4) {
                    $reason = "Mismo nombre base ({$mA['core_key']})";
                    $priority = 3;
                }

                // 2. Un conjunto de tokens significativos está contenido dentro del otro (ej. CALOX en CALOX INTERNATIONAL, C.A.*SANOFI*)
                if ($reason === null && !empty($mA['tokens']) && !empty($mB['tokens'])) {
                    $aSmaller = count($mA['tokens']) <= count($mB['tokens']);
                    $smallTokens = $aSmaller ? $mA['tokens'] : $mB['tokens'];
                    $largeSet = $aSmaller ? $mB['token_set'] : $mA['token_set'];

                    if (mb_strlen($smallTokens[0]) >= 4) {
                        $allContained = true;
                        foreach ($smallTokens as $tok) {
                            if (mb_strlen($tok) >= 3 && !isset($largeSet[$tok])) {
                                $allContained = false;
                                break;
                            }
                        }

                        if ($allContained) {
                            $matchedLabel = implode(' ', $smallTokens);
                            $reason = "Nombre contenido ({$matchedLabel})";
                            $priority = 2;
                        }
                    }

                    // 3. Coincidencia exacta de la primera palabra clave (len >= 4) con texto extra alrededor (ej. CALOX INTERNACIONAL vs CALOX INTERNATIONAL *SANOFI*)
                    if (
                        $reason === null
                        && $mA['first_token'] !== ''
                        && $mA['first_token'] === $mB['first_token']
                        && mb_strlen($mA['first_token']) >= 4
                    ) {
                        $reason = "Misma marca/palabra principal ({$mA['first_token']})";
                        $priority = 2;
                    }
                }

                // 4. Similitud ortográfica por Levenshtein
                if ($reason === null && $mA['len'] >= 5 && $mB['len'] >= 5) {
                    $lenDiff = abs($mA['len'] - $mB['len']);
                    if ($lenDiff <= 2) {
                        $distance = levenshtein($mA['key'], $mB['key']);
                        $maxDist = max($mA['len'], $mB['len']) >= 9 ? 2 : 1;

                        if ($distance > 0 && $distance <= $maxDist) {
                            $reason = "Similitud ortográfica (distancia {$distance})";
                            $priority = 1;
                        }
                    }
                }

                if ($reason !== null) {
                    $candidates[] = [
                        'a_id' => $a['id'],
                        'a_name' => $a['name'],
                        'a_products' => $a['products_count'],
                        'b_id' => $b['id'],
                        'b_name' => $b['name'],
                        'b_products' => $b['products_count'],
                        'reason' => $reason,
                        '_priority' => $priority,
                    ];
                }
            }
        }

        // Priorizar coincidencias de nombre base y palabras contenidas por encima de Levenshtein simple
        usort($candidates, static function (array $x, array $y): int {
            if ($y['_priority'] !== $x['_priority']) {
                return $y['_priority'] <=> $x['_priority'];
            }
            $totalX = (int) $x['a_products'] + (int) $x['b_products'];
            $totalY = (int) $y['a_products'] + (int) $y['b_products'];
            return $totalY <=> $totalX;
        });

        return array_map(static function (array $c): array {
            unset($c['_priority']);
            return $c;
        }, $candidates);
    }

    /**
     * Extrae tokens alfanuméricos significativos en mayúsculas sin acentos, omitiendo sufijos legales y palabras genéricas.
     *
     * @param array<string, true> $stopwordsMap
     * @return array<int, string>
     */
    private function extractSignificantTokens(string $rawName, array $stopwordsMap): array
    {
        $ascii = Str::upper(Str::ascii(trim($rawName)));
        $parts = preg_split('/[^A-Z0-9]+/', $ascii, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $tokens = [];
        foreach ($parts as $part) {
            if (mb_strlen($part) < 2) {
                continue;
            }
            if (isset($stopwordsMap[$part])) {
                continue;
            }
            $tokens[] = $part;
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Consultar Gemini para detectar laboratorios equivalentes no evidentes por texto.
     *
     * @param array<int, array{id: int, name: string, key: string, products_count: int}> $groups
     * @param array<string, true> $rejectedPairs
     * @return array<int, array<string, mixed>>
     */
    private function detectAiDuplicates(array $groups, string $apiKey, array $rejectedPairs = []): array
    {
        if (count($groups) < 2) {
            return [];
        }

        $byId = [];
        $listPayload = [];
        foreach ($groups as $g) {
            $byId[$g['id']] = $g;
            $listPayload[] = ['id' => $g['id'], 'name' => $g['name'], 'products' => $g['products_count']];
        }

        $prompt = "Actúa como experto en laboratorios farmacéuticos de Venezuela y Latinoamérica.\n" .
            "Revisa esta lista de laboratorios y agrupa SOLO los que sean claramente el MISMO laboratorio escrito diferente (abreviatura, typo, variante comercial).\n" .
            "PROHIBIDO agrupar laboratorios competidores o distintos.\n" .
            "Lista:\n" . json_encode($listPayload, JSON_UNESCAPED_UNICODE) . "\n\n" .
            "Responde ÚNICAMENTE un JSON válido (sin markdown) con formato:\n" .
            '[{"winner_id": 1, "loser_ids": [2, 3], "canonical_name": "NOMBRE", "confidence": "high"}]' .
            "\nSi no hay duplicados, responde [].";

        try {
            $response = Http::withHeaders([
                'x-goog-api-key' => $apiKey,
                'Content-Type' => 'application/json',
            ])->timeout(60)->post(
                "https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key={$apiKey}",
                [
                    'contents' => [['parts' => [['text' => $prompt]]]],
                    'generationConfig' => [
                        'temperature' => 0,
                        'responseMimeType' => 'application/json',
                    ],
                ]
            );

            if (!$response->successful()) {
                Log::warning('MasterLaboratoryDeduplicationService: respuesta HTTP no exitosa de Gemini.', [
                    'status' => $response->status(),
                ]);
                return [];
            }

            $rawText = (string) $response->json('candidates.0.content.parts.0.text', '[]');
            $cleaned = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($rawText)) ?? trim($rawText);
            $decoded = json_decode($cleaned, true);

            if (!is_array($decoded)) {
                return [];
            }

            $results = [];
            foreach ($decoded as $entry) {
                $winnerId = (int) ($entry['winner_id'] ?? 0);
                $loserIds = array_map('intval', (array) ($entry['loser_ids'] ?? []));
                if (!isset($byId[$winnerId]) || empty($loserIds)) {
                    continue;
                }

                $losers = [];
                foreach ($loserIds as $lid) {
                    if ($lid !== $winnerId && isset($byId[$lid]) && !$this->isPairRejected($winnerId, $lid, $rejectedPairs)) {
                        $losers[] = [
                            'id' => $lid,
                            'name' => $byId[$lid]['name'],
                            'products_count' => $byId[$lid]['products_count'],
                        ];
                    }
                }

                if (empty($losers)) {
                    continue;
                }

                $results[] = [
                    'source' => 'ai_gemini',
                    'confidence' => strtolower((string) ($entry['confidence'] ?? 'medium')),
                    'canonical_key' => $byId[$winnerId]['key'],
                    'winner_id' => $winnerId,
                    'winner_name' => $byId[$winnerId]['name'],
                    'canonical_name' => $this->laboratoryResolver->formatCanonicalLabName((string) ($entry['canonical_name'] ?? $byId[$winnerId]['name'])),
                    'winner_products' => $byId[$winnerId]['products_count'],
                    'losers' => $losers,
                    'total_products_moved' => array_sum(array_column($losers, 'products_count')),
                ];
            }

            return $results;
        } catch (\Throwable $e) {
            Log::warning('MasterLaboratoryDeduplicationService: excepción llamando a Gemini.', [
                'message' => $e->getMessage(),
            ]);
            return [];
        }
    }
}
