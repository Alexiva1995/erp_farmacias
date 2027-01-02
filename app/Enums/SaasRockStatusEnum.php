<?php

declare(strict_types=1);

namespace App\Enums;

enum SaasRockStatusEnum: string
{
    case ON_TRACK = 'on_track';
    case OFF_TRACK = 'off_track';
    case DONE = 'done';

    /**
     * Etiqueta legible en español para la roca trimestral.
     */
    public function label(): string
    {
        return match ($this) {
            self::ON_TRACK => 'En camino',
            self::OFF_TRACK => 'En riesgo',
            self::DONE => 'Completada',
        };
    }

    /**
     * Color semántico de Vuetify para chips de estado.
     */
    public function color(): string
    {
        return match ($this) {
            self::ON_TRACK => 'primary',
            self::OFF_TRACK => 'error',
            self::DONE => 'success',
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
