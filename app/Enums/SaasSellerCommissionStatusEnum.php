<?php

declare(strict_types=1);

namespace App\Enums;

enum SaasSellerCommissionStatusEnum: string
{
    case PENDING = 'pending';
    case CLOSED_FOR_PAYOUT = 'closed_for_payout';
    case PAID = 'paid';
    case VOIDED = 'voided';

    /**
     * Obtener etiqueta legible en español.
     */
    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pendiente',
            self::CLOSED_FOR_PAYOUT => 'Corte día 5',
            self::PAID => 'Pagada',
            self::VOIDED => 'Anulada',
        };
    }

    /**
     * Obtener color semántico de Vuetify.
     */
    public function color(): string
    {
        return match ($this) {
            self::PENDING => 'warning',
            self::CLOSED_FOR_PAYOUT => 'info',
            self::PAID => 'success',
            self::VOIDED => 'secondary',
        };
    }

    /**
     * Indica si la comisión está abierta por liquidar.
     */
    public function isUnpaid(): bool
    {
        return in_array($this, [self::PENDING, self::CLOSED_FOR_PAYOUT], true);
    }

    /**
     * Valores considerados pendientes de liquidación.
     *
     * @return array<int, string>
     */
    public static function unpaidValues(): array
    {
        return [
            self::PENDING->value,
            self::CLOSED_FOR_PAYOUT->value,
        ];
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
