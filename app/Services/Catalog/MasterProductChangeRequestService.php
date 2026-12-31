<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\MasterChangeRequestStatusEnum;
use App\Models\MasterProductChangeRequest;
use App\Models\Tenant;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

class MasterProductChangeRequestService
{
    /**
     * Campos maestros permitidos para propuestas de cambio Tenant -> Master.
     */
    public const MASTER_FIELDS = [
        'name',
        'barcode',
        'active_ingredient',
        'laboratory_id',
        'category_id',
        'origin_id',
        'group_id',
        'presentation',
        'unit_of_measure',
        'photo_url',
    ];

    /**
     * Obtiene la conexión del catálogo maestro sin fallback silencioso.
     */
    protected function getMasterConnection(): string
    {
        $conn = 'master_catalog';

        try {
            if (config("database.connections.{$conn}") && Schema::connection($conn)->hasTable('products')) {
                return $conn;
            }
        } catch (\Throwable $e) {
            Log::warning("MasterProductChangeRequestService: conexión '{$conn}' no disponible: " . $e->getMessage());
            throw new RuntimeException("La conexión '{$conn}' no está disponible.");
        }

        throw new RuntimeException("La conexión '{$conn}' no está inicializada.");
    }

    /**
     * Registra una solicitud de cambio pendiente desde un tenant hacia tovaerp_master.
     *
     * @param array<string, mixed> $previousValues
     * @param array<string, mixed> $proposedChanges
     */
    public function submitChangeRequest(
        ?string $tenantId,
        ?int $masterProductId,
        ?int $tenantProductId,
        ?string $barcode,
        array $previousValues,
        array $proposedChanges,
        ?string $reason = null,
        ?int $requestedByUserId = null,
        ?string $requestedByName = null
    ): MasterProductChangeRequest {
        $conn = $this->getMasterConnection();
        if (!Schema::connection($conn)->hasTable('master_product_change_requests')) {
            throw new RuntimeException("La tabla 'master_product_change_requests' no existe en '{$conn}'. Ejecuta la migración correspondiente.");
        }

        $filteredProposed = array_intersect_key($proposedChanges, array_flip(self::MASTER_FIELDS));
        $filteredPrevious = array_intersect_key($previousValues, array_flip(self::MASTER_FIELDS));

        if (empty($filteredProposed)) {
            throw new InvalidArgumentException('No hay cambios en campos maestros para solicitar aprobación.');
        }

        return MasterProductChangeRequest::on($conn)->create([
            'tenant_id' => $tenantId,
            'master_product_id' => $masterProductId,
            'tenant_product_id' => $tenantProductId,
            'barcode' => $barcode !== null ? trim($barcode) : null,
            'previous_values' => $filteredPrevious,
            'proposed_changes' => $filteredProposed,
            'reason' => $reason !== null ? trim($reason) : null,
            'status' => MasterChangeRequestStatusEnum::Pending->value,
            'requested_by_user_id' => $requestedByUserId,
            'requested_by_name' => $requestedByName,
        ]);
    }

    /**
     * Listado paginado de solicitudes para el panel de administración Master.
     *
     * @param array<string, mixed> $filters
     */
    public function listRequests(array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $conn = $this->getMasterConnection();
        if (!Schema::connection($conn)->hasTable('master_product_change_requests')) {
            throw new RuntimeException("La tabla 'master_product_change_requests' no existe en '{$conn}'.");
        }

        $table = 'master_product_change_requests';
        $query = MasterProductChangeRequest::on($conn)
            ->select([
                "{$table}.id",
                "{$table}.tenant_id",
                "{$table}.master_product_id",
                "{$table}.tenant_product_id",
                "{$table}.barcode",
                "{$table}.previous_values",
                "{$table}.proposed_changes",
                "{$table}.reason",
                "{$table}.status",
                "{$table}.requested_by_user_id",
                "{$table}.requested_by_name",
                "{$table}.reviewed_by_user_id",
                "{$table}.reviewed_by_name",
                "{$table}.review_notes",
                "{$table}.reviewed_at",
                "{$table}.created_at",
                "{$table}.updated_at",
            ])
            ->orderByRaw("CASE WHEN {$table}.status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc("{$table}.id");

        if (!empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where("{$table}.status", (string) $filters['status']);
        }

        if (!empty($filters['tenant_id'])) {
            $query->where("{$table}.tenant_id", (string) $filters['tenant_id']);
        }

        if (!empty($filters['product_tenant_id'])) {
            $this->applyTenantActiveProductsFilter($query, $conn, (string) $filters['product_tenant_id']);
        }

        if (!empty($filters['origin'])) {
            if ($filters['origin'] === 'normalizer') {
                $query->where("{$table}.tenant_id", ProductNameStandardizationService::NORMALIZER_TENANT_ID);
            } elseif ($filters['origin'] === 'tenants') {
                $query->where(function ($sub) use ($table) {
                    $sub->whereNull("{$table}.tenant_id")
                        ->orWhere("{$table}.tenant_id", '!=', ProductNameStandardizationService::NORMALIZER_TENANT_ID);
                });
            }
        }

        if (!empty($filters['quality'])) {
            if ($filters['quality'] === 'clean') {
                $query->where("{$table}.reason", 'like', '%Confianza: high%')
                    ->where(function ($sub) use ($table) {
                        $sub->whereNull("{$table}.reason")
                            ->orWhere("{$table}.reason", 'not like', '%Alertas:%');
                    });
            } elseif ($filters['quality'] === 'alerts') {
                $query->where(function ($sub) use ($table) {
                    $sub->where("{$table}.reason", 'like', '%Alertas:%')
                        ->orWhere("{$table}.reason", 'like', '%Confianza: medium%')
                        ->orWhere("{$table}.reason", 'like', '%Confianza: low%');
                });
            }
        }

        if (!empty($filters['q'])) {
            $term = trim((string) $filters['q']);
            $query->where(function ($sub) use ($term, $table) {
                $sub->where("{$table}.barcode", 'like', "%{$term}%")
                    ->orWhere("{$table}.tenant_id", 'like', "%{$term}%")
                    ->orWhere("{$table}.reason", 'like', "%{$term}%");
            });
        }

        $paginator = $query->paginate(max(1, min($perPage, 100)));

        // Precargar ficha actual del producto maestro y nombres legibles de laboratorios, grupos y orígenes (evita N+1)
        $masterProductIds = [];
        $labIds = [];
        $groupIds = [];
        $originIds = [];
        foreach ($paginator->items() as $item) {
            if (!empty($item->master_product_id)) {
                $masterProductIds[(int) $item->master_product_id] = true;
            }
            foreach ([$item->previous_values ?? [], $item->proposed_changes ?? []] as $bag) {
                if (is_array($bag) && !empty($bag['laboratory_id']) && is_numeric($bag['laboratory_id'])) {
                    $labIds[(int) $bag['laboratory_id']] = true;
                }
                if (is_array($bag) && !empty($bag['group_id']) && is_numeric($bag['group_id'])) {
                    $groupIds[(int) $bag['group_id']] = true;
                }
                if (is_array($bag) && !empty($bag['origin_id']) && is_numeric($bag['origin_id'])) {
                    $originIds[(int) $bag['origin_id']] = true;
                }
            }
        }

        $currentProducts = [];
        if (!empty($masterProductIds) && Schema::connection($conn)->hasTable('products')) {
            $prodRows = DB::connection($conn)
                ->table('products')
                ->whereIn('id', array_keys($masterProductIds))
                ->get(['id', 'name', 'active_ingredient', 'laboratory_id', 'group_id', 'origin_id']);

            foreach ($prodRows as $pr) {
                $currentProducts[(int) $pr->id] = $pr;
                if (!empty($pr->laboratory_id)) {
                    $labIds[(int) $pr->laboratory_id] = true;
                }
                if (!empty($pr->group_id)) {
                    $groupIds[(int) $pr->group_id] = true;
                }
                if (!empty($pr->origin_id)) {
                    $originIds[(int) $pr->origin_id] = true;
                }
            }
        }

        $labMap = [];
        if (!empty($labIds) && Schema::connection($conn)->hasTable('laboratories')) {
            $labMap = DB::connection($conn)
                ->table('laboratories')
                ->whereIn('id', array_keys($labIds))
                ->pluck('name', 'id')
                ->map(static fn ($name): string => (string) $name)
                ->toArray();
        }

        $groupMap = [];
        if (!empty($groupIds) && Schema::connection($conn)->hasTable('groups_products')) {
            $groupMap = DB::connection($conn)
                ->table('groups_products')
                ->whereIn('id', array_keys($groupIds))
                ->pluck('name', 'id')
                ->map(static fn ($name): string => (string) $name)
                ->toArray();
        }

        $originMap = [];
        if (!empty($originIds) && Schema::connection($conn)->hasTable('origins')) {
            $originMap = DB::connection($conn)
                ->table('origins')
                ->whereIn('id', array_keys($originIds))
                ->pluck('name', 'id')
                ->map(static fn ($name): string => (string) $name)
                ->toArray();
        }

        // Nivel 2: completar orígenes faltantes desde la BD central (mysql)
        $centralConn = (string) config('tenancy.database.central_connection', 'mysql');
        $missingGlobalOriginIds = array_values(array_filter(
            array_keys($originIds),
            static fn (int $oid): bool => !isset($originMap[$oid])
        ));
        if (!empty($missingGlobalOriginIds) && $centralConn !== $conn && Schema::connection($centralConn)->hasTable('origins')) {
            $centralOrigins = DB::connection($centralConn)
                ->table('origins')
                ->whereIn('id', $missingGlobalOriginIds)
                ->pluck('name', 'id')
                ->map(static fn ($name): string => (string) $name)
                ->toArray();
            foreach ($centralOrigins as $cid => $cname) {
                if (!isset($originMap[(int) $cid])) {
                    $originMap[(int) $cid] = $cname;
                }
            }
        }

        // Nivel 3: resolver orígenes aún faltantes desde la BD de cada tenant solicitante (1 consulta por tenant en la página)
        $missingOriginsByTenant = [];
        foreach ($paginator->items() as $item) {
            $reqTenantId = trim((string) ($item->tenant_id ?? ''));
            if ($reqTenantId === '' || $reqTenantId === ProductNameStandardizationService::NORMALIZER_TENANT_ID) {
                continue;
            }
            foreach ([$item->previous_values ?? [], $item->proposed_changes ?? []] as $bag) {
                if (is_array($bag) && !empty($bag['origin_id']) && is_numeric($bag['origin_id'])) {
                    $oid = (int) $bag['origin_id'];
                    if (!isset($originMap[$oid])) {
                        $missingOriginsByTenant[$reqTenantId][$oid] = true;
                    }
                }
            }
        }

        $tenantOriginMaps = [];
        if (!empty($missingOriginsByTenant)) {
            $centralBaseConfig = config("database.connections.{$centralConn}") ?: config("database.connections.{$conn}");
            if (is_array($centralBaseConfig) && Schema::connection($centralConn)->hasTable('tenants')) {
                $tenantsById = Tenant::on($centralConn)
                    ->select(['id', 'data'])
                    ->whereIn('id', array_keys($missingOriginsByTenant))
                    ->get()
                    ->keyBy('id');

                $dbPrefix = (string) config('tenancy.database.prefix', 'tenant');
                $dbSuffix = (string) config('tenancy.database.suffix', '');
                $tempConn = 'master_tenant_origin_lookup';

                foreach ($missingOriginsByTenant as $reqTenantId => $oidSet) {
                    $tenant = $tenantsById->get($reqTenantId);
                    $dbName = '';
                    if ($tenant) {
                        $dbName = trim((string) ($tenant->tenancy_db_name ?? $tenant->getAttribute('tenancy_db_name') ?? ''));
                        if ($dbName === '' && method_exists($tenant, 'database')) {
                            $dbName = trim((string) $tenant->database()->getName());
                        }
                    }
                    if ($dbName === '') {
                        $dbName = $dbPrefix . $reqTenantId . $dbSuffix;
                    }
                    if ($dbName === '' || preg_match('/^[a-zA-Z0-9_]+$/', $dbName) !== 1) {
                        continue;
                    }

                    config(["database.connections.{$tempConn}" => array_merge($centralBaseConfig, ['database' => $dbName])]);
                    DB::purge($tempConn);
                    try {
                        if (Schema::connection($tempConn)->hasTable('origins')) {
                            $tenantOriginMaps[$reqTenantId] = DB::connection($tempConn)
                                ->table('origins')
                                ->whereIn('id', array_keys($oidSet))
                                ->pluck('name', 'id')
                                ->map(static fn ($name): string => (string) $name)
                                ->toArray();
                        }
                    } catch (\Throwable $e) {
                        Log::warning("MasterProductChangeRequestService: no se pudieron leer origins del tenant '{$reqTenantId}' (bd '{$dbName}'): " . $e->getMessage());
                    } finally {
                        DB::purge($tempConn);
                    }
                }
            }
        }

        $groupResolver = app(GroupResolverService::class);
        $groupResolver->loadFromConnection($conn);

        foreach ($paginator->items() as $item) {
            $itemLabels = [];
            $itemGroupLabels = [];
            $itemOriginLabels = [];
            $reqTenantId = trim((string) ($item->tenant_id ?? ''));
            foreach ([$item->previous_values ?? [], $item->proposed_changes ?? []] as $bag) {
                if (is_array($bag) && !empty($bag['laboratory_id']) && is_numeric($bag['laboratory_id'])) {
                    $id = (int) $bag['laboratory_id'];
                    if (isset($labMap[$id])) {
                        $itemLabels[(string) $id] = $labMap[$id];
                    }
                }
                if (is_array($bag) && !empty($bag['group_id']) && is_numeric($bag['group_id'])) {
                    $id = (int) $bag['group_id'];
                    if (isset($groupMap[$id])) {
                        $itemGroupLabels[(string) $id] = $groupMap[$id];
                    }
                }
                if (is_array($bag) && !empty($bag['origin_id']) && is_numeric($bag['origin_id'])) {
                    $id = (int) $bag['origin_id'];
                    if (isset($originMap[$id])) {
                        $itemOriginLabels[(string) $id] = $originMap[$id];
                    } elseif ($reqTenantId !== '' && isset($tenantOriginMaps[$reqTenantId][$id])) {
                        $itemOriginLabels[(string) $id] = $tenantOriginMaps[$reqTenantId][$id];
                    }
                }
            }

            $currentProd = !empty($item->master_product_id) ? ($currentProducts[(int) $item->master_product_id] ?? null) : null;
            $currentProductData = null;
            if ($currentProd !== null) {
                $cLabId = $currentProd->laboratory_id !== null ? (int) $currentProd->laboratory_id : null;
                $cGroupId = $currentProd->group_id !== null ? (int) $currentProd->group_id : null;
                $cOriginId = $currentProd->origin_id !== null ? (int) $currentProd->origin_id : null;
                if ($cLabId !== null && isset($labMap[$cLabId])) {
                    $itemLabels[(string) $cLabId] = $labMap[$cLabId];
                }
                if ($cGroupId !== null && isset($groupMap[$cGroupId])) {
                    $itemGroupLabels[(string) $cGroupId] = $groupMap[$cGroupId];
                }
                if ($cOriginId !== null && isset($originMap[$cOriginId])) {
                    $itemOriginLabels[(string) $cOriginId] = $originMap[$cOriginId];
                }
                $currentProductData = [
                    'id' => (int) $currentProd->id,
                    'name' => (string) ($currentProd->name ?? ''),
                    'active_ingredient' => $currentProd->active_ingredient !== null ? (string) $currentProd->active_ingredient : null,
                    'laboratory_id' => $cLabId,
                    'laboratory_name' => $cLabId !== null ? ($labMap[$cLabId] ?? null) : null,
                    'group_id' => $cGroupId,
                    'group_name' => $cGroupId !== null ? ($groupMap[$cGroupId] ?? null) : null,
                    'origin_id' => $cOriginId,
                    'origin_name' => $cOriginId !== null ? ($originMap[$cOriginId] ?? null) : null,
                ];
            }

            $proposed = is_array($item->proposed_changes) ? $item->proposed_changes : [];
            $effectiveName = (string) ($proposed['name'] ?? ($currentProductData['name'] ?? ''));
            $effectiveIngredient = (string) ($proposed['active_ingredient'] ?? ($currentProductData['active_ingredient'] ?? ''));
            $suggestedGroupId = null;
            $suggestedGroupName = null;
            $suggestedGroupMatchType = 'none';

            if ($effectiveIngredient !== '' && empty($proposed['group_id']) && empty($currentProductData['group_id'])) {
                $groupResolution = $groupResolver->resolveGroup(
                    $effectiveIngredient,
                    $effectiveName,
                    $conn,
                    !empty($item->master_product_id) ? (int) $item->master_product_id : null
                );
                $suggestedGroupId = $groupResolution['group_id'];
                $suggestedGroupName = $groupResolution['group_name'] ?? $groupResolution['suggested_name'];
                $suggestedGroupMatchType = $groupResolution['match_type'];

                if ($suggestedGroupId !== null && $groupResolution['group_name'] !== null) {
                    $itemGroupLabels[(string) $suggestedGroupId] = $groupResolution['group_name'];
                }
            }

            $item->setAttribute('laboratory_labels', $itemLabels);
            $item->setAttribute('group_labels', $itemGroupLabels);
            $item->setAttribute('origin_labels', $itemOriginLabels);
            $item->setAttribute('current_product', $currentProductData);
            $item->setAttribute('suggested_group_id', $suggestedGroupId);
            $item->setAttribute('suggested_group_name', $suggestedGroupName);
            $item->setAttribute('suggested_group_match_type', $suggestedGroupMatchType);
        }

        return $paginator;
    }

    /**
     * Aprueba una solicitud (opcionalmente con valores editados por el administrador Master),
     * actualiza tovaerp_master, marca is_name_locked si cambió el nombre y dispara réplica controlada.
     *
     * @param array<string, mixed>|null $editedChanges
     */
    public function approveRequest(
        int $requestId,
        ?array $editedChanges,
        ?string $reviewNotes,
        ?int $reviewerId,
        ?string $reviewerName,
        ?string $newLaboratoryName = null,
        ?string $newGroupName = null
    ): MasterProductChangeRequest {
        $conn = $this->getMasterConnection();
        $changeRequest = MasterProductChangeRequest::on($conn)->findOrFail($requestId);

        if ($changeRequest->status !== MasterChangeRequestStatusEnum::Pending) {
            throw new InvalidArgumentException('Solo se pueden aprobar solicitudes en estado pendiente.');
        }

        $finalChanges = !empty($editedChanges)
            ? array_intersect_key($editedChanges, array_flip(self::MASTER_FIELDS))
            : array_intersect_key((array) $changeRequest->proposed_changes, array_flip(self::MASTER_FIELDS));

        // Permitir crear/enlazar laboratorio nuevo desde el modal de aprobación
        if ($newLaboratoryName !== null && trim($newLaboratoryName) !== '' && Schema::connection($conn)->hasTable('laboratories')) {
            $cleanLabName = app(LaboratoryResolverService::class)->formatCanonicalLabName($newLaboratoryName);
            $existingLab = DB::connection($conn)->table('laboratories')
                ->whereRaw('UPPER(TRIM(name)) = ?', [$cleanLabName])
                ->value('id');
            $finalChanges['laboratory_id'] = $existingLab
                ? (int) $existingLab
                : (int) DB::connection($conn)->table('laboratories')->insertGetId([
                    'name' => $cleanLabName,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
        }

        // Permitir crear/enlazar grupo de equivalencia nuevo desde el modal de aprobación
        if ($newGroupName !== null && trim($newGroupName) !== '' && Schema::connection($conn)->hasTable('groups_products')) {
            $cleanGroupName = app(GroupResolverService::class)->normalize($newGroupName);
            $existingGroup = DB::connection($conn)->table('groups_products')
                ->whereRaw('UPPER(TRIM(name)) = ?', [$cleanGroupName])
                ->value('id');
            $finalChanges['group_id'] = $existingGroup
                ? (int) $existingGroup
                : (int) DB::connection($conn)->table('groups_products')->insertGetId([
                    'name' => $cleanGroupName,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
        }

        // Normalizar active_ingredient si viene en la aprobación (mayúsculas sin tildes)
        if (array_key_exists('active_ingredient', $finalChanges) && $finalChanges['active_ingredient'] !== null) {
            $cleanIng = app(ProductNameStandardizationService::class)->normalizeActiveIngredient((string) $finalChanges['active_ingredient']);
            $finalChanges['active_ingredient'] = $cleanIng;
        }

        // Homologar origin_id si proviene de un tenant y no existe en master_catalog.origins
        if (!empty($finalChanges['origin_id']) && is_numeric($finalChanges['origin_id']) && Schema::connection($conn)->hasTable('origins')) {
            $originId = (int) $finalChanges['origin_id'];
            $existsInMaster = DB::connection($conn)->table('origins')->where('id', $originId)->exists();
            if (!$existsInMaster) {
                $originName = $this->resolveOriginNameFallback($originId, $changeRequest->tenant_id, $conn);
                if ($originName !== null && trim($originName) !== '') {
                    $cleanOriginName = mb_strtoupper(trim($originName));
                    $existingByName = DB::connection($conn)->table('origins')
                        ->whereRaw('UPPER(TRIM(name)) = ?', [$cleanOriginName])
                        ->value('id');
                    $finalChanges['origin_id'] = $existingByName
                        ? (int) $existingByName
                        : (int) DB::connection($conn)->table('origins')->insertGetId([
                            'name' => $cleanOriginName,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                }
            }
        }

        if (empty($finalChanges)) {
            throw new InvalidArgumentException('No hay atributos maestros válidos para aplicar.');
        }

        $masterProductId = $this->resolveMasterProductId($conn, $changeRequest);
        if ($masterProductId <= 0) {
            throw new InvalidArgumentException('No se encontró el producto maestro vinculado para aplicar los cambios.');
        }

        $prodCols = array_flip(Schema::connection($conn)->getColumnListing('products'));
        $updatePayload = array_intersect_key($finalChanges, $prodCols);

        // Autoridad del Master: al aprobar en Master el nombre siempre sobrescribe en tenants vinculados.
        // is_name_locked solo protege contra comandos automáticos de estandarización, nunca contra réplica Master.
        if (array_key_exists('name', $updatePayload) && isset($prodCols['is_name_locked'])) {
            $updatePayload['is_name_locked'] = true;
        }

        // Centralizar imagen de tenant en el storage oficial del Master al aprobar (sin depender de un tenant suspendible)
        if (array_key_exists('photo_url', $updatePayload)) {
            $centralPhoto = $this->ingestPhotoToMasterStorage(
                (string) ($updatePayload['photo_url'] ?? ''),
                $changeRequest->tenant_id
            );
            if ($centralPhoto === null) {
                Log::warning("MasterProductChangeRequest #{$changeRequest->id}: photo_url omitida (no accesible, formato inválido o esquema inseguro); se conserva foto oficial previa.");
                unset($updatePayload['photo_url'], $finalChanges['photo_url']);
            } else {
                $updatePayload['photo_url'] = $centralPhoto;
                $finalChanges['photo_url'] = $centralPhoto;
            }
        }

        $updatePayload['updated_at'] = now();
        $barcode = trim((string) ($changeRequest->barcode ?? ''));
        $autoApprovedCount = 0;

        DB::connection($conn)->transaction(function () use (
            $conn,
            $masterProductId,
            $updatePayload,
            $changeRequest,
            $finalChanges,
            $reviewNotes,
            $reviewerId,
            $reviewerName,
            $barcode,
            &$autoApprovedCount
        ) {
            DB::connection($conn)
                ->table('products')
                ->where('id', $masterProductId)
                ->update($updatePayload);

            $now = now();
            $changeRequest->update([
                'master_product_id' => $masterProductId,
                'proposed_changes' => $finalChanges,
                'status' => MasterChangeRequestStatusEnum::Approved->value,
                'reviewed_by_user_id' => $reviewerId,
                'reviewed_by_name' => $reviewerName,
                'review_notes' => $reviewNotes !== null ? trim($reviewNotes) : null,
                'reviewed_at' => $now,
            ]);

            // Aprobar automáticamente otras solicitudes pendientes del mismo producto (mismo master_product_id o barcode)
            // sin re-aplicar valores antiguos para no sobrescribir la ficha recién aprobada.
            $siblingQuery = MasterProductChangeRequest::on($conn)
                ->where('status', MasterChangeRequestStatusEnum::Pending->value)
                ->where('id', '!=', $changeRequest->id)
                ->where(function ($sub) use ($masterProductId, $barcode): void {
                    $sub->where('master_product_id', $masterProductId);
                    if ($barcode !== '') {
                        $sub->orWhere('barcode', $barcode);
                    }
                });

            $siblingNote = "Aprobada automáticamente junto con la solicitud #{$changeRequest->id}.";
            $autoApprovedCount = $siblingQuery->update([
                'master_product_id' => $masterProductId,
                'status' => MasterChangeRequestStatusEnum::Approved->value,
                'reviewed_by_user_id' => $reviewerId,
                'reviewed_by_name' => $reviewerName,
                'review_notes' => $siblingNote,
                'reviewed_at' => $now,
                'updated_at' => $now,
            ]);
        });

        // Disparar réplica controlada (encolada) hacia los tenants vinculados
        app(MasterCatalogService::class)->propagateProductToTenants($masterProductId, $updatePayload);

        $fresh = $changeRequest->fresh();
        $fresh->setAttribute('auto_approved_siblings', $autoApprovedCount);

        return $fresh;
    }

    /**
     * Rechaza una solicitud pendiente dejando constancia de auditoría y motivo.
     */
    public function rejectRequest(
        int $requestId,
        ?string $reviewNotes,
        ?int $reviewerId,
        ?string $reviewerName
    ): MasterProductChangeRequest {
        $conn = $this->getMasterConnection();
        $changeRequest = MasterProductChangeRequest::on($conn)->findOrFail($requestId);

        if ($changeRequest->status !== MasterChangeRequestStatusEnum::Pending) {
            throw new InvalidArgumentException('Solo se pueden rechazar solicitudes en estado pendiente.');
        }

        $changeRequest->update([
            'status' => MasterChangeRequestStatusEnum::Rejected->value,
            'reviewed_by_user_id' => $reviewerId,
            'reviewed_by_name' => $reviewerName,
            'review_notes' => $reviewNotes !== null ? trim($reviewNotes) : null,
            'reviewed_at' => now(),
        ]);

        return $changeRequest->fresh();
    }

    /**
     * Aprueba múltiples solicitudes pendientes en lote.
     *
     * @param array<int, int> $ids
     * @return array{processed: int, failed: int, errors: array<int, string>}
     */
    public function bulkApprove(
        array $ids,
        ?string $reviewNotes,
        ?int $reviewerId,
        ?string $reviewerName
    ): array {
        $conn = $this->getMasterConnection();
        $processed = 0;
        $failed = 0;
        $errors = [];

        foreach ($ids as $id) {
            try {
                $status = MasterProductChangeRequest::on($conn)->where('id', (int) $id)->value('status');
                // Si ya fue aprobada en cascada junto con otra solicitud del mismo producto en este lote, omitir sin error
                if ($status === MasterChangeRequestStatusEnum::Approved->value) {
                    $processed++;
                    continue;
                }

                $this->approveRequest((int) $id, null, $reviewNotes, $reviewerId, $reviewerName);
                $processed++;
            } catch (\Throwable $e) {
                $failed++;
                $errors[] = "#{$id}: " . $e->getMessage();
            }
        }

        return [
            'processed' => $processed,
            'failed' => $failed,
            'errors' => $errors,
        ];
    }

    /**
     * Rechaza múltiples solicitudes pendientes en lote.
     *
     * @param array<int, int> $ids
     * @return array{processed: int, failed: int, errors: array<int, string>}
     */
    public function bulkReject(
        array $ids,
        string $reviewNotes,
        ?int $reviewerId,
        ?string $reviewerName
    ): array {
        $processed = 0;
        $failed = 0;
        $errors = [];

        foreach ($ids as $id) {
            try {
                $this->rejectRequest((int) $id, $reviewNotes, $reviewerId, $reviewerName);
                $processed++;
            } catch (\Throwable $e) {
                $failed++;
                $errors[] = "#{$id}: " . $e->getMessage();
            }
        }

        return [
            'processed' => $processed,
            'failed' => $failed,
            'errors' => $errors,
        ];
    }

    /**
     * Lista todos los tenants no maestros para el selector de filtro por productos activos.
     *
     * @return array<int, array{id: string, company_name: string, domain: string|null, is_demo: bool, label: string}>
     */
    public function listActiveTenants(): array
    {
        $centralConn = (string) config('tenancy.database.central_connection', 'mysql');
        if (!Schema::connection($centralConn)->hasTable('tenants')) {
            return [];
        }

        $tenants = Tenant::on($centralConn)
            ->with('domains:id,tenant_id,domain')
            ->select(['id', 'company_name', 'is_master', 'is_demo'])
            ->where(function ($query): void {
                $query->whereNull('is_master')->orWhere('is_master', false);
            })
            ->orderBy('company_name')
            ->orderBy('id')
            ->get();

        return $tenants->map(static function (Tenant $tenant): array {
            $companyName = trim((string) ($tenant->company_name ?? ''));
            $domain = $tenant->domains->first()?->domain;
            $isDemo = (bool) ($tenant->is_demo ?? false);
            $displayName = $companyName !== '' ? $companyName : (string) $tenant->id;
            $suffixParts = [];
            if ($companyName !== '') {
                $suffixParts[] = (string) $tenant->id;
            }
            if ($domain !== null && $domain !== '') {
                $suffixParts[] = (string) $domain;
            }
            if ($isDemo) {
                $suffixParts[] = 'demo';
            }

            $label = empty($suffixParts)
                ? $displayName
                : $displayName . ' (' . implode(' · ', $suffixParts) . ')';

            return [
                'id' => (string) $tenant->id,
                'company_name' => $displayName,
                'domain' => $domain !== null ? (string) $domain : null,
                'is_demo' => $isDemo,
                'label' => $label,
            ];
        })->values()->toArray();
    }

    /**
     * Filtra solicitudes cuyo barcode exista como producto no borrado y fuera de cuarentena en el tenant indicado.
     */
    protected function applyTenantActiveProductsFilter(Builder $query, string $masterConn, string $tenantId): void
    {
        $cleanTenantId = trim($tenantId);
        if ($cleanTenantId === '') {
            return;
        }

        $centralConn = (string) config('tenancy.database.central_connection', 'mysql');
        if (!Schema::connection($centralConn)->hasTable('tenants')) {
            throw new RuntimeException("La tabla central 'tenants' no está disponible.");
        }

        $tenant = Tenant::on($centralConn)
            ->select(['id', 'is_master', 'data'])
            ->where('id', $cleanTenantId)
            ->first();

        if (!$tenant || $tenant->isMaster()) {
            throw new InvalidArgumentException("El tenant '{$cleanTenantId}' no existe o no es válido para filtrar productos.");
        }

        $dbName = trim((string) ($tenant->tenancy_db_name ?? $tenant->getAttribute('tenancy_db_name') ?? ''));
        if ($dbName === '' && method_exists($tenant, 'database')) {
            $dbName = trim((string) $tenant->database()->getName());
        }

        if ($dbName === '' || preg_match('/^[a-zA-Z0-9_]+$/', $dbName) !== 1) {
            throw new InvalidArgumentException("La base de datos del tenant '{$cleanTenantId}' no es válida.");
        }

        $baseConfig = config("database.connections.{$masterConn}");
        if (!is_array($baseConfig)) {
            throw new RuntimeException("La configuración de conexión '{$masterConn}' no está disponible.");
        }

        // Conexión temporal sobre el mismo servidor de master_catalog para inspeccionar esquema del tenant
        $tempConn = 'master_tenant_filter_check';
        config(["database.connections.{$tempConn}" => array_merge($baseConfig, ['database' => $dbName])]);
        DB::purge($tempConn);

        try {
            if (!Schema::connection($tempConn)->hasTable('products')) {
                throw new InvalidArgumentException("El tenant '{$cleanTenantId}' no tiene tabla de productos accesible.");
            }

            $hasDeletedAt = Schema::connection($tempConn)->hasColumn('products', 'deleted_at');
            $hasPendingApproval = Schema::connection($tempConn)->hasColumn('products', 'is_pending_approval');
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::warning("applyTenantActiveProductsFilter: no se pudo acceder a la BD '{$dbName}' del tenant '{$cleanTenantId}': " . $e->getMessage());
            throw new InvalidArgumentException("No se pudo acceder a la base de datos del tenant '{$cleanTenantId}'.");
        } finally {
            DB::purge($tempConn);
        }

        $conditions = [
            'barcode IS NOT NULL',
            "TRIM(barcode) != ''",
        ];
        if ($hasDeletedAt) {
            $conditions[] = 'deleted_at IS NULL';
        }
        if ($hasPendingApproval) {
            $conditions[] = 'is_pending_approval = 0';
        }

        $whereSql = implode(' AND ', $conditions);
        $subquerySql = "(SELECT DISTINCT TRIM(barcode) AS barcode FROM `{$dbName}`.`products` WHERE {$whereSql}) AS tenant_active_products";

        $query->join(
            DB::raw($subquerySql),
            'tenant_active_products.barcode',
            '=',
            'master_product_change_requests.barcode'
        );
    }

    /**
     * Lista todos los orígenes (id, name) desde master_catalog con fallback a la BD central.
     *
     * @return array<int, array{id: int, name: string}>
     */
    public function listAllOrigins(): array
    {
        $conn = $this->getMasterConnection();
        $rows = [];

        if (Schema::connection($conn)->hasTable('origins')) {
            $rows = DB::connection($conn)
                ->table('origins')
                ->select(['id', 'name'])
                ->whereNotNull('name')
                ->whereRaw("TRIM(name) != ''")
                ->orderBy('name')
                ->get()
                ->map(static fn ($row): array => [
                    'id' => (int) $row->id,
                    'name' => (string) $row->name,
                ])
                ->toArray();
        }

        if (empty($rows)) {
            $centralConn = (string) config('tenancy.database.central_connection', 'mysql');
            if ($centralConn !== $conn && Schema::connection($centralConn)->hasTable('origins')) {
                $rows = DB::connection($centralConn)
                    ->table('origins')
                    ->select(['id', 'name'])
                    ->whereNotNull('name')
                    ->whereRaw("TRIM(name) != ''")
                    ->orderBy('name')
                    ->get()
                    ->map(static fn ($row): array => [
                        'id' => (int) $row->id,
                        'name' => (string) $row->name,
                    ])
                    ->toArray();
            }
        }

        return $rows;
    }

    /**
     * Resuelve el nombre de un origin_id desde la BD central o desde la BD del tenant solicitante.
     */
    protected function resolveOriginNameFallback(int $originId, ?string $tenantId, string $masterConn): ?string
    {
        $centralConn = (string) config('tenancy.database.central_connection', 'mysql');
        if ($centralConn !== $masterConn && Schema::connection($centralConn)->hasTable('origins')) {
            $name = DB::connection($centralConn)->table('origins')->where('id', $originId)->value('name');
            if ($name !== null && trim((string) $name) !== '') {
                return (string) $name;
            }
        }

        $cleanTenantId = trim((string) ($tenantId ?? ''));
        if ($cleanTenantId === '' || $cleanTenantId === ProductNameStandardizationService::NORMALIZER_TENANT_ID) {
            return null;
        }

        $centralBaseConfig = config("database.connections.{$centralConn}") ?: config("database.connections.{$masterConn}");
        if (!is_array($centralBaseConfig) || !Schema::connection($centralConn)->hasTable('tenants')) {
            return null;
        }

        $tenant = Tenant::on($centralConn)->select(['id', 'data'])->where('id', $cleanTenantId)->first();
        $dbName = '';
        if ($tenant) {
            $dbName = trim((string) ($tenant->tenancy_db_name ?? $tenant->getAttribute('tenancy_db_name') ?? ''));
            if ($dbName === '' && method_exists($tenant, 'database')) {
                $dbName = trim((string) $tenant->database()->getName());
            }
        }
        if ($dbName === '') {
            $dbName = (string) config('tenancy.database.prefix', 'tenant')
                . $cleanTenantId
                . (string) config('tenancy.database.suffix', '');
        }
        if ($dbName === '' || preg_match('/^[a-zA-Z0-9_]+$/', $dbName) !== 1) {
            return null;
        }

        $tempConn = 'master_tenant_origin_approve_lookup';
        config(["database.connections.{$tempConn}" => array_merge($centralBaseConfig, ['database' => $dbName])]);
        DB::purge($tempConn);
        try {
            if (!Schema::connection($tempConn)->hasTable('origins')) {
                return null;
            }
            $name = DB::connection($tempConn)->table('origins')->where('id', $originId)->value('name');
            return ($name !== null && trim((string) $name) !== '') ? (string) $name : null;
        } catch (\Throwable $e) {
            Log::warning("resolveOriginNameFallback: error leyendo origins en tenant '{$cleanTenantId}': " . $e->getMessage());
            return null;
        } finally {
            DB::purge($tempConn);
        }
    }

    /**
     * Lista todos los grupos de equivalencia (id, name) del catálogo maestro para selectores UI.
     *
     * @return array<int, array{id: int, name: string}>
     */
    public function listAllGroups(): array
    {
        $conn = $this->getMasterConnection();
        if (!Schema::connection($conn)->hasTable('groups_products')) {
            return [];
        }

        return DB::connection($conn)
            ->table('groups_products')
            ->select(['id', 'name'])
            ->whereNotNull('name')
            ->whereRaw("TRIM(name) != ''")
            ->orderBy('name')
            ->get()
            ->map(static fn ($row): array => [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
            ])
            ->toArray();
    }

    /**
     * Resuelve el ID del producto maestro por master_product_id o barcode.
     */
    protected function resolveMasterProductId(string $conn, MasterProductChangeRequest $changeRequest): int
    {
        if (!empty($changeRequest->master_product_id)) {
            $exists = DB::connection($conn)
                ->table('products')
                ->where('id', (int) $changeRequest->master_product_id)
                ->exists();
            if ($exists) {
                return (int) $changeRequest->master_product_id;
            }
        }

        $barcode = trim((string) ($changeRequest->barcode ?? ''));
        if ($barcode !== '') {
            $foundId = DB::connection($conn)
                ->table('products')
                ->where('barcode', $barcode)
                ->value('id');
            if ($foundId) {
                return (int) $foundId;
            }
        }

        return 0;
    }

    /**
     * Valida y centraliza una imagen propuesta por un tenant en el storage público oficial del Master.
     * Si la imagen no existe en disco, excede el tamaño o no es una imagen válida, retorna null.
     */
    public function ingestPhotoToMasterStorage(?string $rawUrl, ?string $tenantId = null): ?string
    {
        $url = trim((string) ($rawUrl ?? ''));
        if ($url === '') {
            return null;
        }

        $lower = strtolower($url);
        if (str_starts_with($lower, 'javascript:') || str_starts_with($lower, 'data:')) {
            return null;
        }

        $allowedMimes = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];
        $maxBytes = 5 * 1024 * 1024; // 5 MB

        $parsedPath = parse_url($url, PHP_URL_PATH);
        $pathToCheck = is_string($parsedPath) && $parsedPath !== '' ? $parsedPath : $url;

        // Bloquear path traversal
        if (str_contains($pathToCheck, '..')) {
            return null;
        }

        $isTenantAsset = str_contains(strtolower($pathToCheck), '/tenancy/assets/')
            || str_contains(strtolower($pathToCheck), '/storage/tenant');

        // Si es URL externa HTTPS/HTTP que NO depende de storage local de tenant, validar y conservar
        if (!$isTenantAsset && (str_starts_with($lower, 'http://') || str_starts_with($lower, 'https://'))) {
            return filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
        }

        // Extraer ruta relativa dentro del disco público del tenant o central
        $relativePath = ltrim($pathToCheck, '/');
        if (preg_match('#tenancy/assets/(.+)$#i', $relativePath, $m) === 1) {
            $relativePath = $m[1];
        } elseif (preg_match('#storage/tenant[^/]+/(.+)$#i', $relativePath, $m) === 1) {
            $relativePath = $m[1];
        } elseif (str_starts_with($relativePath, 'storage/')) {
            $relativePath = substr($relativePath, 8);
        }

        $relativePath = ltrim($relativePath, '/');
        if ($relativePath === '' || str_contains($relativePath, '..')) {
            return null;
        }

        // Si ya está alojada en el directorio central del Master, devolverla directamente
        if (str_starts_with($relativePath, 'master/products/')) {
            return Storage::disk('public')->exists($relativePath) ? $relativePath : null;
        }

        $candidatePaths = [];
        if (!empty($tenantId)) {
            $suffix = (string) config('tenancy.filesystem.suffix_base', 'tenant');
            $cleanTenantId = preg_replace('/[^a-zA-Z0-9_-]/', '', $tenantId) ?? '';
            if ($cleanTenantId !== '') {
                $candidatePaths[] = storage_path("{$suffix}{$cleanTenantId}/app/public/{$relativePath}");
                $candidatePaths[] = storage_path("tenant{$cleanTenantId}/app/public/{$relativePath}");
            }
        }
        $candidatePaths[] = storage_path("app/public/{$relativePath}");

        $sourceFile = null;
        foreach ($candidatePaths as $candidate) {
            if (is_file($candidate) && is_readable($candidate)) {
                $sourceFile = $candidate;
                break;
            }
        }

        if ($sourceFile === null) {
            Log::warning("ingestPhotoToMasterStorage: archivo origen no encontrado para '{$url}' (tenant: {$tenantId}).");
            return null;
        }

        $size = filesize($sourceFile);
        if ($size === false || $size <= 0 || $size > $maxBytes) {
            Log::warning("ingestPhotoToMasterStorage: tamaño inválido ({$size} bytes) para '{$sourceFile}'.");
            return null;
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($sourceFile);
        if (!isset($allowedMimes[$mime])) {
            Log::warning("ingestPhotoToMasterStorage: MIME no permitido '{$mime}' para '{$sourceFile}'.");
            return null;
        }

        $contents = file_get_contents($sourceFile);
        if ($contents === false) {
            return null;
        }

        $hash = hash('sha256', $contents);
        $targetPath = "master/products/{$hash}.{$allowedMimes[$mime]}";

        if (!Storage::disk('public')->exists($targetPath)) {
            Storage::disk('public')->put($targetPath, $contents);
        }

        return $targetPath;
    }
}
