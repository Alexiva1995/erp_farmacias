<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\StandardizationLabActionEnum;
use App\Enums\StandardizationStatusEnum;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ProductNameStandardizationService
{
    public const NAME_SYNC_STATE_CACHE_KEY = 'master_name_standardization_state';
    public const NORMALIZER_TENANT_ID = 'master_normalizer';
    /**
     * Glosario cerrado de formas farmacéuticas para la IA y validación.
     *
     * @var array<int, string>
     */
    private const ALLOWED_FORMS = [
        'TAB', 'CAP', 'AMP', 'JBE', 'SUSP', 'SOL', 'CREM', 'GEL', 'UNG',
        'GOT', 'SUP', 'SOB', 'FCO', 'OVU', 'INJ', 'SPRAY', 'AER', 'LOC',
        'SHAMP', 'JAB', 'POLV', 'PAR', 'VIAL', 'COL', 'POM', 'EMUL', 'ELIX',
        'COMP', 'GRAG', 'CAPS', 'UNI', 'KIT', 'BLIS', 'TUBO', 'BOLSA', 'ESTU',
    ];

    public function __construct(
        private readonly LaboratoryResolverService $laboratoryResolver
    ) {
    }

    /**
     * Normalizar de forma determinista el nombre de un producto al estándar canónico del ERP
     * (mayúsculas limpias, unidades pegadas al número, glosario cerrado de formas farmacéuticas,
     * separador "X " y exclusión del laboratorio dentro del nombre).
     */
    public function normalizeDeterministic(string $name, ?string $laboratory = null): string
    {
        $text = preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);
        if ($text === '') {
            return '';
        }

        $text = str_replace(['¥', '¤'], 'Ñ', $text);
        $text = mb_strtoupper($text, 'UTF-8');

        // Remover fechas de vencimiento incrustadas en el nombre (ej. FV. 07/2029, F.V. 08-2026)
        $text = preg_replace('/\b(?:F\.?\s*V\.?|VENCE|EXP\.?)\s*[:\-]?\s*\d{1,2}[\/\-]\d{2,4}\b/u', '', $text) ?? $text;

        // Normalizar comas decimales en concentraciones (ej. 0,9% -> 0.9%, 4,5 G -> 4.5 G)
        $text = preg_replace('/(\d),(\d)/u', '$1.$2', $text) ?? $text;

        // Limpiar espacios internos en paréntesis: "( BREXIN )" -> "(BREXIN)"
        $text = preg_replace('/\(\s+/u', '(', $text) ?? $text;
        $text = preg_replace('/\s+\)/u', ')', $text) ?? $text;

        // Corregir errores tipográficos frecuentes de catálogos legados
        $typoReplacements = [
            '/\bACETAMINOFEM\b/u' => 'ACETAMINOFEN',
            '/\bMLO\b/u' => 'ML',
            '/\bMINERALUSO\b/u' => 'MINERAL USO',
            '/\bVTAMINA\b/u' => 'VITAMINA',
        ];
        foreach ($typoReplacements as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        // Remover el nombre del laboratorio al final o como token aislado si está presente en el nombre
        if ($laboratory !== null && trim($laboratory) !== '') {
            $labClean = mb_strtoupper(preg_replace('/\s+/u', ' ', trim($laboratory)) ?? '', 'UTF-8');
            $labShort = preg_replace('/\b(LABORATORIOS?|LAB\.?|PRODUCTOS|C\.?A\.?|S\.?A\.?|S\.?R\.?L\.?|MEDICAL GROUP)\b/u', '', $labClean) ?? $labClean;
            $labCandidates = array_unique(array_filter([
                trim($labClean),
                trim(preg_replace('/\s+/u', ' ', $labShort) ?? ''),
            ], static fn (string $c): bool => mb_strlen($c, 'UTF-8') >= 3));

            foreach ($labCandidates as $candidate) {
                $quoted = preg_quote($candidate, '/');
                $withoutLab = preg_replace('/(?:\s*[-–\/]\s*|\s+)' . $quoted . '\b/u', '', $text) ?? $text;
                if (trim($withoutLab) !== '') {
                    $text = trim($withoutLab);
                }
            }
        }

        // Unificar concentraciones compuestas con barra: "180 MG / 5 ML" -> "180MG/5ML", "100 MG / ML" -> "100MG/ML"
        $text = preg_replace('/(\d+(?:\.\d+)?)\s*(MG|MCG|UG|G|GR|ML|CC|UI|MEQ|%)\s*\/\s*(\d+(?:\.\d+)?)\s*(ML|CC|G|GR|L|AMP|TAB|CAP)\b/u', '$1$2/$3$4', $text) ?? $text;
        $text = preg_replace('/(\d+(?:\.\d+)?)\s*(MG|MCG|UG|G|GR|UI|MEQ)\s*\/\s*(ML|CC|G|L)\b/u', '$1$2/$3', $text) ?? $text;

        // Pegar unidades y porcentajes al número: "500 MG" -> "500MG", "5 %" -> "5%", "20 GR" -> "20G"
        $text = preg_replace('/(\d+(?:\.\d+)?)\s*%/u', '$1%', $text) ?? $text;
        $text = preg_replace('/(\d+(?:\.\d+)?)\s*(MG|MCG|UG|ML|CC|UI|MEQ|KG|CM|MM)\b/u', '$1$2', $text) ?? $text;
        $text = preg_replace('/(\d+(?:\.\d+)?)\s*(?:GRS?|GRAMOS?)\b/u', '$1G', $text) ?? $text;
        $text = preg_replace('/(\d+(?:\.\d+)?)\s*G\b/u', '$1G', $text) ?? $text;
        $text = preg_replace('/(\d+(?:\.\d+)?)\s*GR\b/u', '$1G', $text) ?? $text;

        // Separar cantidad pegada antes de aplicar glosario de formas: "X10TABLETAS" -> "X 10 TABLETAS"
        $text = preg_replace('/\bX\s*(\d+(?:\.\d+)?)([A-ZÁÉÍÓÚÑ]+)/u', 'X $1 $2', $text) ?? $text;
        $text = preg_replace('/\bX\s*(\d+(?:\.\d+)?)\b/u', 'X $1', $text) ?? $text;

        // Aplicar glosario cerrado de formas farmacéuticas (ALLOWED_FORMS)
        $formReplacements = [
            '/\bCOMPRIMIDOS?\s+RECUBIERTOS?\b/u' => 'COMP',
            '/\bCOMPRIMIDOS?\s+MASTICABLES?\b/u' => 'COMP',
            '/\bCOMPRIMIDOS?\s+EFERVESCENTES?\b/u' => 'COMP',
            '/\bCOMPRIMIDOS?\b/u' => 'COMP',
            '/\bTABLETAS?\s+RECUBIERTAS?\b/u' => 'TAB',
            '/\bTABLETAS?\s+MASTICABLES?\b/u' => 'TAB',
            '/\bTABLETAS?\s+EFERVESCENTES?\b/u' => 'TAB',
            '/\bTABLETAS?\b/u' => 'TAB',
            '/\bC[AÁ]PSULAS?\s+BLANDAS?\b/u' => 'CAP',
            '/\bC[AÁ]PSULAS?\b/u' => 'CAP',
            '/\bAMPOLLAS?\b/u' => 'AMP',
            '/\bJARABES?\b/u' => 'JBE',
            '/\bSUSPENSI[OÓ]N(?:ES)?\b/u' => 'SUSP',
            '/\bSOLUCI[OÓ]N(?:ES)?\b/u' => 'SOL',
            '/\bCREMAS?\b/u' => 'CREM',
            '/\bUNG[UÜ]ENTOS?\b/u' => 'UNG',
            '/\bGOTAS?\b/u' => 'GOT',
            '/\bSUPOSITORIOS?\b/u' => 'SUP',
            '/\bSOBRES?\b/u' => 'SOB',
            '/\bFRASCOS?\b/u' => 'FCO',
            '/\b[OÓ]VULOS?\b/u' => 'OVU',
            '/\bINYECTABLES?\b/u' => 'INJ',
            '/\bLOCI[OÓ]N(?:ES)?\b/u' => 'LOC',
            '/\b(?:SHAMPOO|CHAMP[UÚ])\b/u' => 'SHAMP',
            '/\bJAB[OÓ]N(?:ES)?\b/u' => 'JAB',
            '/\bPOLVOS?\b/u' => 'POLV',
            '/\bPOMADAS?\b/u' => 'POM',
            '/\bEMULSI[OÓ]N(?:ES)?\b/u' => 'EMUL',
            '/\bELIXIR(?:ES)?\b/u' => 'ELIX',
            '/\bGRAGEAS?\b/u' => 'GRAG',
            '/\bBL[IÍ]STER(?:ES)?\b/u' => 'BLIS',
            '/\bUNIDADES\b/u' => 'UNI',
        ];
        foreach ($formReplacements as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        // Normalizar separador de cantidad: "X10TAB" -> "X 10 TAB", "X10" -> "X 10", "X 10" -> "X 10"
        $text = preg_replace('/\bX\s*(\d+(?:\.\d+)?)(TAB|COMP|CAP|AMP|SOB|UNI|ML|G|CC)?\b/u', 'X $1 $2', $text) ?? $text;
        $text = preg_replace('/\bX\s+(\d+(?:\.\d+)?)\s+(ML|G|CC)\b/u', 'X $1$2', $text) ?? $text;

        // Colapsar espacios y limpiar puntuación residual en bordes
        $text = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);
        $text = trim($text, " -–/|.,;:");

        return mb_substr($text, 0, 255);
    }

    /**
     * Normalizar principio activo en mayúsculas y sin tildes.
     */
    public function normalizeActiveIngredient(?string $value): ?string
    {
        $clean = $this->cleanActiveIngredient($value);
        if ($clean === null) {
            return null;
        }

        $clean = preg_replace('/\bACETAMINOFEM\b/u', 'ACETAMINOFEN', $clean) ?? $clean;
        return mb_substr($clean, 0, 255);
    }

    /**
     * Obtener el nombre de la conexión al catálogo maestro sin fallback silencioso a central.
     */
    public function getMasterConnection(): string
    {
        $conn = 'master_catalog';
        try {
            if (config("database.connections.{$conn}") && Schema::connection($conn)->hasTable('products')) {
                return $conn;
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("ProductNameStandardizationService: conexión '{$conn}' no disponible: " . $e->getMessage());
            throw new \RuntimeException("La conexión '{$conn}' no está disponible.");
        }

        \Illuminate\Support\Facades\Log::warning("ProductNameStandardizationService: tabla 'products' no disponible en '{$conn}'.");
        throw new \RuntimeException("La conexión '{$conn}' no está inicializada.");
    }

    /**
     * Asegurar que la tabla de staging exista en la conexión indicada.
     */
    public function ensureStagingTableExists(?string $connection = null): void
    {
        $conn = $connection ?? $this->getMasterConnection();

        if (Schema::connection($conn)->hasTable('product_name_standardizations')) {
            return;
        }

        Schema::connection($conn)->create('product_name_standardizations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id')->unique();
            $table->string('barcode', 100)->nullable()->index();
            $table->string('original_name', 500);
            $table->string('proposed_name', 500)->nullable();
            $table->string('original_active_ingredient', 500)->nullable();
            $table->string('proposed_active_ingredient', 500)->nullable();
            $table->unsignedBigInteger('original_laboratory_id')->nullable();
            $table->string('extracted_laboratory', 255)->nullable();
            $table->unsignedBigInteger('resolved_laboratory_id')->nullable();
            $table->string('proposed_laboratory_name', 255)->nullable()->index();
            $table->string('lab_action', 40)->default(StandardizationLabActionEnum::None->value)->index();
            $table->string('confidence', 20)->default('low')->index();
            $table->json('validation_flags')->nullable();
            $table->string('status', 30)->default(StandardizationStatusEnum::Pending->value)->index();
            $table->string('batch_id', 64)->nullable()->index();
            $table->text('notes')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Resolver la lista de códigos de barras excluidos desde tenants, BDs hermanas o archivo CSV/TXT.
     *
     * @param array<int, string> $excludeTenants IDs, nombres de BD o dominios (ej: victoriadoreshop.com)
     * @param array<int, string> $excludeDbs Nombres de bases de datos MySQL hermanas
     * @return array{barcodes: array<string, true>, sources: array<int, string>}
     */
    public function resolveExcludedBarcodes(
        array $excludeTenants = [],
        array $excludeDbs = [],
        ?string $excludeBarcodesFile = null,
        ?string $excludeDbUser = null,
        ?string $excludeDbPass = null
    ): array {
        $barcodes = [];
        $sources = [];
        $centralConn = config('tenancy.database.central_connection', 'mysql');

        // 1. Resolver códigos desde tenants registrados en la BD central
        $tenantFilters = array_values(array_filter(array_map('trim', $excludeTenants)));
        if (!empty($tenantFilters) && Schema::connection($centralConn)->hasTable('tenants')) {
            $tenants = \App\Models\Tenant::on($centralConn)->with('domains')->get();

            foreach ($tenants as $tenant) {
                $dbName = (string) ($tenant->tenancy_db_name ?? $tenant->getAttribute('tenancy_db_name') ?? '');
                $domains = $tenant->domains->pluck('domain')->map(static fn ($d): string => strtolower((string) $d))->toArray();
                $matched = false;

                foreach ($tenantFilters as $filter) {
                    $needle = strtolower($filter);
                    if (
                        strtolower((string) $tenant->id) === $needle
                        || ($dbName !== '' && strtolower($dbName) === $needle)
                        || in_array($needle, $domains, true)
                        || count(array_filter($domains, static fn (string $d): bool => str_contains($d, $needle))) > 0
                    ) {
                        $matched = true;
                        break;
                    }
                }

                if (!$matched || $dbName === '') {
                    continue;
                }

                $loaded = $this->loadBarcodesFromDatabase($dbName, $centralConn);
                foreach ($loaded as $bc) {
                    $barcodes[$bc] = true;
                }
                $sources[] = "tenant:{$tenant->id} ({$dbName}: " . count($loaded) . ')';
            }
        }

        // 2. Resolver códigos desde bases de datos MySQL externas/hermanas
        foreach (array_values(array_filter(array_map('trim', $excludeDbs))) as $dbName) {
            $loaded = $this->loadBarcodesFromDatabase($dbName, $centralConn, $excludeDbUser, $excludeDbPass);
            foreach ($loaded as $bc) {
                $barcodes[$bc] = true;
            }
            $sources[] = "db:{$dbName} (" . count($loaded) . ')';
        }

        // 3. Resolver códigos desde archivo CSV o TXT (uno por línea o columna barcode)
        if ($excludeBarcodesFile !== null && trim($excludeBarcodesFile) !== '') {
            $path = trim($excludeBarcodesFile);
            if (!is_readable($path)) {
                throw new \RuntimeException("No se pudo leer el archivo de exclusión de códigos: {$path}");
            }

            $loaded = $this->loadBarcodesFromFile($path);
            foreach ($loaded as $bc) {
                $barcodes[$bc] = true;
            }
            $sources[] = "file:{$path} (" . count($loaded) . ')';
        }

        return [
            'barcodes' => $barcodes,
            'sources' => $sources,
        ];
    }

    /**
     * Asegurar que la columna is_name_locked exista en la tabla products de la conexión indicada.
     */
    public function ensureLockColumnExists(?string $connection = null): void
    {
        $conn = $connection ?? $this->getMasterConnection();

        if (!Schema::connection($conn)->hasTable('products') || Schema::connection($conn)->hasColumn('products', 'is_name_locked')) {
            return;
        }

        Schema::connection($conn)->table('products', function (Blueprint $table) {
            $table->boolean('is_name_locked')->default(false)->index();
        });
    }

    /**
     * Bloquear o desbloquear productos en la conexión indicada según lista de códigos de barras.
     *
     * @param array<int, string> $barcodes
     * @return array{total_barcodes: int, matched: int, updated: int}
     */
    public function lockProductsByBarcodes(
        array $barcodes,
        ?string $connection = null,
        bool $unlock = false
    ): array {
        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureLockColumnExists($conn);

        $cleanBarcodes = array_values(array_unique(array_filter(array_map('trim', $barcodes))));
        if (empty($cleanBarcodes)) {
            return ['total_barcodes' => 0, 'matched' => 0, 'updated' => 0];
        }

        $targetValue = !$unlock;
        $matched = 0;
        $updated = 0;

        foreach (array_chunk($cleanBarcodes, 500) as $chunk) {
            $matched += (int) DB::connection($conn)
                ->table('products')
                ->whereIn('barcode', $chunk)
                ->count();

            $updated += (int) DB::connection($conn)
                ->table('products')
                ->whereIn('barcode', $chunk)
                ->where('is_name_locked', '!=', $targetValue)
                ->update([
                    'is_name_locked' => $targetValue,
                    'updated_at' => now(),
                ]);
        }

        return [
            'total_barcodes' => count($cleanBarcodes),
            'matched' => $matched,
            'updated' => $updated,
        ];
    }

    /**
     * Obtener un lote de productos pendientes de procesar en staging (ordenado del más nuevo al más viejo).
     *
     * @param array<string, true> $excludedBarcodes Mapa de códigos de barras a omitir
     * @return Collection<int, object>
     */
    public function fetchPendingProducts(
        int $limit,
        ?string $connection = null,
        array $excludedBarcodes = []
    ): Collection {
        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureStagingTableExists($conn);

        $hasLabs = Schema::connection($conn)->hasTable('laboratories');
        $hasLockColumn = Schema::connection($conn)->hasColumn('products', 'is_name_locked');
        $collected = collect();
        $lastId = null;
        $scanChunkSize = max($limit, 500);

        while ($collected->count() < $limit) {
            $query = DB::connection($conn)
                ->table('products as p')
                ->leftJoin('product_name_standardizations as s', 's.product_id', '=', 'p.id')
                ->whereNull('s.id')
                ->whereNotNull('p.name')
                ->whereRaw("TRIM(p.name) != ''")
                ->where('p.name', '!=', '.')
                ->orderByDesc('p.id')
                ->limit($scanChunkSize);

            if ($hasLockColumn) {
                $query->where('p.is_name_locked', false);
            }

            if ($lastId !== null) {
                $query->where('p.id', '<', $lastId);
            }

            if ($hasLabs) {
                $query->leftJoin('laboratories as l', 'l.id', '=', 'p.laboratory_id')
                    ->select([
                        'p.id',
                        'p.barcode',
                        'p.name',
                        'p.active_ingredient',
                        'p.laboratory_id',
                        'l.name as laboratory_name',
                        'p.presentation',
                        'p.unit_of_measure',
                        'p.description',
                    ]);
            } else {
                $query->select([
                    'p.id',
                    'p.barcode',
                    'p.name',
                    'p.active_ingredient',
                    'p.laboratory_id',
                    DB::raw('NULL as laboratory_name'),
                    'p.presentation',
                    'p.unit_of_measure',
                    'p.description',
                ]);
            }

            $batch = $query->get();
            if ($batch->isEmpty()) {
                break;
            }

            foreach ($batch as $row) {
                $lastId = (int) $row->id;
                $barcode = $row->barcode !== null ? trim((string) $row->barcode) : '';

                // Saltar productos cuyo código de barras pertenece a un catálogo protegido
                if ($barcode !== '' && isset($excludedBarcodes[$barcode])) {
                    continue;
                }

                $collected->push($row);
                if ($collected->count() >= $limit) {
                    break;
                }
            }
        }

        return $collected;
    }

    /**
     * Procesar un lote de productos contra Gemini, validar reglas duras y preparar resultados.
     *
     * @param Collection<int, object> $products
     * @return array<int, array<string, mixed>>
     */
    public function processBatch(
        Collection $products,
        string $apiKey,
        string $batchId,
        ?string $connection = null
    ): array {
        if ($products->isEmpty()) {
            return [];
        }

        $conn = $connection ?? $this->getMasterConnection();
        if (!$this->laboratoryResolver->isLoaded()) {
            $this->laboratoryResolver->loadFromConnection($conn);
        }

        $productsById = $products->keyBy('id');

        // Preparar payload con pista previa de laboratorio detectado por reglas deterministas
        $payload = $products->map(function (object $product): array {
            $detectedLab = $this->laboratoryResolver->findLaboratoryInText(
                (string) $product->name,
                $product->laboratory_name ? (string) $product->laboratory_name : null
            );

            return [
                'id' => (int) $product->id,
                'name' => trim((string) $product->name),
                'active_ingredient' => $product->active_ingredient ? trim((string) $product->active_ingredient) : null,
                'current_laboratory' => $product->laboratory_name ? trim((string) $product->laboratory_name) : null,
                'detected_lab_hint' => $detectedLab,
                'presentation' => $product->presentation ? trim((string) $product->presentation) : null,
                'unit_of_measure' => $product->unit_of_measure ? trim((string) $product->unit_of_measure) : null,
            ];
        })->values()->toArray();

        $aiItems = $this->callGeminiWithBackoff($payload, $apiKey);
        if ($aiItems === null) {
            return [];
        }

        $results = [];
        $now = now();

        foreach ($aiItems as $item) {
            if (!isset($item['id']) || !$productsById->has((int) $item['id'])) {
                continue;
            }

            $product = $productsById->get((int) $item['id']);
            $originalName = trim((string) $product->name);
            $proposedName = $this->cleanProposedName((string) ($item['standardized_name'] ?? ''));
            $proposedIngredient = $this->cleanActiveIngredient($item['active_ingredient'] ?? null);
            $extractedLab = isset($item['extracted_laboratory']) && is_string($item['extracted_laboratory'])
                ? trim($item['extracted_laboratory'])
                : null;
            $confidence = $this->normalizeConfidence((string) ($item['confidence'] ?? 'low'));

            // Resolver acción sobre el laboratorio (conservar, asignar existente, crear o conflicto)
            $labResolution = $this->laboratoryResolver->resolveAction(
                $product->laboratory_id !== null ? (int) $product->laboratory_id : null,
                $extractedLab,
                $originalName
            );

            // Ejecutar validaciones deterministas post-IA
            $flags = $this->validateProposal(
                $originalName,
                $proposedName,
                $product->laboratory_name ? (string) $product->laboratory_name : null,
                $extractedLab,
                $labResolution['flag']
            );

            $status = ($confidence === 'high' && empty($flags))
                ? StandardizationStatusEnum::Approved->value
                : StandardizationStatusEnum::NeedsReview->value;

            $results[] = [
                'product_id' => (int) $product->id,
                'barcode' => $product->barcode ? trim((string) $product->barcode) : null,
                'original_name' => $originalName,
                'proposed_name' => $proposedName !== '' ? $proposedName : null,
                'original_active_ingredient' => $product->active_ingredient ? trim((string) $product->active_ingredient) : null,
                'proposed_active_ingredient' => $proposedIngredient,
                'original_laboratory_id' => $product->laboratory_id !== null ? (int) $product->laboratory_id : null,
                'extracted_laboratory' => ($extractedLab !== null && $extractedLab !== '') ? Str::upper($extractedLab) : null,
                'resolved_laboratory_id' => $labResolution['resolved_laboratory_id'],
                'proposed_laboratory_name' => $labResolution['proposed_laboratory_name'],
                'lab_action' => $labResolution['action']->value,
                'confidence' => $confidence,
                'validation_flags' => json_encode($flags, JSON_UNESCAPED_UNICODE),
                'status' => $status,
                'batch_id' => $batchId,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $results;
    }

    /**
     * Persistir resultados en la tabla de staging product_name_standardizations.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public function saveStagingResults(array $rows, ?string $connection = null): void
    {
        if (empty($rows)) {
            return;
        }

        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureStagingTableExists($conn);

        DB::connection($conn)
            ->table('product_name_standardizations')
            ->upsert(
                $rows,
                ['product_id'],
                [
                    'barcode',
                    'original_name',
                    'proposed_name',
                    'original_active_ingredient',
                    'proposed_active_ingredient',
                    'original_laboratory_id',
                    'extracted_laboratory',
                    'resolved_laboratory_id',
                    'proposed_laboratory_name',
                    'lab_action',
                    'confidence',
                    'validation_flags',
                    'status',
                    'batch_id',
                    'updated_at',
                ]
            );
    }

    /**
     * Aplicar en products y laboratories los registros aprobados en staging.
     *
     * @param array<string, true> $excludedBarcodes Mapa de códigos de barras protegidos a omitir
     * @return array{applied: int, labs_created: int, labs_assigned: int, skipped: int}
     */
    public function applyApproved(
        bool $createMissingLabs = true,
        ?string $connection = null,
        array $excludedBarcodes = []
    ): array {
        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureStagingTableExists($conn);
        $this->laboratoryResolver->loadFromConnection($conn);

        $rows = DB::connection($conn)
            ->table('product_name_standardizations')
            ->where('status', StandardizationStatusEnum::Approved->value)
            ->whereNull('applied_at')
            ->orderByDesc('product_id')
            ->get();

        $applied = 0;
        $labsCreated = 0;
        $labsAssigned = 0;
        $skipped = 0;

        $hasLockColumn = Schema::connection($conn)->hasColumn('products', 'is_name_locked');
        $lockedIds = [];
        if ($hasLockColumn) {
            $lockedIds = DB::connection($conn)
                ->table('products')
                ->where('is_name_locked', true)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->flip()
                ->toArray();
        }

        /** @var array<string, int> $newLabsCache */
        $newLabsCache = [];

        foreach ($rows as $row) {
            if (isset($lockedIds[(int) $row->product_id])) {
                $skipped++;
                continue;
            }

            $barcode = $row->barcode !== null ? trim((string) $row->barcode) : '';
            if ($barcode !== '' && isset($excludedBarcodes[$barcode])) {
                $skipped++;
                continue;
            }

            if (empty($row->proposed_name)) {
                $skipped++;
                continue;
            }

            $labIdToAssign = null;
            $labAction = StandardizationLabActionEnum::tryFrom((string) $row->lab_action);

            if ($labAction === StandardizationLabActionEnum::AssignExisting && !empty($row->resolved_laboratory_id)) {
                $labIdToAssign = (int) $row->resolved_laboratory_id;
            } elseif ($labAction === StandardizationLabActionEnum::CreateNew && !empty($row->proposed_laboratory_name)) {
                if (!$createMissingLabs) {
                    $skipped++;
                    continue;
                }

                $normalizedNew = $this->laboratoryResolver->normalize((string) $row->proposed_laboratory_name);
                if (isset($newLabsCache[$normalizedNew])) {
                    $labIdToAssign = $newLabsCache[$normalizedNew];
                } else {
                    $existing = $this->laboratoryResolver->findExisting((string) $row->proposed_laboratory_name);
                    if ($existing !== null) {
                        $labIdToAssign = $existing['id'];
                        $newLabsCache[$normalizedNew] = $labIdToAssign;
                    } else {
                        $labIdToAssign = (int) DB::connection($conn)->table('laboratories')->insertGetId([
                            'name' => $this->laboratoryResolver->formatCanonicalLabName((string) $row->proposed_laboratory_name),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $newLabsCache[$normalizedNew] = $labIdToAssign;
                        $labsCreated++;
                    }
                }
            }

            $updatePayload = [
                'name' => (string) $row->proposed_name,
                'updated_at' => now(),
            ];

            // Solo actualizar active_ingredient si el producto no lo tenía o estaba vacío
            if (
                ($row->original_active_ingredient === null || trim((string) $row->original_active_ingredient) === '')
                && !empty($row->proposed_active_ingredient)
            ) {
                $updatePayload['active_ingredient'] = (string) $row->proposed_active_ingredient;
            }

            if ($labIdToAssign !== null) {
                $updatePayload['laboratory_id'] = $labIdToAssign;
                $labsAssigned++;
            }

            DB::connection($conn)->transaction(function () use ($conn, $row, $updatePayload, $labIdToAssign): void {
                DB::connection($conn)
                    ->table('products')
                    ->where('id', $row->product_id)
                    ->update($updatePayload);

                $stagingUpdate = [
                    'status' => StandardizationStatusEnum::Applied->value,
                    'applied_at' => now(),
                    'updated_at' => now(),
                ];

                if ($labIdToAssign !== null) {
                    $stagingUpdate['resolved_laboratory_id'] = $labIdToAssign;
                }

                DB::connection($conn)
                    ->table('product_name_standardizations')
                    ->where('id', $row->id)
                    ->update($stagingUpdate);
            });

            $applied++;
        }

        return [
            'applied' => $applied,
            'labs_created' => $labsCreated,
            'labs_assigned' => $labsAssigned,
            'skipped' => $skipped,
        ];
    }

    /**
     * Obtener resumen de registros en staging agrupados por estado y acción de laboratorio.
     *
     * @return array{by_status: array<string, int>, by_lab_action: array<string, int>, new_labs: array<int, string>}
     */
    public function getStagingSummary(?string $connection = null): array
    {
        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureStagingTableExists($conn);

        $byStatus = DB::connection($conn)
            ->table('product_name_standardizations')
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(static fn ($v): int => (int) $v)
            ->toArray();

        $byLabAction = DB::connection($conn)
            ->table('product_name_standardizations')
            ->selectRaw('lab_action, COUNT(*) as total')
            ->groupBy('lab_action')
            ->pluck('total', 'lab_action')
            ->map(static fn ($v): int => (int) $v)
            ->toArray();

        $newLabs = DB::connection($conn)
            ->table('product_name_standardizations')
            ->where('lab_action', StandardizationLabActionEnum::CreateNew->value)
            ->whereNull('applied_at')
            ->whereNotNull('proposed_laboratory_name')
            ->distinct()
            ->orderBy('proposed_laboratory_name')
            ->pluck('proposed_laboratory_name')
            ->toArray();

        return [
            'by_status' => $byStatus,
            'by_lab_action' => $byLabAction,
            'new_labs' => $newLabs,
        ];
    }

    /**
     * Exportar a CSV los registros que requieren revisión manual.
     */
    public function exportNeedsReviewCsv(string $filePath, ?string $connection = null): int
    {
        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureStagingTableExists($conn);

        $rows = DB::connection($conn)
            ->table('product_name_standardizations')
            ->where('status', StandardizationStatusEnum::NeedsReview->value)
            ->orderBy('id')
            ->get();

        $dir = dirname($filePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $handle = fopen($filePath, 'w');
        if ($handle === false) {
            throw new \RuntimeException("No se pudo abrir el archivo CSV para escritura: {$filePath}");
        }

        // Escribir BOM UTF-8 para correcta visualización en Excel
        fwrite($handle, "\xEF\xBB\xBF");

        fputcsv($handle, [
            'product_id',
            'barcode',
            'original_name',
            'proposed_name',
            'original_active_ingredient',
            'proposed_active_ingredient',
            'original_laboratory_id',
            'extracted_laboratory',
            'proposed_laboratory_name',
            'lab_action',
            'confidence',
            'validation_flags',
        ]);

        foreach ($rows as $row) {
            fputcsv($handle, [
                $row->product_id,
                $row->barcode,
                $row->original_name,
                $row->proposed_name,
                $row->original_active_ingredient,
                $row->proposed_active_ingredient,
                $row->original_laboratory_id,
                $row->extracted_laboratory,
                $row->proposed_laboratory_name,
                $row->lab_action,
                $row->confidence,
                $row->validation_flags,
            ]);
        }

        fclose($handle);

        return $rows->count();
    }

    /**
     * Ejecutar llamada a Gemini 2.5 Flash con reintentos y backoff exponencial ante 429/503.
     *
     * @param array<int, array<string, mixed>> $productsPayload
     * @return array<int, array<string, mixed>>|null
     */
    private function callGeminiWithBackoff(array $productsPayload, string $apiKey): ?array
    {
        $prompt = $this->buildPrompt($productsPayload);
        $backoffDelays = [5, 15, 45];
        $maxAttempts = count($backoffDelays);

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            try {
                $response = Http::withHeaders([
                    'x-goog-api-key' => $apiKey,
                    'Content-Type' => 'application/json',
                ])->timeout(60)->post(
                    "https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key={$apiKey}",
                    [
                        'contents' => [
                            [
                                'parts' => [
                                    ['text' => $prompt],
                                ],
                            ],
                        ],
                        'generationConfig' => [
                            'temperature' => 0,
                            'responseMimeType' => 'application/json',
                        ],
                    ]
                );

                if ($response->successful()) {
                    $resultText = (string) $response->json('candidates.0.content.parts.0.text', '');
                    $cleanedJson = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', trim($resultText)) ?? trim($resultText);
                    $decoded = json_decode($cleanedJson, true);

                    if (is_array($decoded)) {
                        return $decoded;
                    }

                    Log::warning('ProductNameStandardizationService: respuesta JSON inválida de Gemini.', [
                        'sample' => mb_substr($cleanedJson, 0, 500),
                    ]);
                } elseif (in_array($response->status(), [429, 503], true)) {
                    $retryAfter = (int) ($response->header('Retry-After') ?: $backoffDelays[$attempt]);
                    sleep(max(1, min($retryAfter, 60)));
                    continue;
                } else {
                    Log::error('ProductNameStandardizationService: error HTTP de Gemini.', [
                        'status' => $response->status(),
                        'body' => mb_substr($response->body(), 0, 500),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::warning('ProductNameStandardizationService: excepción llamando a Gemini.', [
                    'attempt' => $attempt + 1,
                    'message' => $e->getMessage(),
                ]);
            }

            if ($attempt < $maxAttempts - 1) {
                sleep($backoffDelays[$attempt]);
            }
        }

        return null;
    }

    /**
     * Construir el prompt canónico con glosario cerrado y reglas anti-alucinación.
     *
     * @param array<int, array<string, mixed>> $productsPayload
     */
    private function buildPrompt(array $productsPayload): string
    {
        $forms = implode(', ', self::ALLOWED_FORMS);
        $jsonPayload = json_encode($productsPayload, JSON_UNESCAPED_UNICODE);

        return <<<PROMPT
Actúa como un Farmacéutico Experto en estandarización de catálogos ERP en Venezuela.
Debes normalizar cada producto al formato canónico exacto:

PLANTILLAS:
- Sólidos orales: [NOMBRE] [DOSIS] [FORMA] X [CANTIDAD]
  Ejemplo: "DICLOFENAC POTASICO 50 MG TAB X10 GENVEN" -> "DICLOFENAC POTÁSICO 50MG TAB X 10"
- Líquidos/suspensiones/gotas: [NOMBRE] [CONCENTRACIÓN] [FORMA] X [VOLUMEN]
  Ejemplo: "AMOXICILINA 250MG/5ML SUSPENSION 60 ML CALOX" -> "AMOXICILINA 250MG/5ML SUSP X 60ML"
- Tópicos: [NOMBRE] [CONCENTRACIÓN] [FORMA] X [PESO]
  Ejemplo: "BETAMETASONA 0.05% CREMA 15 GR" -> "BETAMETASONA 0.05% CREM X 15G"
- Misceláneos/insumos: [MARCA/PRODUCTO] [VARIANTE/TALLA] X [CANTIDAD/CONTENIDO]

REGLAS OBLIGATORIAS:
1. PROHIBIDO incluir el nombre o abreviatura del laboratorio fabricante dentro de "standardized_name".
2. Si el nombre original contiene un laboratorio (ej: GENVEN, OFTALMI, CALOX, ELTER, MK, LA SANTÉ, LAB. X, o el indicado en "detected_lab_hint" / "current_laboratory"), EXTRAELO y devuélvelo en "extracted_laboratory" (sin C.A., S.A., LAB.). Si no hay laboratorio en el nombre original, devuelve null.
3. Usa MAYÚSCULAS con tildes españolas correctas en "standardized_name".
4. En "active_ingredient", devuelve el principio activo en MAYÚSCULAS SIN tildes (ej: "DICLOFENAC POTASICO"), o null si no aplica (misceláneos/cosméticos).
5. Usa unidades pegadas al número (50MG, 500MG, 60ML, 15G, 250MG/5ML) y separador "X " con espacios (X 10, X 30, X 60ML).
6. Usa únicamente formas farmacéuticas del glosario cerrado: {$forms}.
7. ANTI-ALUCINACIÓN: PROHIBIDO inventar dosis, concentraciones, formas o cantidades (X N) que no estén presentes en los datos del producto. Si el producto es ambiguo o está truncado, marca "confidence" como "medium" o "low".

PRODUCTOS A PROCESAR:
{$jsonPayload}

RESPUESTA: Devuelve ÚNICAMENTE un arreglo JSON válido (sin markdown, sin texto adicional), un objeto por producto con estas claves exactas:
[{"id": 1, "standardized_name": "...", "active_ingredient": "...", "extracted_laboratory": null, "confidence": "high"}]
PROMPT;
    }

    /**
     * Ejecutar validaciones deterministas post-IA (cero laboratorios, números intactos, anti-invención).
     *
     * @return array<int, string>
     */
    private function validateProposal(
        string $originalName,
        string $proposedName,
        ?string $currentLabName,
        ?string $extractedLab,
        ?string $labFlag
    ): array {
        $flags = [];

        if ($labFlag !== null) {
            $flags[] = $labFlag;
        }

        if ($proposedName === '') {
            $flags[] = 'empty_proposed_name';
            return $flags;
        }

        // Regla 0: Detectar nombres basura, solo numéricos o demasiado cortos (ej. "01")
        $alphaNum = preg_replace('/[^A-ZÁÉÍÓÚÑ0-9]/u', '', $proposedName) ?? '';
        if (mb_strlen($alphaNum, 'UTF-8') < 3 || preg_match('/^\d+$/', $alphaNum) === 1) {
            $flags[] = 'invalid_short_name';
        }

        // Regla 1: Ningún laboratorio debe permanecer dentro de proposed_name
        $labInProposed = $this->laboratoryResolver->findLaboratoryInText($proposedName, $extractedLab);
        if ($labInProposed === null && $currentLabName !== null) {
            $labInProposed = $this->laboratoryResolver->findLaboratoryInText($proposedName, $currentLabName);
        }
        if ($labInProposed !== null) {
            $flags[] = 'contains_laboratory:' . $labInProposed;
        }

        // Regla 2: Integridad numérica (ningún número del original debe perderse o alterarse)
        $origNumbers = $this->extractNumbers($originalName);
        $propNumbers = $this->extractNumbers($proposedName);

        foreach ($origNumbers as $num) {
            if (!in_array($num, $propNumbers, true)) {
                $flags[] = 'missing_number:' . $num;
            }
        }

        // Regla 3: Anti-invención de cantidad (X N) si el original no tenía esa cantidad
        if (preg_match('/\bX\s*(\d+(?:\.\d+)?)\b/u', $proposedName, $match)) {
            $proposedQty = $this->normalizeNumber($match[1]);
            if (!in_array($proposedQty, $origNumbers, true)) {
                $flags[] = 'invented_quantity:' . $proposedQty;
            }
        }

        return array_values(array_unique($flags));
    }

    /**
     * Extraer todos los valores numéricos normalizados de una cadena.
     *
     * @return array<int, string>
     */
    private function extractNumbers(string $text): array
    {
        if (!preg_match_all('/\d+(?:[.,]\d+)?/u', $text, $matches)) {
            return [];
        }

        $numbers = [];
        foreach ($matches[0] as $raw) {
            $numbers[] = $this->normalizeNumber($raw);
        }

        return array_values(array_unique($numbers));
    }

    /**
     * Normalizar un número textual (coma -> punto, quitar ceros innecesarios).
     */
    private function normalizeNumber(string $raw): string
    {
        $normalized = str_replace(',', '.', trim($raw));
        if (str_contains($normalized, '.')) {
            $normalized = rtrim(rtrim($normalized, '0'), '.');
        }

        if ($normalized === '') {
            return '0';
        }

        $trimmed = ltrim($normalized, '0');
        return $trimmed !== '' ? $trimmed : '0';
    }

    /**
     * Limpiar formato básico del nombre propuesto.
     */
    private function cleanProposedName(string $name): string
    {
        $clean = preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);
        return mb_strtoupper($clean, 'UTF-8');
    }

    /**
     * Limpiar principio activo en mayúsculas y sin tildes.
     */
    private function cleanActiveIngredient(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $clean = trim($value);
        if ($clean === '') {
            return null;
        }

        $clean = Str::upper(Str::ascii($clean));
        return preg_replace('/\s+/u', ' ', $clean) ?? $clean;
    }

    /**
     * Normalizar valor de confianza devuelto por la IA.
     */
    private function normalizeConfidence(string $confidence): string
    {
        $lower = strtolower(trim($confidence));
        return in_array($lower, ['high', 'medium', 'low'], true) ? $lower : 'low';
    }

    /**
     * Cargar códigos de barras no vacíos desde otra base de datos MySQL en el servidor.
     *
     * @return array<int, string>
     */
    private function loadBarcodesFromDatabase(
        string $dbName,
        string $centralConn,
        ?string $customUser = null,
        ?string $customPass = null
    ): array {
        $connName = 'exclude_src_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $dbName);
        $baseConfig = config("database.connections.{$centralConn}");
        if (!is_array($baseConfig)) {
            return [];
        }

        $customConfig = array_merge($baseConfig, ['database' => $dbName]);
        if ($customUser !== null && trim($customUser) !== '') {
            $customConfig['username'] = trim($customUser);
            $customConfig['password'] = $customPass ?? '';
        }

        config(["database.connections.{$connName}" => $customConfig]);
        DB::purge($connName);

        try {
            if (!Schema::connection($connName)->hasTable('products')) {
                return [];
            }

            return DB::connection($connName)
                ->table('products')
                ->whereNotNull('barcode')
                ->whereRaw("TRIM(barcode) != ''")
                ->distinct()
                ->pluck('barcode')
                ->map(static fn ($bc): string => trim((string) $bc))
                ->filter()
                ->values()
                ->toArray();
        } catch (\Throwable $e) {
            Log::warning("ProductNameStandardizationService: no se pudo leer códigos excluidos desde BD {$dbName}.", [
                'message' => $e->getMessage(),
            ]);
            return [];
        } finally {
            DB::purge($connName);
        }
    }

    /**
     * Cargar códigos de barras desde un archivo CSV o TXT.
     *
     * @return array<int, string>
     */
    private function loadBarcodesFromFile(string $path): array
    {
        $barcodes = [];
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return [];
        }

        $barcodeColumnIndex = 0;
        $firstLine = fgetcsv($handle);
        if (is_array($firstLine)) {
            $normalizedHeaders = array_map(
                static fn ($h): string => strtolower(trim((string) $h)),
                $firstLine
            );
            $foundIdx = array_search('barcode', $normalizedHeaders, true);
            if ($foundIdx !== false) {
                $barcodeColumnIndex = (int) $foundIdx;
            } else {
                $firstVal = trim((string) ($firstLine[0] ?? ''));
                if ($firstVal !== '') {
                    $barcodes[] = $firstVal;
                }
            }
        }

        while (($row = fgetcsv($handle)) !== false) {
            $value = trim((string) ($row[$barcodeColumnIndex] ?? ''));
            if ($value !== '') {
                $barcodes[] = $value;
            }
        }

        fclose($handle);

        return array_values(array_unique($barcodes));
    }

    /**
     * Procesar un lote de productos usando únicamente reglas deterministas (sin IA).
     *
     * @param Collection<int, object> $products
     * @return array<int, array<string, mixed>>
     */
    public function processDeterministicBatch(
        Collection $products,
        string $batchId,
        ?string $connection = null
    ): array {
        if ($products->isEmpty()) {
            return [];
        }

        $conn = $connection ?? $this->getMasterConnection();
        if (!$this->laboratoryResolver->isLoaded()) {
            $this->laboratoryResolver->loadFromConnection($conn);
        }

        $results = [];
        $now = now();

        foreach ($products as $product) {
            $originalName = trim((string) $product->name);
            $currentLab = $product->laboratory_name ? (string) $product->laboratory_name : null;
            $detectedLab = $this->laboratoryResolver->findLaboratoryInText($originalName, $currentLab);
            $proposedName = $this->normalizeDeterministic($originalName, $detectedLab ?? $currentLab);
            $proposedIngredient = $this->normalizeActiveIngredient(
                $product->active_ingredient ? (string) $product->active_ingredient : null
            );

            $labResolution = $this->laboratoryResolver->resolveAction(
                $product->laboratory_id !== null ? (int) $product->laboratory_id : null,
                $detectedLab,
                $originalName
            );

            $flags = $this->validateProposal(
                $originalName,
                $proposedName,
                $currentLab,
                $detectedLab,
                $labResolution['flag']
            );

            $status = empty($flags)
                ? StandardizationStatusEnum::Approved->value
                : StandardizationStatusEnum::NeedsReview->value;

            $results[] = [
                'product_id' => (int) $product->id,
                'barcode' => $product->barcode ? trim((string) $product->barcode) : null,
                'original_name' => $originalName,
                'proposed_name' => $proposedName !== '' ? $proposedName : null,
                'original_active_ingredient' => $product->active_ingredient ? trim((string) $product->active_ingredient) : null,
                'proposed_active_ingredient' => $proposedIngredient,
                'original_laboratory_id' => $product->laboratory_id !== null ? (int) $product->laboratory_id : null,
                'extracted_laboratory' => ($detectedLab !== null && $detectedLab !== '') ? Str::upper($detectedLab) : null,
                'resolved_laboratory_id' => $labResolution['resolved_laboratory_id'],
                'proposed_laboratory_name' => $labResolution['proposed_laboratory_name'],
                'lab_action' => $labResolution['action']->value,
                'confidence' => empty($flags) ? 'medium' : 'low',
                'validation_flags' => json_encode($flags, JSON_UNESCAPED_UNICODE),
                'status' => $status,
                'batch_id' => $batchId,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $results;
    }

    /**
     * Crea solicitudes pendientes en master_product_change_requests a partir de resultados de staging,
     * evitando duplicar solicitudes ya pendientes para el mismo producto.
     *
     * @param array<int, array<string, mixed>> $stagingRows
     */
    public function enqueueChangeRequestsFromStaging(
        array $stagingRows,
        string $sourceLabel = 'Normalizador Automático',
        ?string $connection = null
    ): int {
        if (empty($stagingRows)) {
            return 0;
        }

        $conn = $connection ?? $this->getMasterConnection();
        if (!Schema::connection($conn)->hasTable('master_product_change_requests')) {
            return 0;
        }

        $productIds = array_values(array_unique(array_map(
            static fn (array $r): int => (int) ($r['product_id'] ?? 0),
            $stagingRows
        )));
        $productIds = array_filter($productIds, static fn (int $id): bool => $id > 0);
        if (empty($productIds)) {
            return 0;
        }

        $existingPending = DB::connection($conn)
            ->table('master_product_change_requests')
            ->whereIn('master_product_id', $productIds)
            ->where('status', 'pending')
            ->whereNull('deleted_at')
            ->pluck('master_product_id')
            ->map(static fn ($id): int => (int) $id)
            ->flip()
            ->toArray();

        $toInsert = [];
        $now = now();

        foreach ($stagingRows as $row) {
            $productId = (int) ($row['product_id'] ?? 0);
            if ($productId <= 0 || isset($existingPending[$productId])) {
                continue;
            }

            $previous = [];
            $proposed = [];

            $origName = trim((string) ($row['original_name'] ?? ''));
            $propName = trim((string) ($row['proposed_name'] ?? ''));
            if ($propName !== '' && $propName !== $origName) {
                $previous['name'] = $origName;
                $proposed['name'] = $propName;
            }

            $origIngredient = $row['original_active_ingredient'] !== null ? trim((string) $row['original_active_ingredient']) : null;
            $propIngredient = $row['proposed_active_ingredient'] !== null ? trim((string) $row['proposed_active_ingredient']) : null;
            if (($origIngredient === null || $origIngredient === '') && $propIngredient !== null && $propIngredient !== '') {
                $previous['active_ingredient'] = $origIngredient;
                $proposed['active_ingredient'] = $propIngredient;
            }

            $origLabId = $row['original_laboratory_id'] !== null ? (int) $row['original_laboratory_id'] : null;
            $resolvedLabId = $row['resolved_laboratory_id'] !== null ? (int) $row['resolved_laboratory_id'] : null;
            if ($resolvedLabId !== null && $resolvedLabId !== $origLabId) {
                $previous['laboratory_id'] = $origLabId;
                $proposed['laboratory_id'] = $resolvedLabId;
            }

            if (empty($proposed)) {
                continue;
            }

            $flags = json_decode((string) ($row['validation_flags'] ?? '[]'), true);
            $confidence = (string) ($row['confidence'] ?? 'low');
            $reasonParts = ["Confianza: {$confidence}"];
            if (is_array($flags) && !empty($flags)) {
                $reasonParts[] = 'Alertas: ' . implode(', ', $flags);
            }

            $toInsert[] = [
                'tenant_id' => self::NORMALIZER_TENANT_ID,
                'master_product_id' => $productId,
                'tenant_product_id' => null,
                'barcode' => $row['barcode'] ?? null,
                'previous_values' => json_encode($previous, JSON_UNESCAPED_UNICODE),
                'proposed_changes' => json_encode($proposed, JSON_UNESCAPED_UNICODE),
                'reason' => implode(' | ', $reasonParts),
                'status' => 'pending',
                'requested_by_user_id' => null,
                'requested_by_name' => $sourceLabel,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $existingPending[$productId] = true;
        }

        if (empty($toInsert)) {
            return 0;
        }

        foreach (array_chunk($toInsert, 200) as $chunk) {
            DB::connection($conn)->table('master_product_change_requests')->insert($chunk);
        }

        return count($toInsert);
    }

    /**
     * Retorna el estado agregado del ciclo de normalización de nombres en tovaerp_master.
     *
     * @return array<string, mixed>
     */
    public function getNormalizationStatus(?string $connection = null): array
    {
        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureStagingTableExists($conn);

        $hasLockColumn = Schema::connection($conn)->hasColumn('products', 'is_name_locked');
        $lockedExpr = $hasLockColumn ? 'p.is_name_locked = 1' : '0 = 1';
        $notLockedExpr = $hasLockColumn ? 'p.is_name_locked = 0' : '1 = 1';

        $productStats = DB::connection($conn)
            ->table('products as p')
            ->leftJoin('product_name_standardizations as s', 's.product_id', '=', 'p.id')
            ->whereNull('p.deleted_at')
            ->selectRaw("
                COUNT(*) as total_products,
                SUM(CASE WHEN {$lockedExpr} THEN 1 ELSE 0 END) as locked_count,
                SUM(CASE WHEN {$notLockedExpr} AND s.id IS NULL AND p.name IS NOT NULL AND TRIM(p.name) != '' AND p.name != '.' THEN 1 ELSE 0 END) as pending_to_analyze,
                SUM(CASE WHEN s.id IS NOT NULL THEN 1 ELSE 0 END) as analyzed_count
            ")
            ->first();

        $totalProducts = (int) ($productStats->total_products ?? 0);
        $lockedCount = (int) ($productStats->locked_count ?? 0);
        $pendingToAnalyze = (int) ($productStats->pending_to_analyze ?? 0);
        $analyzedCount = (int) ($productStats->analyzed_count ?? 0);

        $crStats = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
        if (Schema::connection($conn)->hasTable('master_product_change_requests')) {
            $crRows = DB::connection($conn)
                ->table('master_product_change_requests')
                ->where('tenant_id', self::NORMALIZER_TENANT_ID)
                ->whereNull('deleted_at')
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status');

            $crStats['pending'] = (int) ($crRows['pending'] ?? 0);
            $crStats['approved'] = (int) ($crRows['approved'] ?? 0);
            $crStats['rejected'] = (int) ($crRows['rejected'] ?? 0);
        }

        $eligibleTotal = $analyzedCount + $pendingToAnalyze;
        $progressPercent = $eligibleTotal > 0
            ? round(($analyzedCount / $eligibleTotal) * 100, 1)
            : 100.0;

        $state = \Illuminate\Support\Facades\Cache::get(self::NAME_SYNC_STATE_CACHE_KEY, []);
        $cachedStatus = (string) ($state['status'] ?? 'idle');
        $cycleCompleted = $pendingToAnalyze === 0;

        $runtimeStatus = match (true) {
            $cachedStatus === 'running' || $cachedStatus === 'queued' => $cachedStatus,
            $cachedStatus === 'failed' => 'failed',
            $cycleCompleted => 'cycle_completed',
            default => 'idle',
        };

        return [
            'runtime_status' => $runtimeStatus,
            'cycle_completed' => $cycleCompleted,
            'total_products' => $totalProducts,
            'locked_count' => $lockedCount,
            'analyzed_count' => $analyzedCount,
            'pending_to_analyze' => $pendingToAnalyze,
            'progress_percent' => $progressPercent,
            'change_requests' => $crStats,
            'started_at' => $state['started_at'] ?? null,
            'finished_at' => $state['finished_at'] ?? null,
            'last_run_stats' => $state['last_run_stats'] ?? null,
            'last_error' => $state['last_error'] ?? null,
        ];
    }
}
