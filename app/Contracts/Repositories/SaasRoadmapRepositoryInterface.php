<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\SaasRoadmap;
use App\Models\SaasRoadmapPhase;
use App\Models\SaasRoadmapTask;
use Illuminate\Support\Collection;

interface SaasRoadmapRepositoryInterface
{
    /**
     * Listar hojas de ruta accesibles para un usuario (o todas si es administrador).
     */
    public function listAccessible(?int $userId, bool $isAdmin, ?int $filterUserId = null): Collection;

    /**
     * Obtener una hoja de ruta completa con fases, tareas y usuarios asignados.
     */
    public function findFullById(int $id): ?SaasRoadmap;

    /**
     * Buscar una fase por ID con su hoja de ruta.
     */
    public function findPhaseById(int $phaseId): ?SaasRoadmapPhase;

    /**
     * Buscar una tarea por ID con su fase y hoja de ruta.
     */
    public function findTaskById(int $taskId): ?SaasRoadmapTask;

    /**
     * Crear una hoja de ruta.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): SaasRoadmap;

    /**
     * Actualizar una hoja de ruta.
     *
     * @param array<string, mixed> $data
     */
    public function update(SaasRoadmap $roadmap, array $data): SaasRoadmap;

    /**
     * Eliminar lógicamente una hoja de ruta.
     */
    public function delete(SaasRoadmap $roadmap): bool;

    /**
     * Crear una fase dentro de una hoja de ruta.
     *
     * @param array<string, mixed> $data
     */
    public function createPhase(array $data): SaasRoadmapPhase;

    /**
     * Actualizar una fase.
     *
     * @param array<string, mixed> $data
     */
    public function updatePhase(SaasRoadmapPhase $phase, array $data): SaasRoadmapPhase;

    /**
     * Eliminar una fase.
     */
    public function deletePhase(SaasRoadmapPhase $phase): bool;

    /**
     * Crear una tarea dentro de una fase.
     *
     * @param array<string, mixed> $data
     */
    public function createTask(array $data): SaasRoadmapTask;

    /**
     * Actualizar una tarea.
     *
     * @param array<string, mixed> $data
     */
    public function updateTask(SaasRoadmapTask $task, array $data): SaasRoadmapTask;

    /**
     * Eliminar una tarea.
     */
    public function deleteTask(SaasRoadmapTask $task): bool;

    /**
     * Obtener métricas de leads cruzadas con el rango de fechas de la hoja de ruta.
     *
     * @return array<string, int>
     */
    public function getLeadMetricsForRoadmap(?string $startDate, ?string $endDate, ?int $sellerId = null): array;

    /**
     * Listar usuarios elegibles (administradores y asesores comerciales) para asignación.
     */
    public function getAssignableUsers(): Collection;
}
