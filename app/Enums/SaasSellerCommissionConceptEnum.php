<?php

declare(strict_types=1);

namespace App\Enums;

enum SaasSellerCommissionConceptEnum: string
{
    case FIRST_MONTH_CLOSING = 'first_month_closing';
    case RECURRING = 'recurring';
    case MILESTONE_BONUS = 'milestone_bonus';
    case PER_DIEM = 'per_diem';

    /**
     * Obtener etiqueta legible en español.
     */
    public function label(): string
    {
        return match ($this) {
            self::FIRST_MONTH_CLOSING => 'Comisión Cierre',
            self::RECURRING => 'Comisión Mensualidad',
            self::MILESTONE_BONUS => 'Bono por hito',
            self::PER_DIEM => 'Viático de ruta',
        };
    }

    /**
     * Obtener color semántico de Vuetify.
     */
    public function color(): string
    {
        return match ($this) {
            self::FIRST_MONTH_CLOSING => 'primary',
            self::RECURRING => 'success',
            self::MILESTONE_BONUS => 'info',
            self::PER_DIEM => 'secondary',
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
