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

    public function __construct(Builder $query, bool $canViewCost = false)
    {
        // Recibimos la consulta ya filtrada desde el controlador
        $this->query = $query;
        $this->canViewCost = $canViewCost;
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
        $headings = [
            'Producto (ID - Nombre - Lab)',
            'Stock',
        ];

        if ($this->canViewCost) {
            $headings[] = 'Costo';
        }

        $headings[] = 'PVP';

        return $headings;
    }

    /**
     * @param Product $product
     * @return array
     */
    public function map($product): array
    {
        $lab = $product->laboratory->name ?? 'N/A';

        $row = [
            $product->id . ' - ' . $product->name . ' (' . $lab . ')',
            $product->stock_calculado ?? 0,
        ];

        if ($this->canViewCost) {
            $row[] = $product->unit_cost ?? 0;
        }

        $row[] = $product->sale_price;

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
