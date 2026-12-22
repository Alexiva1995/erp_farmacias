<?php

declare(strict_types=1);

namespace App\Enums;

enum QuotationStatus: string
{
    case DRAFT = 'draft';
    case OPEN = 'open';
    case IN_CHECKOUT = 'in_checkout';
    case COMPLETED = 'completed';
    case CANCELLED = 'cancelled';
    case EXPIRED = 'expired';

    /**
     * Etiqueta legible del estado para mostrar en la interfaz.
     */
    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Borrador',
            self::OPEN => 'Abierta',
            self::IN_CHECKOUT => 'En caja',
            self::COMPLETED => 'Cobrada',
            self::CANCELLED => 'Anulada',
            self::EXPIRED => 'Vencida',
        };
    }

    /**
     * Color semántico de Vuetify asociado al estado.
     */
    public function color(): string
    {
        return match ($this) {
            self::DRAFT => 'secondary',
            self::OPEN => 'warning',
            self::IN_CHECKOUT => 'info',
            self::COMPLETED => 'success',
            self::CANCELLED => 'error',
            self::EXPIRED => 'secondary',
        };
    }
}
