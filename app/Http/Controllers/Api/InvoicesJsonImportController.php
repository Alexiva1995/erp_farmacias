<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Configuration\ExecuteInvoicesJsonRequest;
use App\Http\Requests\Configuration\LookupBarcodeImportRequest;
use App\Http\Requests\Configuration\PreviewInvoiceDocumentRequest;
use App\Http\Requests\Configuration\PreviewInvoicesJsonRequest;
use App\Http\Requests\Configuration\SearchProductsImportRequest;
use App\Http\Resources\Configuration\InvoicesJsonImportResource;
use App\Services\Invoices\InvoiceDocumentAiService;
use App\Services\Invoices\InvoicesJsonImportService;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Controlador para previsualizar, enlazar productos e importar facturas de compra en Bs desde JSON.
 */
class InvoicesJsonImportController extends Controller
{
    public function __construct(
        protected InvoicesJsonImportService $service,
        protected InvoiceDocumentAiService $documentAiService
    ) {}

    /**
     * Lista los proveedores activos para asignación o corrección manual.
     */
    public function suppliers(): JsonResponse
    {
        return (new InvoicesJsonImportResource([
            'message' => 'Proveedores cargados correctamente.',
            'suppliers' => $this->service->listSuppliers(),
        ]))->response();
    }

    /**
     * Busca productos del inventario para enlace manual desde el diálogo de importación.
     */
    public function searchProducts(SearchProductsImportRequest $request): JsonResponse
    {
        $validated = $request->validated();

        return (new InvoicesJsonImportResource([
            'message' => 'Productos consultados correctamente.',
            'products' => $this->service->searchProducts(
                (string) ($validated['q'] ?? ''),
                (int) ($validated['limit'] ?? 20)
            ),
        ]))->response();
    }

    /**
     * Busca un código de barras escaneado en inventario y luego en Catálogo Maestro.
     */
    public function lookupBarcode(LookupBarcodeImportRequest $request): JsonResponse
    {
        $validated = $request->validated();

        return (new InvoicesJsonImportResource([
            'message' => 'Consulta de código de barras completada.',
            'lookup' => $this->service->lookupByBarcode((string) $validated['barcode']),
        ]))->response();
    }

    /**
     * Analiza el archivo JSON de facturas y sugiere coincidencias contra el inventario.
     */
    public function preview(PreviewInvoicesJsonRequest $request): JsonResponse
    {
        $fullPath = $this->storeUploadedJson($request);

        try {
            $result = $this->service->preview($fullPath);

            return (new InvoicesJsonImportResource([
                'message' => 'Archivo JSON de facturas analizado correctamente.',
                'summary' => $result['summary'],
                'invoices' => $result['invoices'],
                'suppliers' => $result['suppliers'],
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
     * Analiza PDFs o imágenes de facturas con IA y devuelve la vista previa equivalente al JSON.
     */
    public function previewDocument(PreviewInvoiceDocumentRequest $request): JsonResponse
    {
        $files = $request->file('files', []);

        try {
            $result = $this->service->previewFromDocuments($files, $this->documentAiService);

            return (new InvoicesJsonImportResource([
                'message' => 'Documento(s) de factura analizados correctamente con IA.',
                'summary' => $result['summary'],
                'invoices' => $result['invoices'],
                'suppliers' => $result['suppliers'],
                'warnings' => $result['warnings'],
                'ai_warnings' => $result['ai_warnings'],
                'model_used' => $result['model_used'],
                'temp_documents' => $result['temp_documents'],
            ]))->response();
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Error al analizar el documento de factura: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Sirve un documento temporal (PDF o imagen) para previsualización antes de confirmar la importación.
     */
    public function tempDocument(string $token): BinaryFileResponse|JsonResponse
    {
        $doc = $this->service->getTemporaryDocumentAbsolutePath($token);
        if ($doc === null) {
            return response()->json([
                'message' => 'Documento temporal no encontrado o expirado.',
            ], 404);
        }

        return response()->file($doc['path'], [
            'Content-Type' => $doc['mime_type'],
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /**
     * Crea los productos nuevos confirmados, las facturas en Bs y sus renglones.
     */
    public function execute(ExecuteInvoicesJsonRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $dryRun = (bool) ($validated['dry_run'] ?? false);

        try {
            $result = $this->service->execute($validated);

            return (new InvoicesJsonImportResource([
                'message' => $dryRun
                    ? 'Simulación de facturas completada sin escribir datos.'
                    : 'Facturas importadas con éxito en estado pendiente.',
                'dry_run' => $dryRun,
                'stats' => $result['stats'],
                'created_invoices' => $result['created_invoices'],
                'warnings' => $result['warnings'],
            ]))->response();
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Error durante la importación de facturas: ' . $e->getMessage(),
            ], 500);
        }
    }

    private function storeUploadedJson(PreviewInvoicesJsonRequest $request): string
    {
        $file = $request->file('file');
        $storedPath = $file->store('imports/invoices-json');
        $fullPath = storage_path('app/private/' . $storedPath);
        if (!is_file($fullPath)) {
            $fullPath = storage_path('app/' . $storedPath);
        }

        return $fullPath;
    }
}
