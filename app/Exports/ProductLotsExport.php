<?php

declare(strict_types=1);

namespace App\Exports;

use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ProductLotsExport implements FromQuery, WithHeadings, WithMapping, WithStyles, ShouldAutoSize
{
    public function __construct(
        protected Builder $query,
        protected bool $canViewCost = false,
        protected string $labLabel = 'Laboratorio',
        protected bool $showVariant = false,
        protected bool $showLocation = true,
        protected bool $showExpiration = true,
        protected bool $isRestaurant = false
    ) {
    }

    public function query(): Builder
    {
        return $this->query;
    }

    public function headings(): array
    {
        $headings = [
            'ID Producto',
            'Producto',
            $this->labLabel,
        ];

        if ($this->showVariant) {
            $headings[] = 'Variante';
        }

        $headings[] = 'No. Lote';

        if ($this->showLocation) {
            $headings[] = 'Ubicación';
        }

        if ($this->showExpiration) {
            $headings[] = 'F. Vencimiento';
        }

        $headings[] = 'Estado';
        $headings[] = 'Motivo';
        $headings[] = 'Proveedor';
        $headings[] = 'Stock Lote';

        if ($this->canViewCost) {
            $headings[] = 'Costo Unitario';
            $headings[] = 'Valor Total';
        }

        return $headings;
    }

    public function map($lot): array
    {
        $row = [
            $lot->product?->id ?? $lot->product_id ?? '—',
            $lot->product?->name ?? '—',
            $lot->product?->laboratory?->name ?? '—',
        ];

        if ($this->showVariant) {
            $row[] = $this->resolveVariantLabel($lot);
        }

        $row[] = $lot->lot_number ?: '—';

        if ($this->showLocation) {
            $row[] = $lot->location ?: 'Sin ubicación';
        }

        if ($this->showExpiration) {
            $row[] = $lot->expiration_date?->format('Y-m-d') ?? 'Sin vencimiento';
        }

        $row[] = $this->resolveStatusLabel($lot);
        $row[] = $lot->status_reason ?: '—';
        $row[] = $lot->supplier?->name ?? '—';
        $row[] = $this->formatNumericQuantity($lot->quantity);

        if ($this->canViewCost) {
            $unitCost = $lot->unit_cost !== null ? round((float) $lot->unit_cost, 2) : 0.0;
            $totalValue = round(((float) ($lot->quantity ?? 0)) * $unitCost, 2);
            $row[] = $unitCost;
            $row[] = $totalValue;
        }

        return $row;
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }

    /**
     * Resuelve el texto legible de la variante cuando aplica.
     */
    private function resolveVariantLabel($lot): string
    {
        $variant = $lot->variant ?? null;
        if (!$variant) {
            return '—';
        }

        $type = trim((string) ($variant->attribute_type ?? ''));
        $value = trim((string) ($variant->attribute_value ?? ''));

        if ($type !== '' && $value !== '') {
            return "{$type}: {$value}";
        }

        if ($value !== '') {
            return $value;
        }

        return $variant->sku ?: ('Variante #' . $variant->id);
    }

    /**
     * Resuelve la etiqueta de estado considerando fechas superadas en lotes disponibles.
     */
    private function resolveStatusLabel($lot): string
    {
        $status = $lot->status ?: 'available';
        $isPastDue = $status === 'available'
            && $lot->expiration_date
            && $lot->expiration_date->copy()->startOfDay()->lt(now()->startOfDay());

        return match (true) {
            $isPastDue => 'Vencido (Fecha superada)',
            $status === 'quarantine' => 'Cuarentena',
            $status === 'recalled' => 'Retirado',
            $status === 'expired' => 'Vencido',
            default => 'Disponible',
        };
    }

    /**
     * Formatea la cantidad respetando hasta 3 decimales en restaurante sin truncar.
     */
    private function formatNumericQuantity($quantity): float|int
    {
        $num = (float) ($quantity ?? 0);
        $precision = $this->isRestaurant ? 3 : 2;
        $rounded = round($num, $precision);

        return fmod($rounded, 1.0) === 0.0 ? (int) $rounded : $rounded;
    }
}
