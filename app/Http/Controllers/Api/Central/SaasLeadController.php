<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Central;

use App\Contracts\Tenancy\SaasLeadServiceInterface;
use App\Exports\SaasLeadsExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Central\ImportSaasLeadsRequest;
use App\Http\Requests\Central\QuickUpdateSaasLeadRequest;
use App\Http\Requests\Central\StoreSaasLeadRequest;
use App\Http\Requests\Central\UpdateSaasLeadRequest;
use App\Http\Resources\Central\SaasLeadResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SaasLeadController extends Controller
{
    public function __construct(
        protected SaasLeadServiceInterface $leadService
    ) {
    }

    /**
     * Listado paginado de potenciales clientes con métricas para el tablero.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = [
            'search' => $request->query('search', ''),
            'channel' => $request->query('channel', 'all'),
            'status' => $request->query('status', 'all'),
            'follow_up' => $request->query('follow_up', 'all'),
        ];

        $perPage = (int) $request->query('per_page', 25);
        $sortBy = (string) $request->query('sort_by', 'created_at');
        $sortDir = (string) $request->query('sort_dir', 'desc');

        $result = $this->leadService->list($filters, $perPage, $sortBy, $sortDir);
        $paginator = $result['paginator'];

        return response()->json([
            'data' => SaasLeadResource::collection($paginator->items()),
            'metrics' => $result['metrics'],
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Registrar un nuevo potencial cliente.
     */
    public function store(StoreSaasLeadRequest $request): JsonResponse
    {
        $lead = $this->leadService->create($request->validated());

        return response()->json([
            'message' => 'Potencial cliente registrado exitosamente.',
            'data' => new SaasLeadResource($lead),
        ], 201);
    }

    /**
     * Actualizar un potencial cliente existente.
     */
    public function update(UpdateSaasLeadRequest $request, int $id): JsonResponse
    {
        $lead = $this->leadService->update($id, $request->validated());

        return response()->json([
            'message' => 'Potencial cliente actualizado exitosamente.',
            'data' => new SaasLeadResource($lead),
        ]);
    }

    /**
     * Actualización rápida de estado, canal, farmacia o próximo seguimiento desde la tabla.
     */
    public function quickUpdate(QuickUpdateSaasLeadRequest $request, int $id): JsonResponse
    {
        $lead = $this->leadService->quickUpdate($id, $request->validated());

        return response()->json([
            'message' => 'Registro actualizado.',
            'data' => new SaasLeadResource($lead),
        ]);
    }

    /**
     * Eliminar lógicamente un potencial cliente.
     */
    public function destroy(int $id): JsonResponse
    {
        $this->leadService->delete($id);

        return response()->json([
            'message' => 'Potencial cliente eliminado.',
        ]);
    }

    /**
     * Importar masivamente contactos desde un JSON (por ejemplo, exportado de WhatsApp).
     */
    public function importJson(ImportSaasLeadsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $summary = $this->leadService->importFromJson(
            $validated['leads'],
            (string) ($validated['default_channel'] ?? 'whatsapp'),
            (string) ($validated['default_status'] ?? 'contacted'),
            (bool) ($validated['update_existing'] ?? false)
        );

        return response()->json([
            'message' => sprintf(
                'Importación completada: %d creados, %d actualizados, %d omitidos.',
                $summary['created'],
                $summary['updated'],
                $summary['skipped']
            ),
            'data' => $summary,
        ]);
    }

    /**
     * Exportar potenciales clientes filtrados a Excel (.xlsx) o CSV para Google Sheets.
     */
    public function export(Request $request): BinaryFileResponse
    {
        $filters = [
            'search' => $request->query('search', ''),
            'channel' => $request->query('channel', 'all'),
            'status' => $request->query('status', 'all'),
            'follow_up' => $request->query('follow_up', 'all'),
        ];

        $format = strtolower((string) $request->query('format', 'xlsx')) === 'csv' ? 'csv' : 'xlsx';
        $rows = $this->leadService->getExportRows($filters);
        $filename = 'potenciales_clientes_' . now()->format('Y-m-d_His') . '.' . $format;

        return Excel::download(
            new SaasLeadsExport($rows),
            $filename,
            $format === 'csv' ? ExcelFormat::CSV : ExcelFormat::XLSX
        );
    }
}
