<?php

declare(strict_types=1);

namespace App\Enums;

use Carbon\Carbon;

enum SaasBillingCycleEnum: string
{
    case MONTHLY = 'monthly';
    case QUARTERLY = 'quarterly';
    case ANNUAL = 'annual';
    case LIFETIME = 'lifetime';

    /**
     * Obtener etiqueta legible en español.
     */
    public function label(): string
    {
        return match ($this) {
            self::MONTHLY => 'Mensual',
            self::QUARTERLY => 'Trimestral',
            self::ANNUAL => 'Anual',
            self::LIFETIME => 'Vitalicia (Pago Único)',
        };
    }

    /**
     * Meses equivalentes para cálculo de renovación y MRR.
     */
    public function monthsCount(): int
    {
        return match ($this) {
            self::MONTHLY => 1,
            self::QUARTERLY => 3,
            self::ANNUAL => 12,
            self::LIFETIME => 120,
        };
    }

    /**
     * Indica si el ciclo requiere renovación periódica (las licencias vitalicias no vencen por fecha).
     */
    public function isRecurring(): bool
    {
        return $this !== self::LIFETIME;
    }

    /**
     * Calcula la nueva fecha de fin de periodo sumando los meses del ciclo.
     */
    public function addPeriod(Carbon $date): Carbon
    {
        return (clone $date)->addMonthsNoOverflow($this->monthsCount());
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
