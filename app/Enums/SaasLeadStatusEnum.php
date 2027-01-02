<?php

declare(strict_types=1);

namespace App\Enums;

enum SaasLeadStatusEnum: string
{
    case SIN_CONTACTAR = 'sin_contactar';
    case VISITADO = 'visitado';
    case CONTACTADO = 'contactado';
    case EN_SEGUIMIENTO = 'en_seguimiento';
    case DEMO_AGENDADA = 'demo_agendada';
    case CLIENTE = 'cliente';
    case DESCARTADO = 'descartado';

    /**
     * Obtener etiqueta legible en español para el estado comercial.
     */
    public function label(): string
    {
        return match ($this) {
            self::SIN_CONTACTAR => 'Sin contactar',
            self::VISITADO => 'Visitado',
            self::CONTACTADO => 'Contactado',
            self::EN_SEGUIMIENTO => 'En seguimiento',
            self::DEMO_AGENDADA => 'Demo agendada',
            self::CLIENTE => 'Cliente',
            self::DESCARTADO => 'Descartado',
        };
    }

    /**
     * Obtener color semántico de Vuetify para chips de estado.
     */
    public function color(): string
    {
        return match ($this) {
            self::SIN_CONTACTAR => 'default',
            self::VISITADO => 'primary',
            self::CONTACTADO => 'secondary',
            self::EN_SEGUIMIENTO => 'warning',
            self::DEMO_AGENDADA => 'info',
            self::CLIENTE => 'success',
            self::DESCARTADO => 'error',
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
