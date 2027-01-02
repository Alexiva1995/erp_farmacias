<?php

declare(strict_types=1);

namespace App\Enums;

enum SaasVisitRouteStopStatusEnum: string
{
    case PENDING = 'pending';
    case VISITED = 'visited';
    case SKIPPED = 'skipped';

    /**
     * Obtiene la etiqueta legible en español para el estado de la parada.
     */
    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pendiente',
            self::VISITED => 'Visitada',
            self::SKIPPED => 'Omitida',
        };
    }

    /**
     * Obtiene el color semántico de Vuetify acorde a la regla 90-8-2.
     */
    public function color(): string
    {
        return match ($this) {
            self::PENDING => 'default',
            self::VISITED => 'success',
            self::SKIPPED => 'warning',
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
