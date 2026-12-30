<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Central;

use App\Contracts\Tenancy\SaasRoadmapServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Central\DuplicateSaasRoadmapRequest;
use App\Http\Requests\Central\MoveSaasRoadmapTaskRequest;
use App\Http\Requests\Central\StoreSaasRoadmapPhaseRequest;
use App\Http\Requests\Central\StoreSaasRoadmapRequest;
use App\Http\Requests\Central\StoreSaasRoadmapTaskRequest;
use App\Http\Requests\Central\SyncSaasRoadmapUsersRequest;
use App\Http\Requests\Central\UpdateSaasRoadmapPhaseRequest;
use App\Http\Requests\Central\UpdateSaasRoadmapRequest;
use App\Http\Requests\Central\UpdateSaasRoadmapTaskRequest;
use App\Http\Resources\Central\SaasRoadmapPhaseResource;
use App\Http\Resources\Central\SaasRoadmapResource;
use App\Http\Resources\Central\SaasRoadmapTaskResource;
use App\Models\SaasRoadmap;
use App\Models\SaasRoadmapPhase;
use App\Models\SaasRoadmapTask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class SaasRoadmapController extends Controller
{
    public function __construct(
        protected SaasRoadmapServiceInterface $roadmapService
    ) {
    }

    /**
     * Listar hojas de ruta visibles para el usuario autenticado.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $filterUserId = $request->query('user_id');
        $safeFilterUserId = $filterUserId !== null && $filterUserId !== '' ? (int) $filterUserId : null;

        $roadmaps = $this->roadmapService->listForUser($user, $safeFilterUserId);

        return response()->json([
            'data' => SaasRoadmapResource::collection($roadmaps),
        ]);
    }

    /**
     * Listar usuarios elegibles (administradores y asesores comerciales) para asignación.
     */
    public function assignableUsers(): JsonResponse
    {
        $users = $this->roadmapService->getAssignableUsers();

        return response()->json([
            'data' => $users->map(static fn ($user) => [
                'id' => (int) $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role_id' => (int) $user->role_id,
            ])->values(),
        ]);
    }

    /**
     * Obtener el detalle completo de una hoja de ruta con avance y embudo de leads.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $roadmapModel = SaasRoadmap::query()->findOrFail($id);
        Gate::authorize('view', $roadmapModel);

        $detail = $this->roadmapService->getDetail($id, $request->user());

        return response()->json([
            'data' => new SaasRoadmapResource($detail['roadmap']),
            'summary' => $detail['summary'],
            'lead_metrics' => $detail['lead_metrics'],
            'weekly_sync' => $detail['weekly_sync'] ?? null,
        ]);
    }

    /**
     * Crear una nueva hoja de ruta.
     */
    public function store(StoreSaasRoadmapRequest $request): JsonResponse
    {
        $roadmap = $this->roadmapService->create($request->validated(), $request->user());

        return response()->json([
            'message' => 'Hoja de ruta creada exitosamente.',
            'data' => new SaasRoadmapResource($roadmap),
        ], 201);
    }

    /**
     * Actualizar una hoja de ruta existente.
     */
    public function update(UpdateSaasRoadmapRequest $request, int $id): JsonResponse
    {
        $roadmap = $this->roadmapService->update($id, $request->validated());

        return response()->json([
            'message' => 'Hoja de ruta actualizada.',
            'data' => new SaasRoadmapResource($roadmap),
        ]);
    }

    /**
     * Eliminar lógicamente una hoja de ruta.
     */
    public function destroy(int $id): JsonResponse
    {
        $this->roadmapService->delete($id);

        return response()->json([
            'message' => 'Hoja de ruta eliminada.',
        ]);
    }

    /**
     * Definir qué usuarios pueden visualizar y editar una hoja de ruta.
     */
    public function syncUsers(SyncSaasRoadmapUsersRequest $request, int $id): JsonResponse
    {
        $roadmap = $this->roadmapService->syncUsers(
            $id,
            $request->validated()['assignments'],
            $request->user()
        );

        return response()->json([
            'message' => 'Usuarios asignados correctamente.',
            'data' => new SaasRoadmapResource($roadmap),
        ]);
    }

    /**
     * Duplicar una hoja de ruta existente para otro usuario.
     */
    public function duplicate(DuplicateSaasRoadmapRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();
        $clone = $this->roadmapService->duplicateForUser(
            $id,
            (int) $validated['target_user_id'],
            $validated['title'] ?? null,
            $request->user()
        );

        return response()->json([
            'message' => 'Hoja de ruta duplicada para el usuario seleccionado.',
            'data' => new SaasRoadmapResource($clone),
        ], 201);
    }

    /**
     * Crear una fase dentro de una hoja de ruta.
     */
    public function storePhase(StoreSaasRoadmapPhaseRequest $request, int $roadmapId): JsonResponse
    {
        $phase = $this->roadmapService->createPhase($roadmapId, $request->validated());

        return response()->json([
            'message' => 'Fase creada.',
            'data' => new SaasRoadmapPhaseResource($phase),
        ], 201);
    }

    /**
     * Actualizar una fase existente.
     */
    public function updatePhase(UpdateSaasRoadmapPhaseRequest $request, int $phaseId): JsonResponse
    {
        $phase = $this->roadmapService->updatePhase($phaseId, $request->validated());

        return response()->json([
            'message' => 'Fase actualizada.',
            'data' => new SaasRoadmapPhaseResource($phase),
        ]);
    }

    /**
     * Eliminar una fase.
     */
    public function destroyPhase(int $phaseId): JsonResponse
    {
        $this->roadmapService->deletePhase($phaseId);

        return response()->json([
            'message' => 'Fase eliminada.',
        ]);
    }

    /**
     * Crear una tarea dentro de una fase.
     */
    public function storeTask(StoreSaasRoadmapTaskRequest $request, int $phaseId): JsonResponse
    {
        $task = $this->roadmapService->createTask($phaseId, $request->validated());

        return response()->json([
            'message' => 'Tarea agregada.',
            'data' => new SaasRoadmapTaskResource($task),
        ], 201);
    }

    /**
     * Actualizar una tarea (incluyendo notas y estado de seguimiento).
     */
    public function updateTask(UpdateSaasRoadmapTaskRequest $request, int $taskId): JsonResponse
    {
        $taskModel = SaasRoadmapTask::query()->with('phase.roadmap')->findOrFail($taskId);
        Gate::authorize('updateTask', $taskModel->phase->roadmap);

        $task = $this->roadmapService->updateTask($taskId, $request->validated(), $request->user());

        return response()->json([
            'message' => 'Tarea actualizada.',
            'data' => new SaasRoadmapTaskResource($task),
        ]);
    }

    /**
     * Cambiar estado rápido de una tarea (checklist o drag-and-drop Kanban).
     */
    public function moveTask(MoveSaasRoadmapTaskRequest $request, int $taskId): JsonResponse
    {
        $taskModel = SaasRoadmapTask::query()->with('phase.roadmap')->findOrFail($taskId);
        Gate::authorize('updateTask', $taskModel->phase->roadmap);

        $task = $this->roadmapService->moveTask($taskId, $request->validated(), $request->user());

        return response()->json([
            'message' => 'Estado actualizado.',
            'data' => new SaasRoadmapTaskResource($task),
        ]);
    }

    /**
     * Eliminar una tarea.
     */
    public function destroyTask(int $taskId): JsonResponse
    {
        $this->roadmapService->deleteTask($taskId);

        return response()->json([
            'message' => 'Tarea eliminada.',
        ]);
    }
}
