<?php

declare(strict_types=1);

namespace App\Enums;

enum BusinessVerticalEnum: string
{
    case PHARMACY = 'pharmacy';
    case RESTAURANT = 'restaurant';
    case MINIMARKET = 'minimarket';
    case SAAS_ADMIN = 'saas_admin';
    case SPORTS_RENTAL = 'sports_rental';

    /**
     * Obtener el nombre legible de la vertical.
     */
    public function label(): string
    {
        return match ($this) {
            self::PHARMACY => 'Farmacia & Salud Integral',
            self::RESTAURANT => 'Restaurante con Salón (Mesas & Comandas)',
            self::MINIMARKET => 'Bodegón, Minimarket & Retail',
            self::SAAS_ADMIN => 'Administrador de Suscripciones SaaS & Licencias',
            self::SPORTS_RENTAL => 'Alquiler Deportivo & Canchas',
        };
    }

    /**
     * Obtener la descripción operativa del preset.
     */
    public function description(): string
    {
        return match ($this) {
            self::PHARMACY => 'Control de medicamentos, lotes FEFO, fechas de vencimiento, psicotrópicos, laboratorios y récipes médicos.',
            self::RESTAURANT => 'Gestión de mesas, comanderas/KDS por estación, escandallos, recetas, modificadores y división de cuentas.',
            self::MINIMARKET => 'Venta minorista de alta rotación, lectores de código de barras, bultos y promociones por volumen.',
            self::SAAS_ADMIN => 'Consola comercial de software: venta de licencias, catálogo de planes, control de vencimientos/cortes, cobros recurrentes y métricas MRR/ARR.',
            self::SPORTS_RENTAL => 'Gestión de alquileres deportivos, reserva de canchas, control de equipamiento y venta de artículos.',
        };
    }

    /**
     * Listado de todos los valores válidos.
     *
     * @return array<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Intentar resolver desde string tolerando mayúsculas/minúsculas.
     */
    public static function tryFromValue(?string $value): ?self
    {
        if (empty($value)) {
            return null;
        }

        $normalized = strtolower(trim($value));
        return self::tryFrom($normalized);
    }
}
