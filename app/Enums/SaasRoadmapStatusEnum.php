<?php

declare(strict_types=1);

namespace App\Enums;

enum SaasRoadmapStatusEnum: string
{
    case ACTIVE = 'active';
    case COMPLETED = 'completed';
    case ARCHIVED = 'archived';

    /**
     * Etiqueta legible en español para la interfaz.
     */
    public function label(): string
    {
        return match ($this) {
            self::ACTIVE => 'Activa',
            self::COMPLETED => 'Completada',
            self::ARCHIVED => 'Archivada',
        };
    }

    /**
     * Color semántico del tema Vuetify.
     */
    public function color(): string
    {
        return match ($this) {
            self::ACTIVE => 'primary',
            self::COMPLETED => 'success',
            self::ARCHIVED => 'secondary',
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
