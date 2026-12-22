<?php

declare(strict_types=1);

namespace App\Enums;

enum StandardizationLabActionEnum: string
{
    case Keep = 'keep';
    case AssignExisting = 'assign_existing';
    case CreateNew = 'create_new';
    case ConflictReview = 'conflict_review';
    case None = 'none';

    /**
     * Etiqueta legible en español.
     */
    public function label(): string
    {
        return match ($this) {
            self::Keep => 'Conservar laboratorio actual',
            self::AssignExisting => 'Asignar laboratorio existente',
            self::CreateNew => 'Crear laboratorio nuevo',
            self::ConflictReview => 'Conflicto de laboratorio (revisar)',
            self::None => 'Sin laboratorio detectado',
        };
    }
}
