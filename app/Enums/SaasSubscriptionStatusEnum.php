<?php

declare(strict_types=1);

namespace App\Enums;

enum SaasSubscriptionStatusEnum: string
{
    case TRIAL = 'trial';
    case ACTIVE = 'active';
    case GRACE = 'grace';
    case PAST_DUE = 'past_due';
    case SUSPENDED = 'suspended';
    case CANCELLED = 'cancelled';

    /**
     * Obtener etiqueta legible en español.
     */
    public function label(): string
    {
        return match ($this) {
            self::TRIAL => 'Periodo de Prueba',
            self::ACTIVE => 'Activa',
            self::GRACE => 'Periodo de Gracia',
            self::PAST_DUE => 'Vencida (Pago Pendiente)',
            self::SUSPENDED => 'Suspendida por Falta de Pago',
            self::CANCELLED => 'Cancelada',
        };
    }

    /**
     * Obtener color semántico de Vuetify.
     */
    public function color(): string
    {
        return match ($this) {
            self::TRIAL => 'info',
            self::ACTIVE => 'success',
            self::GRACE => 'warning',
            self::PAST_DUE => 'deep-orange',
            self::SUSPENDED => 'error',
            self::CANCELLED => 'secondary',
        };
    }

    /**
     * Determina si la licencia permite operar en el sistema.
     */
    public function canOperate(): bool
    {
        return in_array($this, [self::TRIAL, self::ACTIVE, self::GRACE, self::PAST_DUE], true);
    }

    /**
     * Indica si la suscripción se encuentra en periodo de gracia.
     */
    public function isInGrace(): bool
    {
        return $this === self::GRACE;
    }

    /**
     * Indica si la suscripción se encuentra vencida (mora fuera de gracia).
     */
    public function isPastDue(): bool
    {
        return $this === self::PAST_DUE;
    }

    /**
     * Indica si la suscripción está suspendida por falta de pago.
     */
    public function isSuspended(): bool
    {
        return $this === self::SUSPENDED;
    }

    /**
     * Transiciones de ciclo de vida permitidas desde el estado actual.
     *
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::TRIAL => [self::ACTIVE, self::GRACE, self::PAST_DUE, self::SUSPENDED, self::CANCELLED],
            self::ACTIVE => [self::GRACE, self::PAST_DUE, self::SUSPENDED, self::CANCELLED],
            self::GRACE => [self::ACTIVE, self::PAST_DUE, self::SUSPENDED, self::CANCELLED],
            self::PAST_DUE => [self::ACTIVE, self::GRACE, self::SUSPENDED, self::CANCELLED],
            self::SUSPENDED => [self::ACTIVE, self::GRACE, self::CANCELLED],
            self::CANCELLED => [self::ACTIVE],
        };
    }

    /**
     * Verifica si una transición hacia el estado destino es válida.
     */
    public function canTransitionTo(self $target): bool
    {
        return $this === $target || in_array($target, $this->allowedTransitions(), true);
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
