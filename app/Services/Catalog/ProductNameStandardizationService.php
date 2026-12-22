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
     * Obtener el nombre de la conexión al catálogo maestro.
     */
    public function getMasterConnection(): string
    {
        $conn = 'master_catalog';
        try {
            if (Schema::connection($conn)->hasTable('products')) {
                return $conn;
            }
        } catch (\Throwable) {
            // Fallback a la conexión central si master_catalog no está disponible
        }

        return config('tenancy.database.central_connection', 'mysql');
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
     * Obtener un lote de productos pendientes de procesar en staging.
     *
     * @return Collection<int, object>
     */
    public function fetchPendingProducts(int $limit, ?string $connection = null): Collection
    {
        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureStagingTableExists($conn);

        $hasLabs = Schema::connection($conn)->hasTable('laboratories');

        $query = DB::connection($conn)
            ->table('products as p')
            ->leftJoin('product_name_standardizations as s', 's.product_id', '=', 'p.id')
            ->whereNull('s.id')
            ->whereNotNull('p.name')
            ->whereRaw("TRIM(p.name) != ''")
            ->where('p.name', '!=', '.')
            ->orderBy('p.id')
            ->limit($limit);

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

        return $query->get();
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
     * @return array{applied: int, labs_created: int, labs_assigned: int, skipped: int}
     */
    public function applyApproved(bool $createMissingLabs = true, ?string $connection = null): array
    {
        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureStagingTableExists($conn);
        $this->laboratoryResolver->loadFromConnection($conn);

        $rows = DB::connection($conn)
            ->table('product_name_standardizations')
            ->where('status', StandardizationStatusEnum::Approved->value)
            ->whereNull('applied_at')
            ->orderBy('id')
            ->get();

        $applied = 0;
        $labsCreated = 0;
        $labsAssigned = 0;
        $skipped = 0;

        /** @var array<string, int> $newLabsCache */
        $newLabsCache = [];

        foreach ($rows as $row) {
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
}
