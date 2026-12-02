<?php

declare(strict_types=1);

namespace App\Enums;

enum ThirdPartyProvider: string
{
    case ZOOM = 'Zoom';
    case MRW = 'MRW';
    case TEALCA = 'Tealca';
    case OTHER = 'Otro';

    /**
     * Etiqueta legible para mostrar en UI.
     */
    public function label(): string
    {
        return match ($this) {
            self::ZOOM => 'Zoom (Guía)',
            self::MRW => 'MRW (Guía)',
            self::TEALCA => 'Tealca (Guía)',
            self::OTHER => 'Otro Tercero',
        };
    }
}
