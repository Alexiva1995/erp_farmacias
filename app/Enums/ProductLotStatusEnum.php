<?php

declare(strict_types=1);

namespace App\Enums;

enum ProductLotStatusEnum: string
{
    case AVAILABLE = 'available';
    case QUARANTINE = 'quarantine';
    case RECALLED = 'recalled';
    case EXPIRED = 'expired';

    /**
     * Retorna la etiqueta legible en español para el estado del lote.
     */
    public function label(): string
    {
        return match ($this) {
            self::AVAILABLE => 'Disponible',
            self::QUARANTINE => 'Cuarentena',
            self::RECALLED => 'Retirado',
            self::EXPIRED => 'Vencido',
        };
    }

    /**
     * Indica si el lote puede venderse en el flujo normal de POS/ventas.
     */
    public function isSellable(): bool
    {
        return $this === self::AVAILABLE;
    }

    /**
     * Retorna todos los valores válidos del enum.
     *
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
