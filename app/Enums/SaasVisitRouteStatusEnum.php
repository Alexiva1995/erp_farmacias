<?php

declare(strict_types=1);

namespace App\Enums;

enum SaasVisitRouteStatusEnum: string
{
    case DRAFT = 'draft';
    case SCHEDULED = 'scheduled';
    case IN_PROGRESS = 'in_progress';
    case COMPLETED = 'completed';

    /**
     * Obtiene la etiqueta legible en español para el estado de la ruta.
     */
    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Borrador',
            self::SCHEDULED => 'Programada',
            self::IN_PROGRESS => 'En curso',
            self::COMPLETED => 'Completada',
        };
    }

    /**
     * Obtiene el color semántico de Vuetify acorde a la regla 90-8-2.
     */
    public function color(): string
    {
        return match ($this) {
            self::DRAFT => 'default',
            self::SCHEDULED => 'default',
            self::IN_PROGRESS => 'warning',
            self::COMPLETED => 'success',
        };
    }

    /**
     * Listado de todos los valores permitidos.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
