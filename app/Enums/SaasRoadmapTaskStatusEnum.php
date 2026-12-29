<?php

declare(strict_types=1);

namespace App\Enums;

enum SaasRoadmapTaskStatusEnum: string
{
    case PENDING = 'pending';
    case IN_PROGRESS = 'in_progress';
    case DONE = 'done';
    case SKIPPED = 'skipped';

    /**
     * Etiqueta legible en español para la interfaz.
     */
    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pendiente',
            self::IN_PROGRESS => 'En curso',
            self::DONE => 'Hecho',
            self::SKIPPED => 'Omitido',
        };
    }

    /**
     * Color semántico del tema Vuetify.
     */
    public function color(): string
    {
        return match ($this) {
            self::PENDING => 'secondary',
            self::IN_PROGRESS => 'info',
            self::DONE => 'success',
            self::SKIPPED => 'warning',
        };
    }

    /**
     * Listado de valores permitidos para validación.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
