<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Configuration\ImportCashClosingsJsonRequest;
use App\Http\Resources\Configuration\CashClosingsJsonImportResource;
use App\Services\CashClosure\CashClosingsJsonImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * Controlador para previsualizar e importar cierres de caja históricos desde JSON.
 */
class CashClosingsJsonImportController extends Controller
{
    public function __construct(
        protected CashClosingsJsonImportService $service
    ) {}

    /**
     * Retorna los vendedores disponibles para asignar cierres de caja importados.
     */
    public function sellers(): JsonResponse
    {
        $data = $this->service->listSellers('richard');

        return (new CashClosingsJsonImportResource([
            'message' => 'Vendedores cargados correctamente.',
            'sellers' => $data['sellers'],
            'default_seller_id' => $data['default_seller_id'],
        ]))->response();
    }

    /**
     * Analiza el archivo JSON de cierres de caja sin escribir en base de datos.
     */
    public function preview(ImportCashClosingsJsonRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $fullPath = $this->storeUploadedJson($request);

        try {
            $sellerId = isset($validated['seller_id']) ? (int) $validated['seller_id'] : null;
            $result = $this->service->preview($fullPath, $sellerId);

            return (new CashClosingsJsonImportResource([
                'message' => 'Archivo JSON de cierres analizado correctamente.',
                'summary' => $result['summary'],
                'warnings' => $result['warnings'],
                'sample_rows' => $result['sample_rows'],
                'sellers' => $result['sellers'],
                'default_seller_id' => $result['default_seller_id'],
            ]))->response();
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        } finally {
            @unlink($fullPath);
        }
    }

    /**
     * Ejecuta la importación de cierres de caja desde JSON (o simulación dry-run).
     */
    public function execute(ImportCashClosingsJsonRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $fullPath = $this->storeUploadedJson($request);
        $dryRun = (bool) ($validated['dry_run'] ?? false);

        try {
            $result = $this->service->execute($fullPath, [
                'seller_id' => (int) ($validated['seller_id'] ?? (Auth::id() ?: 0)),
                'dry_run' => $dryRun,
                'skip_duplicates' => array_key_exists('skip_duplicates', $validated)
                    ? (bool) $validated['skip_duplicates']
                    : true,
                'consolidate_daily' => array_key_exists('consolidate_daily', $validated)
                    ? (bool) $validated['consolidate_daily']
                    : true,
            ]);

            return (new CashClosingsJsonImportResource([
                'message' => $dryRun
                    ? 'Simulación de cierres completada sin escribir datos.'
                    : 'Cierres de caja importados con éxito.',
                'dry_run' => $dryRun,
                'stats' => $result['stats'],
                'warnings' => $result['warnings'],
            ]))->response();
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Error durante la importación de cierres de caja: ' . $e->getMessage(),
            ], 500);
        } finally {
            @unlink($fullPath);
        }
    }

    private function storeUploadedJson(ImportCashClosingsJsonRequest $request): string
    {
        $file = $request->file('file');
        $storedPath = $file->store('imports/cash-closings-json');
        $fullPath = storage_path('app/private/' . $storedPath);
        if (!is_file($fullPath)) {
            $fullPath = storage_path('app/' . $storedPath);
        }

        return $fullPath;
    }
}
