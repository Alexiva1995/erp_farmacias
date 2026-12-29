<?php

declare(strict_types=1);

namespace App\Enums;

enum SaasLeadPriorityEnum: string
{
    case ALTA = 'alta';
    case MEDIA = 'media';
    case BAJA = 'baja';

    /**
     * Obtener etiqueta legible en español para la prioridad.
     */
    public function label(): string
    {
        return match ($this) {
            self::ALTA => 'Alta',
            self::MEDIA => 'Media',
            self::BAJA => 'Baja',
        };
    }

    /**
     * Obtener color semántico de Vuetify para chips de prioridad.
     */
    public function color(): string
    {
        return match ($this) {
            self::ALTA => 'error',
            self::MEDIA => 'warning',
            self::BAJA => 'secondary',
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
