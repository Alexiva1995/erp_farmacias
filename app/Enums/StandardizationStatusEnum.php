<?php

declare(strict_types=1);

namespace App\Enums;

enum StandardizationStatusEnum: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case NeedsReview = 'needs_review';
    case Applied = 'applied';
    case Rejected = 'rejected';

    /**
     * Etiqueta legible en español.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pendiente',
            self::Approved => 'Aprobado',
            self::NeedsReview => 'Requiere revisión',
            self::Applied => 'Aplicado',
            self::Rejected => 'Rechazado',
        };
    }
}
