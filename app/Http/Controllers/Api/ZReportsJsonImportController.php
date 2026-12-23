<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Configuration\ImportZReportsJsonRequest;
use App\Http\Resources\Configuration\ZReportsJsonImportResource;
use App\Services\Fiscal\ZReportsJsonImportService;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

/**
 * Controlador delgado para previsualizar e importar Reportes Z y Libros de Ventas desde JSON.
 */
class ZReportsJsonImportController extends Controller
{
    public function __construct(
        protected ZReportsJsonImportService $service
    ) {}

    /**
     * Analiza el archivo JSON de Reportes Z sin escribir en base de datos.
     */
    public function preview(ImportZReportsJsonRequest $request): JsonResponse
    {
        $fullPath = $this->storeUploadedJson($request);

        try {
            $result = $this->service->preview($fullPath);

            return (new ZReportsJsonImportResource([
                'message' => 'Archivo JSON de Reportes Z analizado correctamente.',
                'summary' => $result['summary'],
                'books' => $result['books'],
                'warnings' => $result['warnings'],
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
     * Ejecuta la importación de Reportes Z y Libros de Ventas (o simulación dry-run).
     */
    public function execute(ImportZReportsJsonRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $fullPath = $this->storeUploadedJson($request);
        $dryRun = (bool) ($validated['dry_run'] ?? false);

        try {
            $result = $this->service->execute($fullPath, [
                'dry_run' => $dryRun,
                'duplicate_strategy' => $validated['duplicate_strategy'] ?? 'skip',
                'sync_sales_books' => array_key_exists('sync_sales_books', $validated)
                    ? (bool) $validated['sync_sales_books']
                    : true,
                'close_sales_books' => array_key_exists('close_sales_books', $validated)
                    ? (bool) $validated['close_sales_books']
                    : true,
            ]);

            return (new ZReportsJsonImportResource([
                'message' => $dryRun
                    ? 'Simulación de Reportes Z completada sin escribir datos.'
                    : 'Reportes Z y Libros de Ventas importados con éxito.',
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
                'message' => 'Error durante la importación de Reportes Z: ' . $e->getMessage(),
            ], 500);
        } finally {
            @unlink($fullPath);
        }
    }

    private function storeUploadedJson(ImportZReportsJsonRequest $request): string
    {
        $file = $request->file('file');
        $storedPath = $file->store('imports/z-reports-json');
        $fullPath = storage_path('app/private/' . $storedPath);
        if (!is_file($fullPath)) {
            $fullPath = storage_path('app/' . $storedPath);
        }

        return $fullPath;
    }
}
