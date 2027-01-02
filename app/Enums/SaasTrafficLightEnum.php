<?php

declare(strict_types=1);

namespace App\Enums;

enum SaasTrafficLightEnum: string
{
    case GREEN = 'green';
    case YELLOW = 'yellow';
    case RED = 'red';

    /**
     * Etiqueta legible en español del semáforo EOS.
     */
    public function label(): string
    {
        return match ($this) {
            self::GREEN => 'Verde',
            self::YELLOW => 'Amarillo',
            self::RED => 'Rojo',
        };
    }

    /**
     * Color semántico de Vuetify para el semáforo.
     */
    public function color(): string
    {
        return match ($this) {
            self::GREEN => 'success',
            self::YELLOW => 'warning',
            self::RED => 'error',
        };
    }
}
