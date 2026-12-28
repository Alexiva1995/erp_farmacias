<?php

declare(strict_types=1);

namespace App\Enums;

enum SaasLeadStatusEnum: string
{
    case CONTACTED = 'contacted';
    case DEMO = 'demo';
    case INSTALLED = 'installed';
    case PAYING = 'paying';

    /**
     * Obtener etiqueta legible en español para el estado comercial.
     */
    public function label(): string
    {
        return match ($this) {
            self::CONTACTED => 'Contactado',
            self::DEMO => 'Demo',
            self::INSTALLED => 'Instalado',
            self::PAYING => 'Pagando',
        };
    }

    /**
     * Obtener color semántico de Vuetify para chips de estado.
     */
    public function color(): string
    {
        return match ($this) {
            self::CONTACTED => 'secondary',
            self::DEMO => 'info',
            self::INSTALLED => 'warning',
            self::PAYING => 'success',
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
