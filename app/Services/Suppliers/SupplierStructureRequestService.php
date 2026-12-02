<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Enums\SupplierStructureRequestStatus;
use App\Jobs\PropagateSupplierStructureJob;
use App\Models\Supplier;
use App\Models\SupplierConnection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class SupplierStructureRequestService
{
    private const STRUCTURE_KEYS = [
        'start_row',
        'cod_supplier',
        'name',
        'barcode_match',
        'unit_cost',
        'unit_cost_usd',
        'unit_cost_usd_with_discount',
        'active_ingredient',
        'laboratory',
        'expiration',
        'quantity',
        'credit_days',
        'fixed_credit_days',
        'currency',
        'file_keyword',
    ];

    public function __construct(
        protected SupplierMasterSyncService $masterSyncService
    ) {}

    /**
     * Evalúa si la estructura guardada por un tenant difiere de la plantilla oficial en Master.
     * Si el Master no tiene plantilla para ese formato, promueve automáticamente.
     * Si ya tiene una plantilla y difiere, registra una solicitud pendiente para aprobación.
     *
     * @param array<string, mixed> $proposedStructure
     * @return array{status: string, request_id: int|null}
     */
    public function submitIfChangedFromTenant(
        Supplier $supplier,
        SupplierConnection $connection,
        string $formatType,
        array $proposedStructure,
        ?int $userId = null,
        ?string $userName = null
    ): array {
        $isTenant = function_exists('tenancy') && tenancy()->initialized;
        if (!$isTenant) {
            return ['status' => 'central', 'request_id' => null];
        }

        $typeValue = $supplier->type instanceof \App\Enums\SupplierType
            ? $supplier->type->value
            : (string) ($supplier->type ?? 'drogueria');

        if ($typeValue === 'externo') {
            return ['status' => 'skipped_external', 'request_id' => null];
        }

        $masterConn = $this->masterSyncService->getMasterConnectionName();
        $this->ensureRequestsTable($masterConn);

        $masterSupplierId = $this->resolveMasterSupplierId($masterConn, $supplier);
        if (!$masterSupplierId) {
            $this->masterSyncService->promoteLocalConnectionToMaster($supplier, $connection);
            return ['status' => 'promoted', 'request_id' => null];
        }

        $structureColumn = match ($formatType) {
            'tertiary' => 'tertiary_structure',
            'secondary' => 'secondary_structure',
            default => 'structure',
        };

        $masterConnRow = null;
        if (Schema::connection($masterConn)->hasTable('supplier_connections')) {
            $masterConnRow = DB::connection($masterConn)->table('supplier_connections')
                ->where('supplier_id', $masterSupplierId)
                ->whereIn('type', ['file', 'email'])
                ->first();
        }

        $rawMasterStruct = $masterConnRow?->$structureColumn ?? null;
        $currentStructure = is_string($rawMasterStruct)
            ? json_decode($rawMasterStruct, true)
            : (is_array($rawMasterStruct) ? $rawMasterStruct : null);

        // Si el Master aún no tiene estructura para este formato, promover automáticamente
        if (empty($currentStructure)) {
            $this->masterSyncService->promoteLocalConnectionToMaster($supplier, $connection);
            return ['status' => 'promoted', 'request_id' => null];
        }

        $normalizedCurrent = $this->normalizeStructure($currentStructure);
        $normalizedProposed = $this->normalizeStructure($proposedStructure);

        if ($normalizedCurrent === $normalizedProposed) {
            return ['status' => 'unchanged', 'request_id' => null];
        }

        $tenant = tenancy()->tenant;
        $tenantId = (string) ($tenant?->id ?? 'unknown');
        $tenantName = (string) ($tenant?->name ?? $tenant?->id ?? 'Tenant');

        $existingPending = DB::connection($masterConn)
            ->table('supplier_structure_requests')
            ->where('master_supplier_id', $masterSupplierId)
            ->where('tenant_id', $tenantId)
            ->where('format_type', $formatType)
            ->where('status', SupplierStructureRequestStatus::PENDING->value)
            ->first();

        $payload = [
            'master_supplier_id' => $masterSupplierId,
            'supplier_name' => $supplier->name,
            'supplier_rif' => $supplier->rif,
            'tenant_id' => $tenantId,
            'tenant_name' => $tenantName,
            'connection_type' => $connection->type ?? 'file',
            'format_type' => $formatType,
            'current_structure' => json_encode($normalizedCurrent),
            'proposed_structure' => json_encode($normalizedProposed),
            'requested_by_user_id' => $userId,
            'requested_by_name' => $userName,
            'status' => SupplierStructureRequestStatus::PENDING->value,
            'updated_at' => now(),
        ];

        if ($existingPending) {
            DB::connection($masterConn)
                ->table('supplier_structure_requests')
                ->where('id', $existingPending->id)
                ->update($payload);

            return ['status' => 'request_created', 'request_id' => (int) $existingPending->id];
        }

        $payload['created_at'] = now();
        $requestId = (int) DB::connection($masterConn)
            ->table('supplier_structure_requests')
            ->insertGetId($payload);

        return ['status' => 'request_created', 'request_id' => $requestId];
    }

    /**
     * Lista paginada de solicitudes de actualización para el panel Master.
     *
     * @param array<string, mixed> $filters
     */
    public function listRequests(array $filters = []): LengthAwarePaginator
    {
        $masterConn = $this->masterSyncService->getMasterConnectionName();
        $this->ensureRequestsTable($masterConn);

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(5, min(100, (int) ($filters['per_page'] ?? 15)));
        $status = $filters['status'] ?? 'pending';
        $search = trim((string) ($filters['search'] ?? ''));

        $query = DB::connection($masterConn)
            ->table('supplier_structure_requests')
            ->select([
                'id',
                'master_supplier_id',
                'supplier_name',
                'supplier_rif',
                'tenant_id',
                'tenant_name',
                'connection_type',
                'format_type',
                'current_structure',
                'proposed_structure',
                'requested_by_user_id',
                'requested_by_name',
                'status',
                'reviewed_by_name',
                'review_notes',
                'reviewed_at',
                'created_at',
            ]);

        if (!empty($status) && $status !== 'all') {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('supplier_name', 'LIKE', "%{$search}%")
                    ->orWhere('supplier_rif', 'LIKE', "%{$search}%")
                    ->orWhere('tenant_id', 'LIKE', "%{$search}%")
                    ->orWhere('tenant_name', 'LIKE', "%{$search}%");
            });
        }

        $total = (clone $query)->count();
        $items = $query->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get()
            ->map(function ($row) {
                $row->current_structure = is_string($row->current_structure)
                    ? (json_decode($row->current_structure, true) ?: [])
                    : ($row->current_structure ?: []);
                $row->proposed_structure = is_string($row->proposed_structure)
                    ? (json_decode($row->proposed_structure, true) ?: [])
                    : ($row->proposed_structure ?: []);
                return $row;
            });

        return new LengthAwarePaginator($items, $total, $perPage, $page);
    }

    /**
     * Retorna el conteo de solicitudes pendientes en el Master.
     */
    public function pendingCount(): int
    {
        $masterConn = $this->masterSyncService->getMasterConnectionName();
        if (!Schema::connection($masterConn)->hasTable('supplier_structure_requests')) {
            return 0;
        }

        return (int) DB::connection($masterConn)
            ->table('supplier_structure_requests')
            ->where('status', SupplierStructureRequestStatus::PENDING->value)
            ->count();
    }

    /**
     * Aprueba una solicitud, actualiza la plantilla oficial en Master y propaga a los tenants.
     */
    public function approveRequest(int $requestId, ?string $reviewerName = null, ?string $notes = null): object
    {
        $masterConn = $this->masterSyncService->getMasterConnectionName();
        $this->ensureRequestsTable($masterConn);

        $req = DB::connection($masterConn)
            ->table('supplier_structure_requests')
            ->where('id', $requestId)
            ->first();

        if (!$req) {
            throw new \InvalidArgumentException("No se encontró la solicitud #{$requestId}.");
        }

        if ($req->status !== SupplierStructureRequestStatus::PENDING->value) {
            throw new \InvalidArgumentException('Esta solicitud ya fue revisada anteriormente.');
        }

        $proposedStructure = is_string($req->proposed_structure)
            ? (json_decode($req->proposed_structure, true) ?: [])
            : (array) $req->proposed_structure;

        $structureColumn = match ($req->format_type) {
            'tertiary' => 'tertiary_structure',
            'secondary' => 'secondary_structure',
            default => 'structure',
        };

        $masterSupplierId = (int) $req->master_supplier_id;
        $connectionType = (string) ($req->connection_type ?: 'file');

        DB::connection($masterConn)->transaction(function () use (
            $masterConn,
            $requestId,
            $masterSupplierId,
            $connectionType,
            $structureColumn,
            $proposedStructure,
            $req,
            $reviewerName,
            $notes
        ) {
            if ($masterSupplierId > 0 && Schema::connection($masterConn)->hasTable('supplier_connections')) {
                $existingMasterConn = DB::connection($masterConn)
                    ->table('supplier_connections')
                    ->where('supplier_id', $masterSupplierId)
                    ->where('type', $connectionType)
                    ->first();

                if ($existingMasterConn) {
                    DB::connection($masterConn)
                        ->table('supplier_connections')
                        ->where('id', $existingMasterConn->id)
                        ->update([
                            $structureColumn => json_encode($proposedStructure),
                            'updated_at' => now(),
                        ]);
                } else {
                    DB::connection($masterConn)
                        ->table('supplier_connections')
                        ->insert([
                            'supplier_id' => $masterSupplierId,
                            'type' => $connectionType,
                            'host' => $req->supplier_name . ' (Excel)',
                            'pasv' => false,
                            'has_header' => false,
                            $structureColumn => json_encode($proposedStructure),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                }
            }

            DB::connection($masterConn)
                ->table('supplier_structure_requests')
                ->where('id', $requestId)
                ->update([
                    'status' => SupplierStructureRequestStatus::APPROVED->value,
                    'reviewed_by_name' => $reviewerName,
                    'review_notes' => $notes,
                    'reviewed_at' => now(),
                    'updated_at' => now(),
                ]);
        });

        if ($masterSupplierId > 0) {
            PropagateSupplierStructureJob::dispatch(
                $masterSupplierId,
                $connectionType,
                [$structureColumn => $proposedStructure]
            );
        }

        return DB::connection($masterConn)
            ->table('supplier_structure_requests')
            ->where('id', $requestId)
            ->first();
    }

    /**
     * Rechaza una solicitud de cambio de plantilla sin modificar el Master.
     */
    public function rejectRequest(int $requestId, ?string $reviewerName = null, ?string $notes = null): object
    {
        $masterConn = $this->masterSyncService->getMasterConnectionName();
        $this->ensureRequestsTable($masterConn);

        $req = DB::connection($masterConn)
            ->table('supplier_structure_requests')
            ->where('id', $requestId)
            ->first();

        if (!$req) {
            throw new \InvalidArgumentException("No se encontró la solicitud #{$requestId}.");
        }

        if ($req->status !== SupplierStructureRequestStatus::PENDING->value) {
            throw new \InvalidArgumentException('Esta solicitud ya fue revisada anteriormente.');
        }

        DB::connection($masterConn)
            ->table('supplier_structure_requests')
            ->where('id', $requestId)
            ->update([
                'status' => SupplierStructureRequestStatus::REJECTED->value,
                'reviewed_by_name' => $reviewerName,
                'review_notes' => $notes,
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);

        return DB::connection($masterConn)
            ->table('supplier_structure_requests')
            ->where('id', $requestId)
            ->first();
    }

    /**
     * Normaliza un mapa de estructura Excel para comparación consistente.
     *
     * @param array<mixed> $raw
     * @return array<string, mixed>
     */
    public function normalizeStructure(array $raw): array
    {
        $assoc = [];

        // Soportar formato antiguo indexado [{"target": "name", "file_field": "B"}]
        if (array_is_list($raw)) {
            foreach ($raw as $item) {
                if (is_array($item) && !empty($item['target']) && !empty($item['file_field'])) {
                    $assoc[(string) $item['target']] = (string) $item['file_field'];
                }
            }
        } else {
            $assoc = $raw;
        }

        $normalized = [];
        foreach (self::STRUCTURE_KEYS as $key) {
            if (!array_key_exists($key, $assoc)) {
                continue;
            }
            $val = $assoc[$key];
            if ($val === null || $val === '' || $val === 'null') {
                continue;
            }
            if ($key === 'start_row') {
                $normalized[$key] = (int) $val;
            } else {
                $normalized[$key] = is_string($val) ? trim($val) : $val;
            }
        }

        return $normalized;
    }

    private function resolveMasterSupplierId(string $masterConn, Supplier $supplier): ?int
    {
        if (!Schema::connection($masterConn)->hasTable('suppliers')) {
            return null;
        }

        if (!empty($supplier->rif)) {
            $cleanRif = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim((string) $supplier->rif)));
            if ($cleanRif !== '') {
                $matchedId = DB::connection($masterConn)->table('suppliers')
                    ->whereRaw("UPPER(REPLACE(REPLACE(REPLACE(rif, '-', ''), ' ', ''), '.', '')) = ?", [$cleanRif])
                    ->value('id');
                if ($matchedId) {
                    return (int) $matchedId;
                }
            }
        }

        $existsById = DB::connection($masterConn)->table('suppliers')
            ->where('id', $supplier->id)
            ->exists();

        return $existsById ? (int) $supplier->id : null;
    }

    private function ensureRequestsTable(string $masterConn): void
    {
        if (Schema::connection($masterConn)->hasTable('supplier_structure_requests')) {
            return;
        }

        try {
            Schema::connection($masterConn)->create('supplier_structure_requests', function ($table) {
                $table->id();
                $table->unsignedBigInteger('master_supplier_id')->nullable()->index();
                $table->string('supplier_name');
                $table->string('supplier_rif', 50)->nullable()->index();
                $table->string('tenant_id', 100)->index();
                $table->string('tenant_name', 150)->nullable();
                $table->string('connection_type', 30)->default('file');
                $table->string('format_type', 20)->default('primary');
                $table->json('current_structure')->nullable();
                $table->json('proposed_structure');
                $table->unsignedBigInteger('requested_by_user_id')->nullable();
                $table->string('requested_by_name', 150)->nullable();
                $table->string('status', 20)->default('pending')->index();
                $table->string('reviewed_by_name', 150)->nullable();
                $table->text('review_notes')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();
            });
        } catch (\Throwable $e) {
            Log::warning('No se pudo crear tabla supplier_structure_requests en Master: ' . $e->getMessage());
        }
    }
}
