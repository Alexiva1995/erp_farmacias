<?php

declare(strict_types=1);

namespace App\Contracts\Tenancy;

use App\Models\SaasRoadmap;
use App\Models\SaasRoadmapPhase;
use App\Models\SaasRoadmapTask;
use App\Models\User;
use Illuminate\Support\Collection;

interface SaasRoadmapServiceInterface
{
    /**
     * Listar hojas de ruta visibles para el usuario autenticado.
     */
    public function listForUser(User $user, ?int $filterUserId = null): Collection;

    /**
     * Obtener detalle completo de una hoja de ruta con resumen de avance y métricas de leads.
     *
     * @return array{roadmap: SaasRoadmap, summary: array<string, mixed>, lead_metrics: array<string, int>}
     */
    public function getDetail(int $roadmapId, User $user): array;

    /**
     * Crear una nueva hoja de ruta.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data, User $actor): SaasRoadmap;

    /**
     * Actualizar una hoja de ruta existente.
     *
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): SaasRoadmap;

    /**
     * Eliminar lógicamente una hoja de ruta.
     */
    public function delete(int $id): bool;

    /**
     * Sincronizar los usuarios que pueden ver/editar una hoja de ruta.
     *
     * @param array<int, array{user_id: int, can_edit_tasks?: bool}> $assignments
     */
    public function syncUsers(int $roadmapId, array $assignments, User $actor): SaasRoadmap;

    /**
     * Duplicar una hoja de ruta (con sus fases y tareas reiniciadas) para otro usuario.
     */
    public function duplicateForUser(int $roadmapId, int $targetUserId, ?string $newTitle, User $actor): SaasRoadmap;

    /**
     * Crear una fase en una hoja de ruta.
     *
     * @param array<string, mixed> $data
     */
    public function createPhase(int $roadmapId, array $data): SaasRoadmapPhase;

    /**
     * Actualizar una fase.
     *
     * @param array<string, mixed> $data
     */
    public function updatePhase(int $phaseId, array $data): SaasRoadmapPhase;

    /**
     * Eliminar una fase.
     */
    public function deletePhase(int $phaseId): bool;

    /**
     * Crear una tarea en una fase.
     *
     * @param array<string, mixed> $data
     */
    public function createTask(int $phaseId, array $data): SaasRoadmapTask;

    /**
     * Actualizar una tarea existente.
     *
     * @param array<string, mixed> $data
     */
    public function updateTask(int $taskId, array $data, User $actor): SaasRoadmapTask;

    /**
     * Alternar estado rápido de completado o mover tarea en Kanban.
     *
     * @param array<string, mixed> $data
     */
    public function moveTask(int $taskId, array $data, User $actor): SaasRoadmapTask;

    /**
     * Eliminar una tarea.
     */
    public function deleteTask(int $taskId): bool;

    /**
     * Listar usuarios elegibles para asignar hojas de ruta.
     */
    public function getAssignableUsers(): Collection;
}
