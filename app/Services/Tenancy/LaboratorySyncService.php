<?php

declare(strict_types=1);

namespace App\Services\Tenancy;

use App\Models\Tenant;
use App\Services\Catalog\LaboratoryResolverService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class LaboratorySyncService
{
    /**
     * Obtiene los grupos de laboratorios de la base de datos maestra (tovaerp_master).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getMasterGroupsLaboratories(): array
    {
        $masterConnection = 'master_catalog';
        if (!Schema::connection($masterConnection)->hasTable('groups_laboratories')) {
            $masterConnection = config('tenancy.database.central_connection', 'mysql');
        }

        if (!Schema::connection($masterConnection)->hasTable('groups_laboratories')) {
            return [];
        }

        return DB::connection($masterConnection)
            ->table('groups_laboratories')
            ->select(['id', 'name', 'created_at', 'updated_at'])
            ->get()
            ->map(fn ($item) => (array) $item)
            ->toArray();
    }

    /**
     * Obtiene los laboratorios de la base de datos maestra (tovaerp_master).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getMasterLaboratories(): array
    {
        $masterConnection = 'master_catalog';
        if (!Schema::connection($masterConnection)->hasTable('laboratories')) {
            $masterConnection = config('tenancy.database.central_connection', 'mysql');
        }

        if (!Schema::connection($masterConnection)->hasTable('laboratories')) {
            return [];
        }

        $query = DB::connection($masterConnection)->table('laboratories');
        $columns = ['id', 'name', 'group_id', 'created_at', 'updated_at'];

        if (Schema::connection($masterConnection)->hasColumn('laboratories', 'parent_id')) {
            $columns[] = 'parent_id';
        }

        return $query->select($columns)
            ->get()
            ->map(fn ($item) => (array) $item)
            ->toArray();
    }

    /**
     * Sincroniza los laboratorios y sus grupos hacia un tenant específico.
     *
     * @param Tenant $tenant
     * @param array<int, array<string, mixed>>|null $masterGroups
     * @param array<int, array<string, mixed>>|null $masterLabs
     * @return int Cantidad de laboratorios sincronizados
     */
    public function syncTenant(
        Tenant $tenant,
        ?array $masterGroups = null,
        ?array $masterLabs = null
    ): int {
        $groups = $masterGroups ?? $this->getMasterGroupsLaboratories();
        $labs = $masterLabs ?? $this->getMasterLaboratories();

        if (empty($labs) && empty($groups)) {
            return 0;
        }

        $tenant->run(function () use ($groups, $labs) {
            // 1. Sincronizar grupos de laboratorios primero por FK
            if (!empty($groups) && Schema::hasTable('groups_laboratories')) {
                DB::table('groups_laboratories')->upsert(
                    $groups,
                    ['id'],
                    ['name', 'updated_at']
                );
            }

            // 2. Sincronizar laboratorios deshabilitando FK temporalmente
            if (!empty($labs) && Schema::hasTable('laboratories')) {
                $hasParentId = Schema::hasColumn('laboratories', 'parent_id');
                $updateColumns = ['name', 'group_id', 'updated_at'];
                if ($hasParentId) {
                    $updateColumns[] = 'parent_id';
                }

                $filteredLabs = array_map(function ($lab) use ($hasParentId) {
                    if (!$hasParentId) {
                        unset($lab['parent_id']);
                    }
                    return $lab;
                }, $labs);

                DB::statement('SET FOREIGN_KEY_CHECKS = 0');
                try {
                    foreach (array_chunk($filteredLabs, 500) as $chunk) {
                        DB::table('laboratories')->upsert(
                            $chunk,
                            ['id'],
                            $updateColumns
                        );
                    }
                } finally {
                    DB::statement('SET FOREIGN_KEY_CHECKS = 1');
                }
            }
        });

        return count($labs);
    }

    /**
     * Sincroniza los laboratorios del master hacia todos los tenants o uno en específico.
     *
     * @param string|null $tenantId
     * @return array<string, int> Resumen de tenants y cantidad sincronizada
     */
    public function syncAllTenants(?string $tenantId = null): array
    {
        $centralConnection = config('tenancy.database.central_connection', 'mysql');
        if (!Schema::connection($centralConnection)->hasTable('tenants')) {
            return [];
        }

        $masterGroups = $this->getMasterGroupsLaboratories();
        $masterLabs = $this->getMasterLaboratories();

        if (empty($masterLabs)) {
            return [];
        }

        $tenantQuery = Tenant::query();
        if ($tenantId !== null) {
            $tenantQuery->where('id', $tenantId);
        }

        $tenants = $tenantQuery->get();
        $results = [];

        foreach ($tenants as $tenant) {
            try {
                $count = $this->syncTenant($tenant, $masterGroups, $masterLabs);
                $results[$tenant->id] = $count;
            } catch (\Throwable $e) {
                Log::error("Error sincronizando laboratorios en tenant {$tenant->id}: " . $e->getMessage(), [
                    'trace' => $e->getTraceAsString(),
                ]);
                $results[$tenant->id] = -1;
            }
        }

        return $results;
    }

    /**
     * Fusiona uno o varios laboratorios duplicados dentro de un laboratorio principal (target)
     * reasignando productos, comisiones de empleados y vínculos de proveedores, y eliminando
     * los duplicados en tovaerp_master, la base central y TODOS los tenants.
     *
     * @param int $targetId ID del laboratorio que prevalece
     * @param array<int, int> $sourceIds IDs de los laboratorios duplicados a absorber y eliminar
     * @return array<string, mixed> Resumen de la operación
     */
    public function mergeLaboratoriesEverywhere(int $targetId, array $sourceIds): array
    {
        $sourceIds = array_values(array_unique(array_filter(
            array_map('intval', $sourceIds),
            fn (int $id) => $id > 0 && $id !== $targetId
        )));

        if (empty($sourceIds)) {
            throw new \InvalidArgumentException('Debe seleccionar al menos un laboratorio diferente al principal para fusionar.');
        }

        // 1. Obtener los datos del laboratorio principal desde la conexión activa o master_catalog
        $activeConn = DB::getDefaultConnection();
        $targetLab = null;

        foreach ([$activeConn, 'master_catalog', config('tenancy.database.central_connection', 'mysql')] as $connName) {
            try {
                if (Schema::connection($connName)->hasTable('laboratories')) {
                    $found = DB::connection($connName)->table('laboratories')->where('id', $targetId)->first();
                    if ($found) {
                        $targetLab = (array) $found;
                        break;
                    }
                }
            } catch (\Throwable) {
                // Continuar probando en las siguientes conexiones
            }
        }

        if (!$targetLab) {
            throw new \RuntimeException("El laboratorio principal (#{$targetId}) no fue encontrado.");
        }

        $processedDatabases = [];
        $totalProductsReassigned = 0;
        $totalDatabasesUpdated = 0;

        // Helper para ejecutar la fusión sobre una conexión específica evitando repetir la misma base de datos física
        $runOnConnection = function (string $connName, string $label) use (
            $targetId,
            $sourceIds,
            $targetLab,
            &$processedDatabases,
            &$totalProductsReassigned,
            &$totalDatabasesUpdated
        ): void {
            try {
                $dbName = (string) DB::connection($connName)->getDatabaseName();
                if ($dbName !== '' && isset($processedDatabases[$dbName])) {
                    return;
                }

                if (!Schema::connection($connName)->hasTable('laboratories')) {
                    return;
                }

                $stats = $this->mergeInSingleConnection($connName, $targetId, $sourceIds, $targetLab);
                if ($dbName !== '') {
                    $processedDatabases[$dbName] = $stats;
                }
                $totalProductsReassigned += $stats['products_updated'];
                $totalDatabasesUpdated++;
            } catch (\Throwable $e) {
                Log::warning("Aviso al fusionar laboratorios en {$label} ({$connName}): " . $e->getMessage());
            }
        };

        // 2. Ejecutar en conexión activa, master_catalog y central
        $runOnConnection($activeConn, 'Activa');
        $runOnConnection('master_catalog', 'Master Catalog');
        $centralConn = config('tenancy.database.central_connection', 'mysql');
        $runOnConnection($centralConn, 'Central');

        // 3. Ejecutar en bases hermanas configuradas opcionalmente vía config('catalog.sibling_envs')
        $siblingConfigs = array_filter(
            (array) config('catalog.sibling_envs', []),
            static fn (mixed $path): bool => is_string($path) && trim($path) !== ''
        );

        $tenantIds = [];
        try {
            if (Schema::connection($centralConn)->hasTable('tenants')) {
                $tenantIds = DB::connection($centralConn)->table('tenants')->pluck('id')->map(fn ($id) => (string) $id)->toArray();
            }
        } catch (\Throwable) {
        }

        foreach ($siblingConfigs as $siblingDb => $envPath) {
            if (isset($processedDatabases[$siblingDb])) {
                continue;
            }

            $connKey = 'merge_ext_' . $siblingDb;
            if ($this->configureExternalDatabaseConnection($connKey, $siblingDb, $envPath, $centralConn)) {
                $runOnConnection($connKey, $siblingDb);

                // Si aún no teníamos la lista de tenants (ej. ejecutado desde farmaciabs.com), leerla de tovaerp_zorca
                if (empty($tenantIds)) {
                    try {
                        if (Schema::connection($connKey)->hasTable('tenants')) {
                            $tenantIds = DB::connection($connKey)->table('tenants')->pluck('id')->map(fn ($id) => (string) $id)->toArray();
                        }
                    } catch (\Throwable) {
                    }
                }
            }
        }

        // 4. Ejecutar en TODOS los tenants registrados
        $tenantPrefix = (string) config('tenancy.database.prefix', 'tovaerp_tenant_');
        $tenantSuffix = (string) config('tenancy.database.suffix', '');
        $masterSiblingEnv = (string) (config('catalog.master_sibling_env') ?: config('catalog.sibling_envs.tovaerp_zorca', ''));

        foreach (array_unique($tenantIds) as $tenantIdStr) {
            $tenantDbName = $tenantPrefix . $tenantIdStr . $tenantSuffix;
            if (isset($processedDatabases[$tenantDbName])) {
                continue;
            }

            if ($masterSiblingEnv !== '') {
                $tenantConnKey = 'merge_tenant_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $tenantIdStr);
                if (
                    $this->configureExternalDatabaseConnection(
                        $tenantConnKey,
                        $tenantDbName,
                        $masterSiblingEnv,
                        $centralConn
                    )
                ) {
                    $runOnConnection($tenantConnKey, "Tenant {$tenantIdStr}");
                    DB::purge($tenantConnKey);
                    continue;
                }
            }

            // Fallback nativo para instalaciones donde todos los tenants viven en el mismo servidor
            try {
                $tenant = Tenant::find($tenantIdStr);
                if ($tenant) {
                    $tenant->run(function () use (
                        $targetId,
                        $sourceIds,
                        $targetLab,
                        $tenantDbName,
                        &$processedDatabases,
                        &$totalProductsReassigned,
                        &$totalDatabasesUpdated
                    ): void {
                        if (!Schema::hasTable('laboratories')) {
                            return;
                        }
                        $stats = $this->mergeInSingleConnection(DB::getDefaultConnection(), $targetId, $sourceIds, $targetLab);
                        $processedDatabases[$tenantDbName] = $stats;
                        $totalProductsReassigned += $stats['products_updated'];
                        $totalDatabasesUpdated++;
                    });
                }
            } catch (\Throwable $e) {
                Log::warning("Aviso al fusionar laboratorios en Tenant {$tenantIdStr}: " . $e->getMessage());
            }
        }

        // 5. Limpiar cachés de laboratorios
        try {
            Cache::forget('resources.laboratories');
            Cache::forget('resources.laboratories.mysql');
            Cache::forget('resources.laboratories.master_catalog');
            Cache::forget('resources.laboratories.tenant');
        } catch (\Throwable) {
        }

        return [
            'target_laboratory_id' => $targetId,
            'target_laboratory_name' => $targetLab['name'] ?? '',
            'merged_source_ids' => $sourceIds,
            'databases_updated' => $totalDatabasesUpdated,
            'products_reassigned' => $totalProductsReassigned,
        ];
    }

    /**
     * Desvincula productos (laboratory_id = NULL) y elimina laboratorios en master_catalog,
     * la base central, bases hermanas y todos los tenants.
     *
     * @param array<int, int> $laboratoryIds
     * @return array{deleted_ids: array<int, int>, deleted_names: array<int, string>, skipped_protected: array<int, string>, deleted_laboratories: int, products_unlinked: int, databases_updated: int}
     */
    public function deleteAndUnlinkEverywhere(array $laboratoryIds, bool $protectGenerales = true): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $laboratoryIds),
            static fn (int $id): bool => $id > 0
        )));

        if (empty($ids)) {
            throw new \InvalidArgumentException('Debe seleccionar al menos un laboratorio válido para eliminar.');
        }

        $masterConn = 'master_catalog';
        $deletedNames = [];
        $skippedProtected = [];
        $allowedIds = $ids;

        if (Schema::connection($masterConn)->hasTable('laboratories')) {
            $rows = DB::connection($masterConn)
                ->table('laboratories')
                ->select(['id', 'name'])
                ->whereIn('id', $ids)
                ->get();

            $allowedIds = [];
            foreach ($rows as $row) {
                $upper = mb_strtoupper(trim((string) $row->name));
                if ($protectGenerales && in_array($upper, ['GENERAL', 'GENERALES'], true)) {
                    $skippedProtected[] = (string) $row->name;
                    continue;
                }
                $allowedIds[] = (int) $row->id;
                $deletedNames[] = (string) $row->name;
            }
        }

        if (empty($allowedIds)) {
            throw new \InvalidArgumentException('No quedaron laboratorios elegibles para eliminar (los registros GENERAL/GENERALES están protegidos).');
        }

        $activeConn = DB::getDefaultConnection();
        $centralConn = (string) config('tenancy.database.central_connection', 'mysql');
        $processedDatabases = [];
        $totalProductsUnlinked = 0;
        $totalMasterDeleted = 0;
        $totalDatabasesUpdated = 0;

        $runOnConnection = function (string $connName, string $label, bool $isMaster = false) use (
            $allowedIds,
            &$processedDatabases,
            &$totalProductsUnlinked,
            &$totalMasterDeleted,
            &$totalDatabasesUpdated
        ): void {
            try {
                $dbName = (string) DB::connection($connName)->getDatabaseName();
                if ($dbName !== '' && isset($processedDatabases[$dbName])) {
                    return;
                }

                if (!Schema::connection($connName)->hasTable('laboratories')) {
                    return;
                }

                $stats = $this->unlinkAndDeleteInSingleConnection($connName, $allowedIds);
                if ($dbName !== '') {
                    $processedDatabases[$dbName] = $stats;
                }

                $totalProductsUnlinked += $stats['products_unlinked'];
                if ($isMaster) {
                    $totalMasterDeleted = $stats['laboratories_deleted'];
                }
                $totalDatabasesUpdated++;
            } catch (\Throwable $e) {
                Log::warning("Aviso al eliminar y desvincular laboratorios en {$label} ({$connName}): " . $e->getMessage());
            }
        };

        $runOnConnection($masterConn, 'Master Catalog', true);
        $runOnConnection($activeConn, 'Activa', $activeConn === $masterConn);
        $runOnConnection($centralConn, 'Central');

        $siblingConfigs = array_filter(
            (array) config('catalog.sibling_envs', []),
            static fn (mixed $path): bool => is_string($path) && trim($path) !== ''
        );

        $tenantIds = [];
        try {
            if (Schema::connection($centralConn)->hasTable('tenants')) {
                $tenantIds = DB::connection($centralConn)->table('tenants')->pluck('id')->map(fn ($id) => (string) $id)->toArray();
            }
        } catch (\Throwable) {
        }

        foreach ($siblingConfigs as $siblingDb => $envPath) {
            if (isset($processedDatabases[$siblingDb])) {
                continue;
            }

            $connKey = 'unlink_ext_' . $siblingDb;
            if ($this->configureExternalDatabaseConnection($connKey, $siblingDb, $envPath, $centralConn)) {
                $runOnConnection($connKey, $siblingDb);

                if (empty($tenantIds)) {
                    try {
                        if (Schema::connection($connKey)->hasTable('tenants')) {
                            $tenantIds = DB::connection($connKey)->table('tenants')->pluck('id')->map(fn ($id) => (string) $id)->toArray();
                        }
                    } catch (\Throwable) {
                    }
                }
            }
        }

        $tenantPrefix = (string) config('tenancy.database.prefix', 'tovaerp_tenant_');
        $tenantSuffix = (string) config('tenancy.database.suffix', '');
        $masterSiblingEnv = (string) (config('catalog.master_sibling_env') ?: config('catalog.sibling_envs.tovaerp_zorca', ''));

        foreach (array_unique($tenantIds) as $tenantIdStr) {
            $tenantDbName = $tenantPrefix . $tenantIdStr . $tenantSuffix;
            if (isset($processedDatabases[$tenantDbName])) {
                continue;
            }

            if ($masterSiblingEnv !== '') {
                $tenantConnKey = 'unlink_tenant_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $tenantIdStr);
                if ($this->configureExternalDatabaseConnection($tenantConnKey, $tenantDbName, $masterSiblingEnv, $centralConn)) {
                    $runOnConnection($tenantConnKey, "Tenant {$tenantIdStr}");
                    DB::purge($tenantConnKey);
                }
                continue;
            }

            try {
                $tenant = Tenant::find($tenantIdStr);
                if ($tenant) {
                    $tenant->run(function () use ($allowedIds, $tenantDbName, &$processedDatabases, &$totalProductsUnlinked, &$totalDatabasesUpdated): void {
                        if (!Schema::hasTable('laboratories')) {
                            return;
                        }
                        $stats = $this->unlinkAndDeleteInSingleConnection(DB::getDefaultConnection(), $allowedIds);
                        $processedDatabases[$tenantDbName] = $stats;
                        $totalProductsUnlinked += $stats['products_unlinked'];
                        $totalDatabasesUpdated++;
                    });
                }
            } catch (\Throwable $e) {
                Log::warning("Aviso al eliminar y desvincular laboratorios en Tenant {$tenantIdStr}: " . $e->getMessage());
            }
        }

        try {
            Cache::forget('resources.laboratories');
            Cache::forget('resources.laboratories.mysql');
            Cache::forget('resources.laboratories.master_catalog');
            Cache::forget('resources.laboratories.tenant');
        } catch (\Throwable) {
        }

        return [
            'deleted_ids' => $allowedIds,
            'deleted_names' => $deletedNames,
            'skipped_protected' => $skippedProtected,
            'deleted_laboratories' => $totalMasterDeleted > 0 ? $totalMasterDeleted : count($allowedIds),
            'products_unlinked' => $totalProductsUnlinked,
            'databases_updated' => $totalDatabasesUpdated,
        ];
    }

    /**
     * Desvincula productos y elimina los laboratorios indicados en una única conexión.
     *
     * @param array<int, int> $laboratoryIds
     * @return array{products_unlinked: int, laboratories_deleted: int}
     */
    private function unlinkAndDeleteInSingleConnection(string $connName, array $laboratoryIds): array
    {
        return DB::connection($connName)->transaction(function () use ($connName, $laboratoryIds): array {
            $productsUnlinked = 0;

            if (Schema::connection($connName)->hasTable('products') && Schema::connection($connName)->hasColumn('products', 'laboratory_id')) {
                $productsUnlinked = DB::connection($connName)
                    ->table('products')
                    ->whereIn('laboratory_id', $laboratoryIds)
                    ->update(['laboratory_id' => null]);
            }

            if (Schema::connection($connName)->hasTable('supplier_laboratories') && Schema::connection($connName)->hasColumn('supplier_laboratories', 'laboratory_id')) {
                DB::connection($connName)
                    ->table('supplier_laboratories')
                    ->whereIn('laboratory_id', $laboratoryIds)
                    ->delete();
            }

            if (Schema::connection($connName)->hasTable('employee_laboratory') && Schema::connection($connName)->hasColumn('employee_laboratory', 'laboratory_id')) {
                DB::connection($connName)
                    ->table('employee_laboratory')
                    ->whereIn('laboratory_id', $laboratoryIds)
                    ->delete();
            }

            $deleted = DB::connection($connName)
                ->table('laboratories')
                ->whereIn('id', $laboratoryIds)
                ->delete();

            return [
                'products_unlinked' => (int) $productsUnlinked,
                'laboratories_deleted' => (int) $deleted,
            ];
        });
    }

    /**
     * Realiza la reasignación de llaves foráneas y eliminación de laboratorios duplicados en una conexión dada.
     *
     * @param string $conn
     * @param int $targetId
     * @param array<int, int> $sourceIds
     * @param array<string, mixed> $targetLab
     * @return array{products_updated: int, labs_deleted: int}
     */
    protected function mergeInSingleConnection(
        string $conn,
        int $targetId,
        array $sourceIds,
        array $targetLab
    ): array {
        $productsUpdated = 0;
        $labsDeleted = 0;

        DB::connection($conn)->statement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            // 1. Asegurar que el laboratorio principal exista en esta conexión con su mismo ID
            $existsTarget = DB::connection($conn)->table('laboratories')->where('id', $targetId)->exists();
            if (!$existsTarget) {
                $insertData = [
                    'id' => $targetId,
                    'name' => $targetLab['name'],
                    'group_id' => $targetLab['group_id'] ?? null,
                    'created_at' => $targetLab['created_at'] ?? now(),
                    'updated_at' => now(),
                ];
                if (Schema::connection($conn)->hasColumn('laboratories', 'parent_id')) {
                    $insertData['parent_id'] = $targetLab['parent_id'] ?? null;
                }
                DB::connection($conn)->table('laboratories')->insert($insertData);
            } else {
                // Mantener sincronizado el nombre y el grupo oficial del laboratorio destino
                $updateTarget = [
                    'name' => $targetLab['name'],
                    'updated_at' => now(),
                ];

                if (!empty($targetLab['group_id'])) {
                    $updateTarget['group_id'] = $targetLab['group_id'];
                } else {
                    // Si el laboratorio destino no tenía grupo asignado pero alguno de los absorbidos sí tiene grupo, heredarlo
                    $donorWithGroup = DB::connection($conn)->table('laboratories')
                        ->whereIn('id', $sourceIds)
                        ->whereNotNull('group_id')
                        ->first();
                    if ($donorWithGroup && !empty($donorWithGroup->group_id)) {
                        $updateTarget['group_id'] = $donorWithGroup->group_id;
                    }
                }

                if (
                    array_key_exists('parent_id', $targetLab)
                    && Schema::connection($conn)->hasColumn('laboratories', 'parent_id')
                ) {
                    $updateTarget['parent_id'] = $targetLab['parent_id'];
                }

                DB::connection($conn)->table('laboratories')
                    ->where('id', $targetId)
                    ->update($updateTarget);
            }

            // 2. Reasignar productos al laboratorio principal
            if (
                Schema::connection($conn)->hasTable('products')
                && Schema::connection($conn)->hasColumn('products', 'laboratory_id')
            ) {
                $productsUpdated = DB::connection($conn)->table('products')
                    ->whereIn('laboratory_id', $sourceIds)
                    ->update(['laboratory_id' => $targetId]);
            }

            $inList = implode(',', array_map('intval', $sourceIds));

            // 3. Reasignar relaciones con empleados (employee_laboratory)
            if (
                Schema::connection($conn)->hasTable('employee_laboratory')
                && Schema::connection($conn)->hasColumn('employee_laboratory', 'laboratory_id')
            ) {
                DB::connection($conn)->statement(
                    "UPDATE IGNORE `employee_laboratory` SET `laboratory_id` = ? WHERE `laboratory_id` IN ({$inList})",
                    [$targetId]
                );
                DB::connection($conn)->table('employee_laboratory')
                    ->whereIn('laboratory_id', $sourceIds)
                    ->delete();
            }

            // 4. Reasignar relaciones con proveedores (supplier_laboratories)
            if (
                Schema::connection($conn)->hasTable('supplier_laboratories')
                && Schema::connection($conn)->hasColumn('supplier_laboratories', 'laboratory_id')
            ) {
                DB::connection($conn)->statement(
                    "UPDATE IGNORE `supplier_laboratories` SET `laboratory_id` = ? WHERE `laboratory_id` IN ({$inList})",
                    [$targetId]
                );
                DB::connection($conn)->table('supplier_laboratories')
                    ->whereIn('laboratory_id', $sourceIds)
                    ->delete();
            }

            // 5. Reasignar parent_id si la tabla laboratories maneja jerarquía
            if (Schema::connection($conn)->hasColumn('laboratories', 'parent_id')) {
                DB::connection($conn)->table('laboratories')
                    ->whereIn('parent_id', $sourceIds)
                    ->update(['parent_id' => $targetId]);
            }

            // 6. Eliminar definitivamente los laboratorios absorbidos
            $labsDeleted = DB::connection($conn)->table('laboratories')
                ->whereIn('id', $sourceIds)
                ->delete();
        } finally {
            DB::connection($conn)->statement('SET FOREIGN_KEY_CHECKS = 1');
        }

        return [
            'products_updated' => $productsUpdated,
            'labs_deleted' => $labsDeleted,
        ];
    }

    /**
     * Reconcilia laboratorios de todos los tenants (o uno específico) contra master_catalog:
     * aplica renombres/grupos, deduce fusiones históricas por productos y nombre normalizado,
     * reasigna relaciones y elimina huérfanos resueltos.
     *
     * @return array<string, array<string, mixed>>
     */
    public function reconcileAllTenants(?string $tenantId = null, bool $dryRun = false): array
    {
        $centralConnection = (string) config('tenancy.database.central_connection', 'mysql');
        if (!Schema::connection($centralConnection)->hasTable('tenants')) {
            return [];
        }

        $masterGroups = $this->getMasterGroupsLaboratories();
        $masterLabs = $this->getMasterLaboratories();
        if (empty($masterLabs)) {
            return [];
        }

        $masterConn = 'master_catalog';
        if (!Schema::connection($masterConn)->hasTable('laboratories')) {
            $masterConn = $centralConnection;
        }

        $masterLabIds = [];
        $masterLabsByNormalized = [];
        $resolver = app(LaboratoryResolverService::class);

        foreach ($masterLabs as $mLab) {
            $id = (int) $mLab['id'];
            $masterLabIds[$id] = true;
            $norm = $resolver->normalize((string) ($mLab['name'] ?? ''));
            if ($norm !== '' && !isset($masterLabsByNormalized[$norm])) {
                $masterLabsByNormalized[$norm] = $id;
            }
        }

        // Precargar índice ligero de productos de master_catalog para evitar consultas N+1
        $masterProductsByBarcode = [];
        $masterProductsById = [];
        $masterProductsByName = [];

        if (Schema::connection($masterConn)->hasTable('products')) {
            $hasDeletedAt = Schema::connection($masterConn)->hasColumn('products', 'deleted_at');
            $mpQuery = DB::connection($masterConn)
                ->table('products')
                ->select(['id', 'barcode', 'name', 'laboratory_id'])
                ->whereNotNull('laboratory_id');

            if ($hasDeletedAt) {
                $mpQuery->whereNull('deleted_at');
            }

            $mpQuery->orderBy('id')->chunk(2000, function ($rows) use (
                $masterLabIds,
                &$masterProductsByBarcode,
                &$masterProductsById,
                &$masterProductsByName
            ): void {
                foreach ($rows as $row) {
                    $labId = (int) $row->laboratory_id;
                    if (!isset($masterLabIds[$labId])) {
                        continue;
                    }

                    $masterProductsById[(int) $row->id] = $labId;

                    $barcode = trim((string) ($row->barcode ?? ''));
                    if ($barcode !== '' && !isset($masterProductsByBarcode[$barcode])) {
                        $masterProductsByBarcode[$barcode] = $labId;
                    }

                    $normName = mb_strtoupper(trim((string) ($row->name ?? '')));
                    if ($normName !== '' && !isset($masterProductsByName[$normName])) {
                        $masterProductsByName[$normName] = $labId;
                    }
                }
            });
        }

        $tenantQuery = Tenant::query();
        if ($tenantId !== null) {
            $tenantQuery->where('id', $tenantId);
        }

        $results = [];
        foreach ($tenantQuery->get() as $tenant) {
            try {
                $results[$tenant->id] = $this->reconcileTenantFromMaster(
                    $tenant,
                    $masterGroups,
                    $masterLabs,
                    $masterLabIds,
                    $masterLabsByNormalized,
                    $masterProductsByBarcode,
                    $masterProductsById,
                    $masterProductsByName,
                    $resolver,
                    $dryRun
                );
            } catch (\Throwable $e) {
                Log::error("Error reconciliando laboratorios en tenant {$tenant->id}: " . $e->getMessage());
                $results[$tenant->id] = [
                    'status' => 'error',
                    'error' => $e->getMessage(),
                ];
            }
        }

        if (!$dryRun) {
            try {
                Cache::forget('resources.laboratories');
                Cache::forget('resources.laboratories.mysql');
                Cache::forget('resources.laboratories.master_catalog');
                Cache::forget('resources.laboratories.tenant');
            } catch (\Throwable) {
            }
        }

        return $results;
    }

    /**
     * Ejecuta la reconciliación de laboratorios dentro de un tenant específico.
     *
     * @param array<int, array<string, mixed>> $masterGroups
     * @param array<int, array<string, mixed>> $masterLabs
     * @param array<int, bool> $masterLabIds
     * @param array<string, int> $masterLabsByNormalized
     * @param array<string, int> $masterProductsByBarcode
     * @param array<int, int> $masterProductsById
     * @param array<string, int> $masterProductsByName
     * @return array<string, mixed>
     */
    protected function reconcileTenantFromMaster(
        Tenant $tenant,
        array $masterGroups,
        array $masterLabs,
        array $masterLabIds,
        array $masterLabsByNormalized,
        array $masterProductsByBarcode,
        array $masterProductsById,
        array $masterProductsByName,
        LaboratoryResolverService $resolver,
        bool $dryRun
    ): array {
        $summary = [
            'status' => 'ok',
            'dry_run' => $dryRun,
            'synced_master_labs' => count($masterLabs),
            'renamed_labs' => 0,
            'orphans_found' => 0,
            'orphans_mapped' => 0,
            'orphans_deleted' => 0,
            'products_reassigned' => 0,
            'unresolved_orphans' => [],
        ];

        $masterNamesById = [];
        foreach ($masterLabs as $mLab) {
            $masterNamesById[(int) $mLab['id']] = (string) ($mLab['name'] ?? '');
        }

        $tenant->run(function () use (
            &$summary,
            $masterGroups,
            $masterLabs,
            $masterLabIds,
            $masterNamesById,
            $masterLabsByNormalized,
            $masterProductsByBarcode,
            $masterProductsById,
            $masterProductsByName,
            $resolver,
            $dryRun
        ): void {
            if (!Schema::hasTable('laboratories')) {
                return;
            }

            $tenantLabs = DB::table('laboratories')->select(['id', 'name'])->get();
            $orphanLabs = [];

            foreach ($tenantLabs as $tLab) {
                $tId = (int) $tLab->id;
                $tName = (string) ($tLab->name ?? '');

                if (isset($masterLabIds[$tId])) {
                    if ($masterNamesById[$tId] !== $tName) {
                        $summary['renamed_labs']++;
                    }
                    continue;
                }

                $orphanLabs[$tId] = $tName;
            }

            $summary['orphans_found'] = count($orphanLabs);

            // 1. Sincronizar grupos y laboratorios vigentes desde master_catalog (aplica renombres y group_id)
            if (!$dryRun) {
                if (!empty($masterGroups) && Schema::hasTable('groups_laboratories')) {
                    DB::table('groups_laboratories')->upsert($masterGroups, ['id'], ['name', 'updated_at']);
                }

                $hasParentId = Schema::hasColumn('laboratories', 'parent_id');
                $updateColumns = ['name', 'group_id', 'updated_at'];
                if ($hasParentId) {
                    $updateColumns[] = 'parent_id';
                }

                $filteredLabs = array_map(static function (array $lab) use ($hasParentId): array {
                    if (!$hasParentId) {
                        unset($lab['parent_id']);
                    }
                    return $lab;
                }, $masterLabs);

                DB::statement('SET FOREIGN_KEY_CHECKS = 0');
                try {
                    foreach (array_chunk($filteredLabs, 500) as $chunk) {
                        DB::table('laboratories')->upsert($chunk, ['id'], $updateColumns);
                    }
                } finally {
                    DB::statement('SET FOREIGN_KEY_CHECKS = 1');
                }
            }

            if (empty($orphanLabs)) {
                return;
            }

            $orphanIds = array_keys($orphanLabs);
            $hasProducts = Schema::hasTable('products') && Schema::hasColumn('products', 'laboratory_id');

            // 2. Nivel 1: cruce directo de productos huérfanos contra master_catalog
            $directProductMoves = [];
            $votesByOrphan = [];
            $orphanProductCounts = [];

            if ($hasProducts) {
                $orphanProducts = DB::table('products')
                    ->select(['id', 'barcode', 'name', 'laboratory_id'])
                    ->whereIn('laboratory_id', $orphanIds)
                    ->get();

                foreach ($orphanProducts as $product) {
                    $oLabId = (int) $product->laboratory_id;
                    $orphanProductCounts[$oLabId] = ($orphanProductCounts[$oLabId] ?? 0) + 1;

                    $targetLabId = null;
                    $barcode = trim((string) ($product->barcode ?? ''));
                    if ($barcode !== '' && isset($masterProductsByBarcode[$barcode])) {
                        $targetLabId = $masterProductsByBarcode[$barcode];
                    } elseif (isset($masterProductsById[(int) $product->id])) {
                        $targetLabId = $masterProductsById[(int) $product->id];
                    } else {
                        $normName = mb_strtoupper(trim((string) ($product->name ?? '')));
                        if ($normName !== '' && isset($masterProductsByName[$normName])) {
                            $targetLabId = $masterProductsByName[$normName];
                        }
                    }

                    if ($targetLabId !== null) {
                        $directProductMoves[(int) $product->id] = $targetLabId;
                        $votesByOrphan[$oLabId][$targetLabId] = ($votesByOrphan[$oLabId][$targetLabId] ?? 0) + 1;
                    }
                }
            }

            // 3. Nivel 2 y 3: deducir fusión por mayoría de productos o por nombre normalizado
            $orphanToTarget = [];
            foreach ($orphanLabs as $oId => $oName) {
                if (!empty($votesByOrphan[$oId])) {
                    arsort($votesByOrphan[$oId]);
                    $topTarget = (int) array_key_first($votesByOrphan[$oId]);
                    $orphanToTarget[$oId] = $topTarget;
                    continue;
                }

                $normOrphan = $resolver->normalize($oName);
                if ($normOrphan !== '' && isset($masterLabsByNormalized[$normOrphan])) {
                    $orphanToTarget[$oId] = $masterLabsByNormalized[$normOrphan];
                }
            }

            $summary['orphans_mapped'] = count($orphanToTarget);

            // 4. Reasignar productos y relaciones en modo real
            $productsReassigned = count($directProductMoves);

            if (!$dryRun) {
                DB::statement('SET FOREIGN_KEY_CHECKS = 0');
                try {
                    if ($hasProducts) {
                        // Agrupar movimientos directos por targetId para actualizar en lote
                        $directByTarget = [];
                        foreach ($directProductMoves as $pId => $tId) {
                            $directByTarget[$tId][] = $pId;
                        }
                        foreach ($directByTarget as $tId => $pIds) {
                            foreach (array_chunk($pIds, 500) as $chunk) {
                                DB::table('products')
                                    ->whereIn('id', $chunk)
                                    ->update(['laboratory_id' => $tId]);
                            }
                        }

                        // Reasignar productos locales restantes cuya fusión se dedujo
                        foreach ($orphanToTarget as $oId => $tId) {
                            $affected = DB::table('products')
                                ->where('laboratory_id', $oId)
                                ->update(['laboratory_id' => $tId]);
                            $productsReassigned += $affected;
                        }
                    }

                    // Reasignar supplier_laboratories, employee_laboratory y parent_id por mapeo deducido
                    $hasEmployeeLab = Schema::hasTable('employee_laboratory') && Schema::hasColumn('employee_laboratory', 'laboratory_id');
                    $hasSupplierLab = Schema::hasTable('supplier_laboratories') && Schema::hasColumn('supplier_laboratories', 'laboratory_id');
                    $hasParentId = Schema::hasColumn('laboratories', 'parent_id');

                    foreach ($orphanToTarget as $oId => $tId) {
                        if ($hasEmployeeLab) {
                            DB::statement(
                                'UPDATE IGNORE `employee_laboratory` SET `laboratory_id` = ? WHERE `laboratory_id` = ?',
                                [$tId, $oId]
                            );
                            DB::table('employee_laboratory')->where('laboratory_id', $oId)->delete();
                        }

                        if ($hasSupplierLab) {
                            DB::statement(
                                'UPDATE IGNORE `supplier_laboratories` SET `laboratory_id` = ? WHERE `laboratory_id` = ?',
                                [$tId, $oId]
                            );
                            DB::table('supplier_laboratories')->where('laboratory_id', $oId)->delete();
                        }

                        if ($hasParentId) {
                            DB::table('laboratories')->where('parent_id', $oId)->update(['parent_id' => $tId]);
                        }
                    }

                    // 5. Eliminar huérfanos que ya no tengan productos asociados
                    $stillUsedIds = [];
                    if ($hasProducts) {
                        $stillUsedIds = DB::table('products')
                            ->whereIn('laboratory_id', $orphanIds)
                            ->distinct()
                            ->pluck('laboratory_id')
                            ->map(static fn ($v): int => (int) $v)
                            ->all();
                    }

                    $deletableIds = array_values(array_diff($orphanIds, $stillUsedIds));
                    if (!empty($deletableIds)) {
                        if ($hasEmployeeLab) {
                            DB::table('employee_laboratory')->whereIn('laboratory_id', $deletableIds)->delete();
                        }
                        if ($hasSupplierLab) {
                            DB::table('supplier_laboratories')->whereIn('laboratory_id', $deletableIds)->delete();
                        }
                        foreach (array_chunk($deletableIds, 500) as $chunk) {
                            $summary['orphans_deleted'] += DB::table('laboratories')->whereIn('id', $chunk)->delete();
                        }
                    }

                    foreach ($stillUsedIds as $remId) {
                        $summary['unresolved_orphans'][] = [
                            'id' => $remId,
                            'name' => $orphanLabs[$remId] ?? '',
                            'products_count' => (int) DB::table('products')->where('laboratory_id', $remId)->count(),
                        ];
                    }
                } finally {
                    DB::statement('SET FOREIGN_KEY_CHECKS = 1');
                }
            } else {
                // En simulación, calcular cuántos productos se moverían y qué huérfanos quedarían sin resolver
                $simulatedMoved = count($directProductMoves);
                foreach ($orphanLabs as $oId => $oName) {
                    $totalForOrphan = $orphanProductCounts[$oId] ?? 0;
                    if (isset($orphanToTarget[$oId])) {
                        $alreadyMoved = 0;
                        foreach ($votesByOrphan[$oId] ?? [] as $cnt) {
                            $alreadyMoved += $cnt;
                        }
                        $simulatedMoved += max(0, $totalForOrphan - $alreadyMoved);
                        $summary['orphans_deleted']++;
                    } elseif ($totalForOrphan === 0) {
                        $summary['orphans_deleted']++;
                    } else {
                        $summary['unresolved_orphans'][] = [
                            'id' => $oId,
                            'name' => $oName,
                            'products_count' => $totalForOrphan,
                        ];
                    }
                }
                $productsReassigned = $simulatedMoved;
            }

            $summary['products_reassigned'] = $productsReassigned;
        });

        return $summary;
    }

    /**
     * Configura y verifica una conexión externa hacia otra base de datos del mismo servidor.
     */
    protected function configureExternalDatabaseConnection(
        string $connKey,
        string $databaseName,
        string $fallbackEnvPath,
        string $baseConn
    ): bool {
        $baseConfig = config("database.connections.{$baseConn}") ?? config('database.connections.mysql');
        if (!is_array($baseConfig)) {
            return false;
        }

        // Intentar primero con las credenciales actuales
        $cfg = $baseConfig;
        $cfg['database'] = $databaseName;
        config(["database.connections.{$connKey}" => $cfg]);
        DB::purge($connKey);

        try {
            DB::connection($connKey)->getPdo();
            return true;
        } catch (\Throwable) {
            // Intentar leyendo credenciales del .env hermano
            if (is_readable($fallbackEnvPath)) {
                $user = null;
                $pass = null;
                $lines = file($fallbackEnvPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
                foreach ($lines as $line) {
                    if (str_starts_with(trim($line), 'DB_USERNAME=')) {
                        $user = trim(explode('=', $line, 2)[1] ?? '', " \t\n\r\0\x0B\"'");
                    }
                    if (str_starts_with(trim($line), 'DB_PASSWORD=')) {
                        $pass = trim(explode('=', $line, 2)[1] ?? '', " \t\n\r\0\x0B\"'");
                    }
                }

                if ($user) {
                    try {
                        $cfg['username'] = $user;
                        $cfg['password'] = $pass ?? '';
                        config(["database.connections.{$connKey}" => $cfg]);
                        DB::purge($connKey);
                        DB::connection($connKey)->getPdo();
                        return true;
                    } catch (\Throwable) {
                    }
                }
            }
        }

        return false;
    }
}
