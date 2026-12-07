<?php

declare(strict_types=1);

namespace App\Enums;

enum DronenaBranch: string
{
    case BARQUISIMETO = 'DN';
    case GUARENAS = 'DC';

    /**
     * Retorna la descripción legible de la sede.
     */
    public function label(): string
    {
        return match ($this) {
            self::BARQUISIMETO => 'Droguería Nena Barquisimeto (Principal)',
            self::GUARENAS => 'Droguería Nena Guarenas (Sucursal)',
        };
    }

    /**
     * Retorna todos los códigos válidos de sede.
     *
     * @return array<int, string>
     */
    public static function codes(): array
    {
        return array_map(static fn (self $branch): string => $branch->value, self::cases());
    }
}
