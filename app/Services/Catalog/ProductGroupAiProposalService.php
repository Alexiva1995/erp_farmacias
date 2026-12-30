<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\MasterChangeRequestStatusEnum;
use App\Models\Product;
use App\Services\Ai\GeminiClientService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class ProductGroupAiProposalService
{
    public function __construct(
        private readonly GeminiClientService $geminiClient,
        private readonly GroupResolverService $groupResolver,
        private readonly MasterProductChangeRequestService $changeRequestService,
        private readonly ProductNameStandardizationService $nameStandardizationService
    ) {}

    /**
     * Analiza un lote de productos sin grupo usando IA y reglas deterministas,
     * y registra solicitudes de cambio en master_product_change_requests cuando aplica.
     *
     * @param array<int, int> $productIds
     * @return array{
     *     proposals: array<int, array<string, mixed>>,
     *     meta: array<string, mixed>
     * }
     */
    public function proposeForProductsWithoutGroup(
        array $productIds = [],
        int $limit = 20,
        ?int $requestedByUserId = null,
        ?string $requestedByName = null
    ): array {
        $limit = max(1, min($limit, 50));
        $activeConn = (string) DB::getDefaultConnection();
        $isMasterContext = $this->isMasterContext($activeConn);
        $tenantId = $isMasterContext
            ? ProductNameStandardizationService::NORMALIZER_TENANT_ID
            : (function_exists('tenancy') && tenancy()->tenant ? (string) tenancy()->tenant->getTenantKey() : null);

        $products = $this->fetchTargetProducts($productIds, $limit);
        if ($products->isEmpty()) {
            return [
                'proposals' => [],
                'meta' => [
                    'analyzed' => 0,
                    'matched_existing' => 0,
                    'suggested_new' => 0,
                    'change_requests_created' => 0,
                    'change_requests_existing' => 0,
                    'is_master_context' => $isMasterContext,
                    'ai_used' => false,
                ],
            ];
        }

        // Cargar grupos existentes de la conexión activa para coincidencias exactas y por hermanos
        $this->groupResolver->loadFromConnection($activeConn);

        // Resolver conexión que posee la API Key de Gemini (tenant primero, luego master_catalog si aplica)
        $aiConnection = $this->resolveAiConnection($activeConn);
        $aiItemsById = [];
        $aiUsed = false;

        if ($aiConnection !== null) {
            $payload = $products->map(static function (Product $product): array {
                return [
                    'id' => (int) $product->id,
                    'name' => trim((string) $product->name),
                    'active_ingredient' => $product->active_ingredient ? trim((string) $product->active_ingredient) : null,
                    'laboratory' => $product->laboratory?->name ? trim((string) $product->laboratory->name) : null,
                    'presentation' => $product->presentation ? trim((string) $product->presentation) : null,
                    'unit_of_measure' => $product->unit_of_measure ? trim((string) $product->unit_of_measure) : null,
                ];
            })->values()->toArray();

            $aiResponse = $this->callGeminiForGroups($payload, $aiConnection);
            if ($aiResponse !== null) {
                $aiUsed = true;
                foreach ($aiResponse as $item) {
                    if (isset($item['id']) && is_numeric($item['id'])) {
                        $aiItemsById[(int) $item['id']] = $item;
                    }
                }
            }
        }

        // Preparar conexión de master_catalog para registrar solicitudes de cambio (si está disponible)
        $masterConn = $this->resolveMasterConnectionIfAvailable();
        $existingPendingMap = $this->loadExistingPendingRequests($masterConn, $products, $tenantId);

        $proposals = [];
        $matchedExisting = 0;
        $suggestedNew = 0;
        $changeRequestsCreated = 0;
        $changeRequestsExisting = 0;

        foreach ($products as $product) {
            $pid = (int) $product->id;
            $aiItem = $aiItemsById[$pid] ?? null;

            $currentIngredient = $product->active_ingredient !== null && trim((string) $product->active_ingredient) !== ''
                ? trim((string) $product->active_ingredient)
                : null;

            $aiIngredientRaw = isset($aiItem['active_ingredient']) && is_string($aiItem['active_ingredient'])
                ? trim($aiItem['active_ingredient'])
                : null;
            $proposedIngredient = $aiIngredientRaw !== null && $aiIngredientRaw !== ''
                ? $this->nameStandardizationService->normalizeActiveIngredient($aiIngredientRaw)
                : ($currentIngredient !== null ? $this->nameStandardizationService->normalizeActiveIngredient($currentIngredient) : null);

            $effectiveIngredient = $proposedIngredient ?: $currentIngredient;
            $aiSuggestedGroup = isset($aiItem['suggested_group_name']) && is_string($aiItem['suggested_group_name'])
                ? $this->groupResolver->normalize($aiItem['suggested_group_name'])
                : null;

            // Resolver grupo existente con GroupResolverService (exacto, molécula o hermanos)
            $resolution = $this->groupResolver->resolveGroup(
                $effectiveIngredient,
                (string) $product->name,
                $activeConn,
                $pid
            );

            $proposedGroupId = $resolution['group_id'];
            $proposedGroupName = $resolution['group_name'];
            $matchType = $resolution['match_type'];

            $suggestedGroupName = $resolution['suggested_name'];
            if ($aiSuggestedGroup !== null && mb_strlen($aiSuggestedGroup, 'UTF-8') >= 4 && $suggestedGroupName === null) {
                $suggestedGroupName = $aiSuggestedGroup;
            }
            if ($suggestedGroupName === null && $effectiveIngredient !== null) {
                $suggestedGroupName = $this->groupResolver->buildSuggestedGroupName($effectiveIngredient, (string) $product->name);
            }

            // Si aún no hubo match, probar con el nombre de grupo sugerido por la IA normalizado
            if ($proposedGroupId === null && $aiSuggestedGroup !== null && $aiSuggestedGroup !== '') {
                $aiMatch = DB::connection($activeConn)
                    ->table('groups_products')
                    ->select(['id', 'name'])
                    ->whereRaw('UPPER(TRIM(name)) = ?', [$aiSuggestedGroup])
                    ->first();

                $productIsInjectable = $this->groupResolver->isInjectable((string) $product->name);
                if ($aiMatch && $productIsInjectable === $this->groupResolver->groupHasInjectableMarker((string) $aiMatch->name)) {
                    $proposedGroupId = (int) $aiMatch->id;
                    $proposedGroupName = (string) $aiMatch->name;
                    $matchType = 'ai_existing';
                }
            }

            $confidence = $this->normalizeConfidence((string) ($aiItem['confidence'] ?? ($proposedGroupId !== null ? 'medium' : 'low')));
            if ($proposedGroupId !== null) {
                $matchedExisting++;
            } elseif ($suggestedGroupName !== null) {
                $suggestedNew++;
            }

            $reason = $this->buildReason($aiUsed, $confidence, $matchType, $proposedGroupName, $suggestedGroupName);

            // Crear o recuperar solicitud de cambio en master_product_change_requests
            $changeRequestId = null;
            $changeRequestStatus = null;

            if ($masterConn !== null && ($proposedGroupId !== null || $proposedIngredient !== null)) {
                $existingReqId = $existingPendingMap[$pid] ?? null;
                if ($existingReqId !== null) {
                    $changeRequestId = $existingReqId;
                    $changeRequestStatus = MasterChangeRequestStatusEnum::Pending->value;
                    $changeRequestsExisting++;
                } else {
                    $crResult = $this->createChangeRequest(
                        $masterConn,
                        $tenantId,
                        $isMasterContext,
                        $product,
                        $currentIngredient,
                        $proposedIngredient,
                        $proposedGroupId,
                        $reason,
                        $requestedByUserId,
                        $requestedByName
                    );
                    if ($crResult !== null) {
                        $changeRequestId = $crResult;
                        $changeRequestStatus = MasterChangeRequestStatusEnum::Pending->value;
                        $changeRequestsCreated++;
                    }
                }
            }

            $proposals[] = [
                'product_id' => $pid,
                'barcode' => $product->barcode !== null ? trim((string) $product->barcode) : null,
                'product_name' => trim((string) $product->name),
                'laboratory_name' => $product->laboratory?->name ? trim((string) $product->laboratory->name) : null,
                'current_active_ingredient' => $currentIngredient,
                'proposed_active_ingredient' => $proposedIngredient,
                'proposed_group_id' => $proposedGroupId,
                'proposed_group_name' => $proposedGroupName,
                'suggested_group_name' => $suggestedGroupName,
                'match_type' => $matchType,
                'confidence' => $confidence,
                'change_request_id' => $changeRequestId,
                'change_request_status' => $changeRequestStatus,
                'reason' => $reason,
            ];
        }

        return [
            'proposals' => $proposals,
            'meta' => [
                'analyzed' => count($proposals),
                'matched_existing' => $matchedExisting,
                'suggested_new' => $suggestedNew,
                'change_requests_created' => $changeRequestsCreated,
                'change_requests_existing' => $changeRequestsExisting,
                'is_master_context' => $isMasterContext,
                'ai_used' => $aiUsed,
            ],
        ];
    }

    /**
     * Aprueba un lote de propuestas desde el modal en /inventory/products/withoutGroup.
     * En tenant asigna el grupo localmente y deja/actualiza la solicitud de cambio en Master.
     * En master aprueba la solicitud de cambio y propaga a tenants.
     *
     * @param array<int, array<string, mixed>> $approvals
     * @return array{
     *     processed: int,
     *     failed: int,
     *     errors: array<int, string>,
     *     created_groups: array<int, array{id: int, name: string}>
     * }
     */
    public function approveProposals(
        array $approvals,
        ?int $userId = null,
        ?string $userName = null
    ): array {
        $activeConn = (string) DB::getDefaultConnection();
        $isMasterContext = $this->isMasterContext($activeConn);
        $tenantId = $isMasterContext
            ? ProductNameStandardizationService::NORMALIZER_TENANT_ID
            : (function_exists('tenancy') && tenancy()->tenant ? (string) tenancy()->tenant->getTenantKey() : null);

        $masterConn = $this->resolveMasterConnectionIfAvailable();

        $processed = 0;
        $failed = 0;
        $errors = [];
        $createdGroups = [];
        $createdGroupIds = [];

        foreach ($approvals as $entry) {
            $productId = (int) ($entry['product_id'] ?? 0);
            $groupId = isset($entry['group_id']) && is_numeric($entry['group_id']) ? (int) $entry['group_id'] : null;
            $newGroupName = isset($entry['new_group_name']) && is_string($entry['new_group_name'])
                ? trim($entry['new_group_name'])
                : '';
            $proposedIngredient = isset($entry['active_ingredient']) && is_string($entry['active_ingredient'])
                ? $this->nameStandardizationService->normalizeActiveIngredient($entry['active_ingredient'])
                : null;
            $changeRequestId = isset($entry['change_request_id']) && is_numeric($entry['change_request_id'])
                ? (int) $entry['change_request_id']
                : null;

            try {
                if ($productId <= 0) {
                    throw new RuntimeException('ID de producto inválido.');
                }

                $product = Product::query()
                    ->select(['id', 'barcode', 'name', 'group_id', 'active_ingredient'])
                    ->find($productId);

                if (!$product) {
                    throw new RuntimeException("Producto #{$productId} no encontrado.");
                }

                $resolvedGroupId = $groupId;
                $resolvedNewGroupName = null;

                // Crear o reutilizar grupo nuevo si fue indicado desde el modal
                if ($newGroupName !== '') {
                    $normalizedGroupName = $this->groupResolver->normalize($newGroupName);
                    if ($normalizedGroupName === '') {
                        throw new RuntimeException("Nombre de grupo inválido para producto #{$productId}.");
                    }

                    $existingGroup = DB::connection($activeConn)
                        ->table('groups_products')
                        ->select(['id', 'name'])
                        ->whereRaw('UPPER(TRIM(name)) = ?', [$normalizedGroupName])
                        ->first();

                    if ($existingGroup) {
                        $resolvedGroupId = (int) $existingGroup->id;
                    } else {
                        $newId = (int) DB::connection($activeConn)->table('groups_products')->insertGetId([
                            'name' => $normalizedGroupName,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $resolvedGroupId = $newId;
                        $resolvedNewGroupName = $normalizedGroupName;
                        if (!isset($createdGroupIds[$newId])) {
                            $createdGroupIds[$newId] = true;
                            $createdGroups[] = ['id' => $newId, 'name' => $normalizedGroupName];
                        }
                    }
                }

                if ($resolvedGroupId === null || $resolvedGroupId <= 0) {
                    throw new RuntimeException("Debes elegir o crear un grupo para el producto #{$productId}.");
                }

                $groupExists = DB::connection($activeConn)
                    ->table('groups_products')
                    ->where('id', $resolvedGroupId)
                    ->exists();

                if (!$groupExists) {
                    throw new RuntimeException("El grupo #{$resolvedGroupId} no existe.");
                }

                // Si estamos en contexto Master y existe solicitud de cambio, usar aprobación oficial con propagación
                if ($isMasterContext && $changeRequestId !== null && $masterConn !== null) {
                    $editedChanges = ['group_id' => $resolvedGroupId];
                    if ($proposedIngredient !== null && $proposedIngredient !== '') {
                        $editedChanges['active_ingredient'] = $proposedIngredient;
                    }

                    $this->changeRequestService->approveRequest(
                        requestId: $changeRequestId,
                        editedChanges: $editedChanges,
                        reviewNotes: 'Aprobado desde asignación de grupos con IA',
                        reviewerId: $userId,
                        reviewerName: $userName,
                        newLaboratoryName: null,
                        newGroupName: $resolvedNewGroupName
                    );

                    $processed++;
                    continue;
                }

                // Actualizar producto en la conexión activa (tenant o master sin CR previo)
                $updateData = ['group_id' => $resolvedGroupId];
                $currentIng = $product->active_ingredient !== null ? trim((string) $product->active_ingredient) : '';
                if ($currentIng === '' && $proposedIngredient !== null && $proposedIngredient !== '') {
                    $updateData['active_ingredient'] = $proposedIngredient;
                }

                DB::connection($activeConn)->transaction(function () use ($product, $updateData): void {
                    $product->update($updateData);
                });

                // Sincronizar o actualizar la solicitud en master_product_change_requests
                if ($isMasterContext) {
                    app(MasterCatalogService::class)->propagateProductToTenants(
                        (int) $product->id,
                        array_merge($updateData, ['barcode' => $product->barcode])
                    );
                } elseif ($masterConn !== null) {
                    $this->syncTenantApprovalToChangeRequest(
                        $masterConn,
                        $tenantId,
                        $product,
                        $resolvedGroupId,
                        $resolvedNewGroupName,
                        $proposedIngredient,
                        $changeRequestId,
                        $userId,
                        $userName
                    );
                }

                $processed++;
            } catch (\Throwable $e) {
                $failed++;
                $errors[] = "#{$productId}: " . $e->getMessage();
                Log::warning("ProductGroupAiProposalService: error aprobando producto #{$productId}: " . $e->getMessage());
            }
        }

        return [
            'processed' => $processed,
            'failed' => $failed,
            'errors' => $errors,
            'created_groups' => $createdGroups,
        ];
    }

    /**
     * @param array<int, int> $productIds
     * @return Collection<int, Product>
     */
    private function fetchTargetProducts(array $productIds, int $limit): Collection
    {
        $query = Product::query()
            ->select([
                'products.id',
                'products.barcode',
                'products.name',
                'products.active_ingredient',
                'products.presentation',
                'products.unit_of_measure',
                'products.laboratory_id',
                'products.group_id',
            ])
            ->with(['laboratory:id,name'])
            ->whereNull('products.group_id')
            ->whereNotNull('products.name')
            ->whereRaw("TRIM(products.name) != ''");

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn (int $id): bool => $id > 0)));
        if (!empty($cleanIds)) {
            $query->whereIn('products.id', array_slice($cleanIds, 0, $limit));
        } else {
            $query->orderBy('products.id')->limit($limit);
        }

        return $query->get();
    }

    private function isMasterContext(string $connection): bool
    {
        return $connection === 'master_catalog'
            || !function_exists('tenancy')
            || !tenancy()->initialized
            || (bool) (tenancy()->tenant?->is_master ?? false);
    }

    private function resolveAiConnection(string $activeConn): ?string
    {
        $candidates = array_values(array_unique([$activeConn, 'master_catalog', (string) config('database.default', 'mysql')]));
        foreach ($candidates as $conn) {
            if (!config("database.connections.{$conn}")) {
                continue;
            }
            $settings = $this->geminiClient->resolveSettings($conn);
            if ($settings['enabled'] && ($settings['api_key'] !== null || $settings['backup_api_key'] !== null)) {
                return $conn;
            }
        }

        return null;
    }

    private function resolveMasterConnectionIfAvailable(): ?string
    {
        $conn = 'master_catalog';
        try {
            if (
                config("database.connections.{$conn}")
                && Schema::connection($conn)->hasTable('master_product_change_requests')
            ) {
                return $conn;
            }
        } catch (\Throwable $e) {
            Log::warning("ProductGroupAiProposalService: conexión '{$conn}' no disponible: " . $e->getMessage());
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $productsPayload
     * @return array<int, array<string, mixed>>|null
     */
    private function callGeminiForGroups(array $productsPayload, string $aiConnection): ?array
    {
        $prompt = $this->buildGroupPrompt($productsPayload);

        $responseSchema = [
            'type' => 'ARRAY',
            'items' => [
                'type' => 'OBJECT',
                'properties' => [
                    'id' => ['type' => 'INTEGER'],
                    'active_ingredient' => ['type' => 'STRING', 'nullable' => true],
                    'dosage' => ['type' => 'STRING', 'nullable' => true],
                    'form' => ['type' => 'STRING', 'nullable' => true],
                    'suggested_group_name' => ['type' => 'STRING', 'nullable' => true],
                    'confidence' => ['type' => 'STRING', 'enum' => ['high', 'medium', 'low']],
                ],
                'required' => ['id', 'confidence'],
            ],
        ];

        $result = $this->geminiClient->generateContent([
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
                'responseSchema' => $responseSchema,
                'thinkingConfig' => ['thinkingBudget' => 0],
            ],
        ], $aiConnection, 60, true);

        if ($result['ok'] && is_array($result['json'])) {
            return $result['json'];
        }

        Log::warning('ProductGroupAiProposalService: Gemini no devolvió resultados válidos: ' . ($result['error'] ?? 'desconocido'));
        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $productsPayload
     */
    private function buildGroupPrompt(array $productsPayload): string
    {
        $json = json_encode($productsPayload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return <<<PROMPT
Eres un experto farmacéutico encargado de agrupar productos por equivalencia terapéutica en un ERP de farmacias.

Para cada producto en el siguiente JSON, devuelve:
- id: el mismo id del producto.
- active_ingredient: principio activo principal en MAYÚSCULAS SIN TILDES (ej. ACETAMINOFEN, IBUPROFENO, LOSARTAN, AMOXICILINA + ACIDO CLAVULANICO). Usa " + " (nunca "/") para separar combinaciones. Usa null si no es un medicamento o no es identificable con certeza.
- dosage: concentración/dosis sin espacios innecesarios (ej. 500MG, 100MG/5ML, 50MG). null si no aplica.
- form: forma farmacéutica abreviada estándar (TAB, COMP, CAP, AMP, JBE, SUSP, SOL, CREM, GEL, UNG, GOT, SUP, SOB, OVU, INJ, SPRAY, LOC, POLV, POM, EMUL, ELIX, GRAG). null si no aplica.
- suggested_group_name: nombre canónico del grupo de equivalencia en formato "[PRINCIPIO ACTIVO] [DOSIS] [FORMA]" en MAYÚSCULAS SIN TILDES (ej. "ACETAMINOFEN 500MG TAB"). Si no es un medicamento, usa una categoría funcional breve en mayúsculas (ej. "SHAMPOO ANTICASPA" o "VITAMINA C 1G TAB") o null si no hay certeza.
- confidence: "high", "medium" o "low".

Reglas estrictas:
1. NO inventes dosis que no estén en el nombre o presentación.
2. NO incluyas marcas comerciales ni nombres de laboratorio dentro de active_ingredient ni de suggested_group_name.
3. Si el producto es una inyección/inyectable (AMP, AMPOLLA, SOL. INY., INYECTABLE, I.M., I.V., VIAL), la forma y el suggested_group_name DEBEN incluir obligatoriamente "AMP".
4. Si el producto NO es inyectable (cápsula, tableta, comprimido, jarabe, crema, etc.), NUNCA sugieras un grupo que contenga "AMP", "AMPOLLA", "INY", "INJ" ni "VIAL".
5. Responde únicamente con el arreglo JSON según el esquema indicado.

Productos a analizar:
{$json}
PROMPT;
    }

    /**
     * Carga mapa product_id => change_request_id de solicitudes pendientes existentes.
     *
     * @param Collection<int, Product> $products
     * @return array<int, int>
     */
    private function loadExistingPendingRequests(?string $masterConn, Collection $products, ?string $tenantId): array
    {
        if ($masterConn === null || $products->isEmpty()) {
            return [];
        }

        $ids = $products->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $query = DB::connection($masterConn)
            ->table('master_product_change_requests')
            ->select(['id', 'master_product_id', 'tenant_product_id'])
            ->where('status', MasterChangeRequestStatusEnum::Pending->value)
            ->whereNull('deleted_at');

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        $query->where(function ($sub) use ($ids): void {
            $sub->whereIn('master_product_id', $ids)
                ->orWhereIn('tenant_product_id', $ids);
        });

        $map = [];
        foreach ($query->get() as $row) {
            $keyId = !empty($row->tenant_product_id) ? (int) $row->tenant_product_id : (int) $row->master_product_id;
            if ($keyId > 0 && !isset($map[$keyId])) {
                $map[$keyId] = (int) $row->id;
            }
        }

        return $map;
    }

    private function createChangeRequest(
        string $masterConn,
        ?string $tenantId,
        bool $isMasterContext,
        Product $product,
        ?string $currentIngredient,
        ?string $proposedIngredient,
        ?int $proposedGroupId,
        string $reason,
        ?int $requestedByUserId,
        ?string $requestedByName
    ): ?int {
        $previous = [];
        $proposed = [];

        if ($proposedGroupId !== null) {
            $previous['group_id'] = null;
            $proposed['group_id'] = $proposedGroupId;
        }

        $currentNorm = $currentIngredient !== null
            ? $this->nameStandardizationService->normalizeActiveIngredient($currentIngredient)
            : null;
        if ($proposedIngredient !== null && $proposedIngredient !== '' && $proposedIngredient !== $currentNorm) {
            $previous['active_ingredient'] = $currentIngredient;
            $proposed['active_ingredient'] = $proposedIngredient;
        }

        if (empty($proposed)) {
            return null;
        }

        try {
            $masterProductId = $isMasterContext ? (int) $product->id : $this->resolveMasterProductIdByBarcode($masterConn, $product->barcode);
            $cr = $this->changeRequestService->submitChangeRequest(
                tenantId: $tenantId,
                masterProductId: $masterProductId ?? (int) $product->id,
                tenantProductId: $isMasterContext ? null : (int) $product->id,
                barcode: $product->barcode,
                previousValues: $previous,
                proposedChanges: $proposed,
                reason: $reason,
                requestedByUserId: $requestedByUserId,
                requestedByName: $requestedByName ?: 'IA Grupos (Tenant)'
            );

            return (int) $cr->id;
        } catch (\Throwable $e) {
            Log::warning("ProductGroupAiProposalService: no se pudo crear solicitud de cambio para producto #{$product->id}: " . $e->getMessage());
            return null;
        }
    }

    private function syncTenantApprovalToChangeRequest(
        string $masterConn,
        ?string $tenantId,
        Product $product,
        int $resolvedGroupId,
        ?string $newGroupName,
        ?string $proposedIngredient,
        ?int $changeRequestId,
        ?int $userId,
        ?string $userName
    ): void {
        try {
            $proposed = ['group_id' => $resolvedGroupId];
            if ($proposedIngredient !== null && $proposedIngredient !== '') {
                $proposed['active_ingredient'] = $proposedIngredient;
            }

            $note = $newGroupName !== null
                ? "Aprobado en tenant con grupo nuevo: {$newGroupName}"
                : 'Aprobado en tenant desde modal de asignación de grupos IA';

            if ($changeRequestId !== null) {
                $exists = DB::connection($masterConn)
                    ->table('master_product_change_requests')
                    ->where('id', $changeRequestId)
                    ->where('status', MasterChangeRequestStatusEnum::Pending->value)
                    ->exists();

                if ($exists) {
                    DB::connection($masterConn)
                        ->table('master_product_change_requests')
                        ->where('id', $changeRequestId)
                        ->update([
                            'proposed_changes' => json_encode($proposed, JSON_UNESCAPED_UNICODE),
                            'review_notes' => $note,
                            'updated_at' => now(),
                        ]);
                    return;
                }
            }

            $masterProductId = $this->resolveMasterProductIdByBarcode($masterConn, $product->barcode);
            $this->changeRequestService->submitChangeRequest(
                tenantId: $tenantId,
                masterProductId: $masterProductId ?? (int) $product->id,
                tenantProductId: (int) $product->id,
                barcode: $product->barcode,
                previousValues: ['group_id' => null],
                proposedChanges: $proposed,
                reason: $note,
                requestedByUserId: $userId,
                requestedByName: $userName ?: 'Tenant'
            );
        } catch (\Throwable $e) {
            Log::warning("ProductGroupAiProposalService: error sincronizando aprobación de tenant a Master para producto #{$product->id}: " . $e->getMessage());
        }
    }

    private function resolveMasterProductIdByBarcode(string $masterConn, ?string $barcode): ?int
    {
        $clean = trim((string) ($barcode ?? ''));
        if ($clean === '' || !Schema::connection($masterConn)->hasTable('products')) {
            return null;
        }

        $id = DB::connection($masterConn)
            ->table('products')
            ->where('barcode', $clean)
            ->value('id');

        return $id ? (int) $id : null;
    }

    private function normalizeConfidence(string $raw): string
    {
        $lower = strtolower(trim($raw));
        return in_array($lower, ['high', 'medium', 'low'], true) ? $lower : 'low';
    }

    private function buildReason(
        bool $aiUsed,
        string $confidence,
        string $matchType,
        ?string $proposedGroupName,
        ?string $suggestedGroupName
    ): string {
        $parts = [
            $aiUsed ? 'IA Grupos' : 'Reglas locales (IA no disponible)',
            "Confianza: {$confidence}",
        ];

        $matchLabel = match ($matchType) {
            'exact_equivalence' => "Coincidencia exacta: {$proposedGroupName}",
            'exact_ingredient' => "Coincidencia por principio activo: {$proposedGroupName}",
            'sibling_product' => "Coincidencia por producto hermano: {$proposedGroupName}",
            'ai_existing' => "Coincidencia sugerida por IA: {$proposedGroupName}",
            'suggested_new' => "Grupo nuevo sugerido: {$suggestedGroupName}",
            default => 'Sin grupo coincidente',
        };
        $parts[] = $matchLabel;

        return implode(' | ', $parts);
    }
}
