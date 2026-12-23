<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Configuration\ImportPskloudRequest;
use App\Http\Resources\Configuration\PskloudImportResource;
use App\Services\Catalog\PskloudImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * Controlador web para subir e importar paquetes optimizados de PSKloud (.zip).
 */
class PskloudImportController extends Controller
{
    public function __construct(
        protected PskloudImportService $service
    ) {}

    /**
     * Lee el manifest.json del ZIP subido sin modificar la base de datos.
     */
    public function preview(ImportPskloudRequest $request): JsonResponse
    {
        $file = $request->file('package');
        $storedPath = $file->store('imports/pskloud');
        $fullPath = storage_path('app/private/' . $storedPath);
        if (!is_file($fullPath)) {
            $fullPath = storage_path('app/' . $storedPath);
        }

        try {
            $manifest = $this->service->readManifest($fullPath);
            if ($manifest === null) {
                return response()->json([
                    'message' => 'El archivo ZIP no contiene un manifest.json válido de PSKloud.',
                ], 422);
            }

            return (new PskloudImportResource([
                'message' => 'Paquete analizado correctamente.',
                'manifest' => $manifest,
                'audit_report' => $this->service->readAuditReport($fullPath),
            ]))->response();
        } finally {
            @unlink($fullPath);
        }
    }

    /**
     * Ejecuta la importación optimizada de PSKloud sobre el tenant activo.
     */
    public function execute(ImportPskloudRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $file = $request->file('package');
        $storedPath = $file->store('imports/pskloud');
        $fullPath = storage_path('app/private/' . $storedPath);
        if (!is_file($fullPath)) {
            $fullPath = storage_path('app/' . $storedPath);
        }

        $dryRun = (bool) ($validated['dry_run'] ?? false);

        try {
            $manifest = $this->service->readManifest($fullPath);
            if ($manifest === null) {
                return response()->json([
                    'message' => 'El archivo ZIP no contiene un manifest.json válido de PSKloud.',
                ], 422);
            }

            $stats = $this->service->import($fullPath, [
                'dry_run' => $dryRun,
                'sync_master' => array_key_exists('sync_master', $validated) ? (bool) $validated['sync_master'] : true,
                'skip_orders' => (bool) ($validated['skip_orders'] ?? false),
                'skip_order_details' => (bool) ($validated['skip_order_details'] ?? false),
                'chunk' => (int) ($validated['chunk'] ?? 500),
                'seller_id' => (int) (Auth::id() ?: 1),
            ]);

            return (new PskloudImportResource([
                'message' => $dryRun
                    ? 'Simulación completada sin escribir datos.'
                    : 'Importación PSKloud ejecutada con éxito.',
                'dry_run' => $dryRun,
                'manifest' => $manifest,
                'stats' => $stats,
            ]))->response();
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Error durante la importación PSKloud: ' . $e->getMessage(),
            ], 500);
        } finally {
            @unlink($fullPath);
        }
    }
}
