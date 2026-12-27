<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\MergeLaboratoriesRequest;
use App\Http\Requests\Master\AnalyzeLongMasterLaboratoriesRequest;
use App\Http\Requests\Master\AnalyzeMasterLaboratoriesRequest;
use App\Http\Requests\Master\BulkDeleteMasterLaboratoriesRequest;
use App\Http\Requests\Master\PurgeEmptyMasterLaboratoriesRequest;
use App\Http\Requests\Master\RejectMasterLaboratoryDuplicateRequest;
use App\Http\Requests\Master\StoreMasterLaboratoryGroupRequest;
use App\Http\Requests\Master\StoreMasterLaboratoryRequest;
use App\Http\Resources\MasterLaboratoryDetailResource;
use App\Http\Resources\MasterLaboratoryResource;
use App\Services\Catalog\MasterLaboratoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

class MasterLaboratoryController extends Controller
{
    public function __construct(
        private readonly MasterLaboratoryService $masterLaboratoryService
    ) {}

    /**
     * Lista paginada de laboratorios maestros con resumen de farmacias y proveedores.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $paginator = $this->masterLaboratoryService->listLaboratories([
                'search' => $request->query('search'),
                'group_id' => $request->query('group_id'),
                'only_empty' => $request->boolean('only_empty'),
                'has_suppliers' => $request->boolean('has_suppliers'),
                'sortBy' => $request->query('sortBy', 'products_count'),
                'orderBy' => $request->query('orderBy', 'desc'),
                'itemsPerPage' => $request->query('itemsPerPage', 15),
            ]);

            return response()->json([
                'data' => MasterLaboratoryResource::collection($paginator->items()),
                'total' => $paginator->total(),
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Listado ligero para selects y diálogo de fusión.
     */
    public function all(): JsonResponse
    {
        try {
            return response()->json([
                'data' => $this->masterLaboratoryService->listAllForSelect(),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Detalle de un laboratorio con desglose por farmacias, proveedores enlazados y productos.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $detail = $this->masterLaboratoryService->getLaboratoryDetail(
                $id,
                (int) $request->query('products_page', 1),
                (int) $request->query('products_per_page', 15),
                (string) $request->query('products_search', '')
            );

            return response()->json([
                'data' => new MasterLaboratoryDetailResource($detail),
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Lista grupos corporativos en el Catálogo Maestro.
     */
    public function groups(): JsonResponse
    {
        try {
            return response()->json($this->masterLaboratoryService->listGroups());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Crea o actualiza un laboratorio maestro y propaga a los tenants.
     */
    public function store(StoreMasterLaboratoryRequest $request): JsonResponse
    {
        try {
            $lab = $this->masterLaboratoryService->saveLaboratory($request->validated());

            return response()->json([
                'message' => 'Laboratorio guardado en el Catálogo Maestro y sincronizado.',
                'laboratory' => $lab,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Crea o actualiza un grupo corporativo en el Catálogo Maestro.
     */
    public function storeGroup(StoreMasterLaboratoryGroupRequest $request): JsonResponse
    {
        try {
            $group = $this->masterLaboratoryService->saveGroup($request->validated());

            return response()->json([
                'message' => 'Grupo corporativo guardado y sincronizado.',
                'group' => $group,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Elimina un laboratorio maestro desvinculando productos y relaciones.
     */
    public function destroy(int $id): JsonResponse
    {
        try {
            $this->masterLaboratoryService->deleteLaboratory($id);

            return response()->json([
                'message' => 'Laboratorio eliminado del Catálogo Maestro y productos desvinculados.',
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Elimina un grupo corporativo del Catálogo Maestro.
     */
    public function destroyGroup(int $id): JsonResponse
    {
        try {
            $this->masterLaboratoryService->deleteGroup($id);

            return response()->json([
                'message' => 'Grupo eliminado correctamente del Catálogo Maestro.',
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Analiza laboratorios duplicados, parecidos (fuzzy), sugerencias IA opcionales y vacíos.
     */
    public function analyzeDuplicates(AnalyzeMasterLaboratoriesRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $analysis = $this->masterLaboratoryService->analyzeDuplicates(
                (bool) ($validated['include_ai'] ?? false),
                (bool) ($validated['protect_generales'] ?? true)
            );

            return response()->json([
                'data' => $analysis,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Descarta un par o grupo de laboratorios como no coincidente para no volver a mostrarlo.
     */
    public function rejectDuplicate(RejectMasterLaboratoryDuplicateRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $result = $this->masterLaboratoryService->rejectDuplicatePairs(
                (int) $validated['laboratory_a_id'],
                array_map('intval', $validated['laboratory_b_ids']),
                (string) ($validated['source'] ?? 'fuzzy'),
                $request->user()?->id ? (int) $request->user()->id : null,
                isset($validated['reason']) ? (string) $validated['reason'] : null
            );

            return response()->json([
                'message' => 'Coincidencia rechazada. No volverá a mostrarse en futuros análisis.',
                'data' => $result,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Fusiona uno o varios laboratorios duplicados en Master, base central y todos los tenants.
     */
    public function merge(MergeLaboratoriesRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $result = $this->masterLaboratoryService->mergeLaboratories(
                (int) $validated['target_laboratory_id'],
                $validated['source_laboratory_ids']
            );

            return response()->json([
                'message' => sprintf(
                    'Fusión completada en %d base(s) de datos (%d producto(s) reasignado(s) a %s).',
                    $result['databases_updated'],
                    $result['products_reassigned'],
                    $result['target_laboratory_name']
                ),
                'data' => $result,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Elimina de forma segura laboratorios sin productos en el Catálogo Maestro.
     */
    public function purgeEmpty(PurgeEmptyMasterLaboratoriesRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $result = $this->masterLaboratoryService->purgeEmptyLaboratories(
                (bool) ($validated['protect_generales'] ?? true)
            );

            return response()->json([
                'message' => sprintf('Se eliminaron %d laboratorio(s) sin productos en el Catálogo Maestro.', $result['deleted']),
                'data' => $result,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Analiza laboratorios con nombres largos o con apariencia de nombre de producto.
     */
    public function analyzeLong(AnalyzeLongMasterLaboratoriesRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $result = $this->masterLaboratoryService->analyzeLongLaboratories(
                (int) ($validated['min_length'] ?? 30),
                (int) ($validated['min_words'] ?? 1)
            );

            return response()->json([
                'data' => $result,
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /**
     * Elimina múltiples laboratorios desvinculando sus productos en Master, central y tenants.
     */
    public function bulkDelete(BulkDeleteMasterLaboratoriesRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $result = $this->masterLaboratoryService->bulkDeleteLaboratories(
                $validated['laboratory_ids'],
                (bool) ($validated['protect_generales'] ?? true)
            );

            return response()->json([
                'message' => sprintf(
                    'Se eliminaron %d laboratorio(s) y %d producto(s) quedaron sin laboratorio en %d base(s) de datos.',
                    $result['deleted_laboratories'],
                    $result['products_unlinked'],
                    $result['databases_updated']
                ),
                'data' => $result,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }
}
