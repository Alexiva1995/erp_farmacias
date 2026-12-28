<?php

declare(strict_types=1);

namespace App\Enums;

enum SaasLeadChannelEnum: string
{
    case REFERRED = 'referred';
    case WHATSAPP = 'whatsapp';
    case ADS = 'ads';
    case VISIT = 'visit';

    /**
     * Obtener etiqueta legible en español para el canal de captación.
     */
    public function label(): string
    {
        return match ($this) {
            self::REFERRED => 'Referido',
            self::WHATSAPP => 'WhatsApp',
            self::ADS => 'Ads',
            self::VISIT => 'Visita',
        };
    }

    /**
     * Obtener color semántico de Vuetify para chips e indicadores.
     */
    public function color(): string
    {
        return match ($this) {
            self::REFERRED => 'info',
            self::WHATSAPP => 'success',
            self::ADS => 'warning',
            self::VISIT => 'primary',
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
