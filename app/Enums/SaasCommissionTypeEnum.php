<?php

declare(strict_types=1);

namespace App\Enums;

enum SaasCommissionTypeEnum: string
{
    case PERCENTAGE = 'percentage';
    case FIXED = 'fixed';

    /**
     * Obtener etiqueta legible en español.
     */
    public function label(): string
    {
        return match ($this) {
            self::PERCENTAGE => 'Porcentaje (%)',
            self::FIXED => 'Monto Fijo (USD)',
        };
    }

    /**
     * Listado de todos los valores del enum.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
