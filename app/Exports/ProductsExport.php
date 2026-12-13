<?php

namespace App\Exports;

use App\Models\Product;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Illuminate\Database\Eloquent\Builder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

class ProductsExport implements FromQuery, WithHeadings, WithMapping, WithStyles
{
    protected $query;
    protected bool $canViewCost;
    protected bool $canViewPrice;
    protected bool $isRestaurant;
    protected bool $isMiniMarket;
    protected bool $isSportsRental;
    protected bool $isSaasAdmin;

    public function __construct(Builder $query, bool $canViewCost = false, bool $canViewPrice = true, string $businessType = '')
    {
        // Recibimos la consulta ya filtrada desde el controlador
        $this->query = $query;
        $this->canViewCost = $canViewCost;
        $this->canViewPrice = $canViewPrice;
        $normalizedType = strtolower($businessType);
        $this->isRestaurant = $normalizedType === 'restaurant';
        $this->isMiniMarket = $normalizedType === 'minimarket';
        $this->isSportsRental = $normalizedType === 'sports_rental';
        $this->isSaasAdmin = $normalizedType === 'saas_admin';
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function query()
    {
        return $this->query;
    }

    /**
     * @return array
     */
    public function headings(): array
    {
        if ($this->isRestaurant) {
            $headings = [
                'Código',
                'Nombre',
                'Presentación / Unidad',
                'Marca',
                'Tipo',
                'Refrigerado',
                'Punto Reorden',
                'Stock',
                'Próx. Vencimiento',
            ];
        } elseif ($this->isMiniMarket) {
            $headings = [
                'Código',
                'Nombre',
                'Presentación / Unidad',
                'Marca',
                'Categoría',
                'Refrigerado',
                'Punto Reorden',
                'Stock',
                'Próx. Vencimiento',
            ];
        } elseif ($this->isSportsRental) {
            $headings = [
                'Código',
                'Nombre',
                'Marca',
                'Categoría',
                'Punto Reorden',
                'Stock',
            ];
        } elseif ($this->isSaasAdmin) {
            $headings = [
                'Código',
                'Nombre / Plan',
                'Categoría',
                'Estado',
            ];
        } else {
            $headings = [
                'Código',
                'Nombre',
                'Principio Activo',
                'Laboratorio',
                'Grupo',
                'Psicotrópico',
                'Cadena de Frío',
                'Punto Reorden',
                'Stock',
                'Próx. Vencimiento',
            ];
        }

        if ($this->canViewCost) {
            $headings[] = 'Costo';
        }

        if ($this->canViewPrice) {
            $headings[] = 'P.V.P';
        }

        return $headings;
    }

    /**
     * @param Product $product
     * @return array
     */
    public function map($product): array
    {
        if ($this->isRestaurant) {
            $presentation = trim(($product->presentation ? (string) $product->presentation : '') . ($product->unit_of_measure ? ' ' . $product->unit_of_measure : ''));
            $row = [
                $product->barcode ?: (string) $product->id,
                $product->name,
                $presentation !== '' ? $presentation : 'N/A',
                $product->laboratory->name ?? 'N/A',
                $product->no_pvp ? 'Insumo' : 'PVP',
                $product->requires_cold_chain ? 'Sí' : 'No',
                $product->reorder_point ?? '',
                $product->stock_calculado ?? 0,
                $product->next_expiration_date ? substr((string) $product->next_expiration_date, 0, 10) : 'N/A',
            ];
        } elseif ($this->isMiniMarket) {
            $presentation = trim(($product->presentation ? (string) $product->presentation : '') . ($product->unit_of_measure ? ' ' . $product->unit_of_measure : ''));
            $row = [
                $product->barcode ?: (string) $product->id,
                $product->name,
                $presentation !== '' ? $presentation : 'N/A',
                $product->laboratory->name ?? 'N/A',
                $product->category->name ?? 'N/A',
                $product->requires_cold_chain ? 'Sí' : 'No',
                $product->reorder_point ?? '',
                $product->stock_calculado ?? 0,
                $product->next_expiration_date ? substr((string) $product->next_expiration_date, 0, 10) : 'N/A',
            ];
        } elseif ($this->isSportsRental) {
            $row = [
                $product->barcode ?: (string) $product->id,
                $product->name,
                $product->laboratory->name ?? 'N/A',
                $product->category->name ?? 'N/A',
                $product->reorder_point ?? '',
                $product->stock_calculado ?? 0,
            ];
        } elseif ($this->isSaasAdmin) {
            $row = [
                $product->barcode ?: (string) $product->id,
                $product->name,
                $product->category->name ?? 'N/A',
                ($product->is_active !== false && $product->is_active !== 0) ? 'Activo' : 'Inactivo',
            ];
        } else {
            $row = [
                $product->barcode ?: (string) $product->id,
                $product->name,
                $product->active_ingredient ?: 'N/A',
                $product->laboratory->name ?? 'N/A',
                $product->group->name ?? 'N/A',
                $product->psychotropic ? 'Sí' : 'No',
                $product->requires_cold_chain ? 'Sí' : 'No',
                $product->reorder_point ?? '',
                $product->stock_calculado ?? 0,
                $product->next_expiration_date ? substr((string) $product->next_expiration_date, 0, 10) : 'N/A',
            ];
        }

        if ($this->canViewCost) {
            $row[] = $product->unit_cost ?? 0;
        }

        if ($this->canViewPrice) {
            $row[] = ($this->isRestaurant && $product->no_pvp) ? '—' : ($product->sale_price ?? 0);
        }

        return $row;
    }

    /**
     * Configuración de estilos y orientación
     */
    public function styles(Worksheet $sheet)
    {
        // Establecer orientación horizontal para PDF
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);

        return [
            // Negrita para el encabezado
            1 => ['font' => ['bold' => true]],
        ];
    }
}
