<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Central\ReplicateDemoTenantRequest;
use App\Http\Requests\Demo\DemoSyncInvoicesRequest;
use App\Models\Tenant;
use App\Services\Demo\DemoMasterSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DemoSyncController extends Controller
{
    public function __construct(
        private readonly DemoMasterSyncService $demoMasterSyncService
    ) {
    }

    /**
     * Sincroniza todos los productos del catálogo Master hacia el tenant Demo.
     */
    public function syncProductsFromMaster(Request $request): JsonResponse
    {
        if (!$this->demoMasterSyncService->isDemoContext($request->getHost())) {
            return $this->forbiddenDemoResponse();
        }

        try {
            $result = $this->demoMasterSyncService->syncProductsFromMaster();

            return response()->json([
                'message' => sprintf(
                    'Productos sincronizados desde Master: %d nuevos, %d existentes (total Master: %d).',
                    $result['inserted'],
                    $result['skipped'],
                    $result['total_master']
                ),
                'data' => $result,
            ]);
        } catch (\Throwable $e) {
            \Log::error('Error en syncProductsFromMaster: ' . $e->getMessage(), ['exception' => $e]);

            return response()->json([
                'message' => 'No se pudieron sincronizar los productos desde Master: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Sincroniza todos los proveedores del catálogo Master hacia el tenant Demo.
     */
    public function syncSuppliersFromMaster(Request $request): JsonResponse
    {
        if (!$this->demoMasterSyncService->isDemoContext($request->getHost())) {
            return $this->forbiddenDemoResponse();
        }

        try {
            $result = $this->demoMasterSyncService->syncSuppliersFromMaster();

            return response()->json([
                'message' => sprintf(
                    'Proveedores sincronizados desde Master: %d nuevos, %d actualizados (total Master: %d).',
                    $result['created'],
                    $result['updated'],
                    $result['total_master']
                ),
                'data' => $result,
            ]);
        } catch (\Throwable $e) {
            \Log::error('Error en syncSuppliersFromMaster: ' . $e->getMessage(), ['exception' => $e]);

            return response()->json([
                'message' => 'No se pudieron sincronizar los proveedores desde Master: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Copia todas las facturas pendientes (por pagar) desde farmaciabs hacia el tenant Demo.
     */
    public function syncPendingInvoices(DemoSyncInvoicesRequest $request): JsonResponse
    {
        if (!$this->demoMasterSyncService->isDemoContext($request->getHost())) {
            return $this->forbiddenDemoResponse();
        }

        try {
            $sourceHint = (string) ($request->validated('source_tenant') ?? 'farmaciabs');
            $result = $this->demoMasterSyncService->syncPendingInvoicesFromTenant($sourceHint);

            return response()->json([
                'message' => sprintf(
                    'Facturas pendientes sincronizadas desde %s: %d importadas, %d omitidas.',
                    $result['source_tenant'],
                    $result['inserted'],
                    $result['skipped']
                ),
                'data' => $result,
            ]);
        } catch (\Throwable $e) {
            \Log::error('Error en syncPendingInvoices: ' . $e->getMessage(), ['exception' => $e]);

            return response()->json([
                'message' => 'No se pudieron sincronizar las facturas pendientes: ' . $e->getMessage(),
            ], 500);
        }
    }

    private function forbiddenDemoResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'Esta acción está habilitada únicamente para el entorno Demo.',
        ], 403);
    }

    /**
     * Replica toda la base de datos de farmaciabs hacia el tenant Demo desde el panel central.
     */
    public function replicateDemoTenant(ReplicateDemoTenantRequest $request, string $id): JsonResponse
    {
        try {
            $demoTenant = Tenant::with('domains')->findOrFail($id);
            if (!$this->demoMasterSyncService->isDemoTenantModel($demoTenant)) {
                return $this->forbiddenDemoResponse();
            }

            $validated = $request->validated();
            $sourceHint = (string) ($validated['source_tenant'] ?? 'farmaciabs');
            $syncCatalog = (bool) ($validated['sync_catalog'] ?? true);

            $result = $this->demoMasterSyncService->replicateDatabaseToDemo(
                $demoTenant,
                $sourceHint,
                $syncCatalog
            );

            return response()->json([
                'message' => sprintf(
                    'BD replicada desde %s (%d tablas) hacia Demo.',
                    $result['source_tenant'],
                    $result['tables_replicated']
                ),
                'data' => $result,
            ]);
        } catch (\Throwable $e) {
            \Log::error('Error en replicateDemoTenant: ' . $e->getMessage(), ['exception' => $e]);

            return response()->json([
                'message' => 'No se pudo replicar la BD hacia Demo: ' . $e->getMessage(),
            ], 500);
        }
    }
}
