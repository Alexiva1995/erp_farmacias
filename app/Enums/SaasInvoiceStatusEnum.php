<?php

declare(strict_types=1);

namespace App\Enums;

enum SaasInvoiceStatusEnum: string
{
    case PENDING = 'pending';
    case PARTIAL = 'partial';
    case PAID = 'paid';
    case OVERDUE = 'overdue';
    case VOIDED = 'voided';

    /**
     * Obtener etiqueta legible en español.
     */
    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pendiente',
            self::PARTIAL => 'Abono Parcial',
            self::PAID => 'Pagada',
            self::OVERDUE => 'Vencida',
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
            self::PARTIAL => 'info',
            self::PAID => 'success',
            self::OVERDUE => 'error',
            self::VOIDED => 'secondary',
        };
    }

    /**
     * Indica si la factura mantiene saldo abierto por cobrar.
     */
    public function isOpen(): bool
    {
        return in_array($this, [self::PENDING, self::PARTIAL, self::OVERDUE], true);
    }

    /**
     * Indica si la factura permite registrar nuevos abonos o pagos.
     */
    public function canReceivePayment(): bool
    {
        return $this->isOpen();
    }

    /**
     * Indica si la factura ya fue cancelada totalmente.
     */
    public function isSettled(): bool
    {
        return $this === self::PAID;
    }

    /**
     * Indica si la factura fue anulada.
     */
    public function isVoided(): bool
    {
        return $this === self::VOIDED;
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
