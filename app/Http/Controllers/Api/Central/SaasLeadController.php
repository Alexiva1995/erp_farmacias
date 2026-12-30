<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Central;

use App\Contracts\Tenancy\SaasLeadServiceInterface;
use App\Enums\RoleEnum;
use App\Exports\SaasLeadsExport;
use App\Models\SaasLead;
use App\Models\SaasSeller;
use App\Http\Controllers\Controller;
use App\Http\Requests\Central\AddSaasLeadNoteRequest;
use App\Http\Requests\Central\ImportSaasLeadsRequest;
use App\Http\Requests\Central\QuickUpdateSaasLeadRequest;
use App\Http\Requests\Central\StoreSaasLeadRequest;
use App\Http\Requests\Central\UpdateSaasLeadRequest;
use App\Http\Resources\Central\SaasLeadResource;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SaasLeadController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected SaasLeadServiceInterface $leadService
    ) {
    }

    /**
     * Construye los filtros combinables del Centro de Leads desde la query string.
     *
     * @return array<string, mixed>
     */
    protected function resolveFilters(Request $request): array
    {
        $user = $request->user();
        $isSeller = (int) ($user?->role_id ?? 0) === RoleEnum::ASESOR_COMERCIAL->value;
        $sellerId = $isSeller
            ? (SaasSeller::query()->where('user_id', $user->id)->value('id') ?? -1)
            : $request->query('seller_id', 'all');

        return [
            'search' => $request->query('search', ''),
            'channel' => $request->query('channel', 'all'),
            'states' => (array) $request->query('states', []),
            'cities' => (array) $request->query('cities', []),
            'chains' => (array) $request->query('chains', []),
            'statuses' => (array) $request->query('statuses', []),
            'priority' => $request->query('priority', 'all'),
            'seller_id' => $sellerId,
        ];
    }

    /**
     * Ciudades y estados distintos (generados desde los datos) para los filtros dinámicos.
     */
    public function cities(Request $request): JsonResponse
    {
        $filters = $this->resolveFilters($request);
        $sellerId = isset($filters['seller_id']) && $filters['seller_id'] !== 'all' && $filters['seller_id'] !== ''
            ? (int) $filters['seller_id']
            : null;
        $states = (array) ($filters['states'] ?? []);

        return response()->json([
            'data' => $this->leadService->cities($sellerId, $states),
            'states' => $this->leadService->states($sellerId),
            'chains' => $this->leadService->chains($sellerId),
        ]);
    }

    /**
     * Agregar una nota de seguimiento al historial del lead.
     */
    public function addNote(AddSaasLeadNoteRequest $request, int $id): JsonResponse
    {
        $leadModel = SaasLead::query()->findOrFail($id);
        Gate::authorize('update', $leadModel);

        $lead = $this->leadService->addNote($id, (string) $request->validated('body'), (string) ($request->user()?->name ?? 'Usuario'));

        return response()->json([
            'message' => 'Nota registrada.',
            'data' => new SaasLeadResource($lead),
        ]);
    }

    /**
     * Listado paginado de potenciales clientes con métricas para el tablero.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $this->resolveFilters($request);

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
        $data = $request->validated();
        $user = $request->user();

        // Forzar el seller_id autenticado cuando un asesor comercial registra un prospecto
        if ((int) ($user?->role_id ?? 0) === RoleEnum::ASESOR_COMERCIAL->value) {
            $sellerId = SaasSeller::query()->where('user_id', $user->id)->value('id');
            $data['seller_id'] = $sellerId ? (int) $sellerId : null;
        }

        $lead = $this->leadService->create($data);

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
        $leadModel = SaasLead::query()->findOrFail($id);
        Gate::authorize('update', $leadModel);

        $data = $request->validated();
        if ((int) ($request->user()?->role_id ?? 0) === RoleEnum::ASESOR_COMERCIAL->value) {
            unset($data['seller_id']);
        }

        $lead = $this->leadService->update($id, $data);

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
        $leadModel = SaasLead::query()->findOrFail($id);
        Gate::authorize('update', $leadModel);

        $data = $request->validated();
        if ((int) ($request->user()?->role_id ?? 0) === RoleEnum::ASESOR_COMERCIAL->value) {
            unset($data['seller_id']);
        }

        $lead = $this->leadService->quickUpdate($id, $data);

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
     * Asigna automáticamente el estado de Venezuela a leads existentes según su ciudad.
     */
    public function syncStates(): JsonResponse
    {
        $summary = $this->leadService->syncStatesFromCities();

        return response()->json([
            'message' => sprintf(
                'Estados actualizados: %d asignados, %d sin coincidencia (de %d sin estado).',
                $summary['updated'],
                $summary['skipped'],
                $summary['total']
            ),
            'data' => $summary,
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
            (string) ($validated['default_status'] ?? 'sin_contactar'),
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
        $filters = $this->resolveFilters($request);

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
