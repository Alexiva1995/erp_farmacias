<?php

declare(strict_types=1);

namespace App\Enums;

enum TpvSalesFlow: string
{
    case CLASSIC = 'classic';
    case PRE_QUOTATION = 'pre_quotation';
    case HYBRID = 'hybrid';

    /**
     * Etiqueta legible del flujo de ventas del TPV.
     */
    public function label(): string
    {
        return match ($this) {
            self::CLASSIC => 'Clásico (Directo en caja)',
            self::PRE_QUOTATION => 'Precotización → Caja',
            self::HYBRID => 'Híbrido (Ambos modos)',
        };
    }

    /**
     * Descripción breve del comportamiento operativo.
     */
    public function description(): string
    {
        return match ($this) {
            self::CLASSIC => 'Búsqueda, armado del pedido y cobro directo en el TPV.',
            self::PRE_QUOTATION => 'Se crean precotizaciones abiertas primero y luego se finalizan en caja.',
            self::HYBRID => 'Permite cobrar precotizaciones del día y también iniciar ventas directas en caja.',
        };
    }
}
