<?php

declare(strict_types=1);

namespace App\Services\Fiscal;

use App\Contracts\InventoryBookContract;
use App\Exports\InventoryBookExport;
use App\Models\GeneralSetting;
use App\Models\InventoryBook;
use App\Models\InventoryBookEntry;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class InventoryBookService
{
    public function __construct(
        protected InventoryBookContract $inventoryBookRepository
    ) {}

    public function getBooks(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return $this->inventoryBookRepository->getBooks($filters, $perPage);
    }

    public function findOrCreateCurrentBook(): InventoryBook
    {
        $now = now();
        $generalSetting = GeneralSetting::first();
        $isSpecialTaxpayer = $generalSetting && (
            $generalSetting->special_taxpayer_status === 'activada' ||
            (bool) $generalSetting->enable_ce
        );

        $fortnight = $isSpecialTaxpayer ? ($now->day <= 15 ? 1 : 2) : null;

        return $this->inventoryBookRepository->findOrCreateBook($now->year, $now->month, $fortnight);
    }

    public function findOrCreateBook(int $year, int $month, ?int $fortnight = null): InventoryBook
    {
        return $this->inventoryBookRepository->findOrCreateBook($year, $month, $fortnight);
    }

    public function getBookById(int $id): InventoryBook
    {
        return $this->inventoryBookRepository->getBookById($id);
    }

    public function syncTransactions(int $id): InventoryBook
    {
        $book = $this->inventoryBookRepository->getBookById($id);
        return $this->inventoryBookRepository->syncTransactions($book);
    }

    public function updateEntry(int $bookId, int $entryId, array $data): InventoryBookEntry
    {
        $book = $this->inventoryBookRepository->getBookById($bookId);
        return $this->inventoryBookRepository->updateEntry($book, $entryId, $data);
    }

    public function toggleAdjustmentsAsWithdrawals(int $id, bool $include): InventoryBook
    {
        $book = $this->inventoryBookRepository->getBookById($id);
        return $this->inventoryBookRepository->toggleAdjustmentsAsWithdrawals($book, $include);
    }

    public function closeBook(int $id, int $userId): InventoryBook
    {
        $book = $this->inventoryBookRepository->getBookById($id);
        return $this->inventoryBookRepository->closeBook($book, $userId);
    }

    public function reopenBook(int $id): InventoryBook
    {
        $book = $this->inventoryBookRepository->getBookById($id);
        return $this->inventoryBookRepository->reopenBook($book);
    }

    public function deleteBook(int $id): bool
    {
        $book = $this->inventoryBookRepository->getBookById($id);
        return $this->inventoryBookRepository->deleteBook($book);
    }

    public function recalculateCascade(): int
    {
        return $this->inventoryBookRepository->recalculateCascade();
    }

    public function importBaseBook(int $year, int $month, ?int $fortnight, UploadedFile $file): array
    {
        ini_set('memory_limit', '512M');
        set_time_limit(180);

        $rows = $this->parseBaseInventoryFile($file);
        if (empty($rows)) {
            throw new \DomainException("No se encontraron filas de productos válidas en el archivo. Verifica que incluya las columnas de código, costo unitario y existencia.");
        }

        return $this->inventoryBookRepository->importBaseBook($year, $month, $fortnight, $rows);
    }

    /**
     * Parsea un archivo Excel o CSV con formato Art. 177 LISR (encabezado multinivel o simple).
     *
     * @return array<int, array<string, mixed>>
     */
    private function parseBaseInventoryFile(UploadedFile $file): array
    {
        $spreadsheet = IOFactory::load($file->getRealPath());
        $sheet = $spreadsheet->getActiveSheet();
        $rawRows = $sheet->toArray(null, true, false, false);

        $colMap = null;
        $headerRowIndex = -1;

        // Buscar la fila de cabeceras reales combinando hasta 2 filas consecutivas (para formatos con sub-encabezados)
        $maxScan = min(30, count($rawRows));
        for ($i = 0; $i < $maxScan; $i++) {
            $row = $rawRows[$i] ?? [];
            $nextRow = $rawRows[$i + 1] ?? [];
            $candidate = $this->detectColumnMap($row, $nextRow);
            if ($candidate !== null) {
                $colMap = $candidate;
                $headerRowIndex = $candidate['uses_next_row'] ? ($i + 1) : $i;
                break;
            }
        }

        if ($colMap === null) {
            return [];
        }

        $parsed = [];
        $totalRows = count($rawRows);
        for ($i = $headerRowIndex + 1; $i < $totalRows; $i++) {
            $row = $rawRows[$i] ?? [];
            $code = trim((string) ($row[$colMap['code']] ?? ''));

            // Omitir filas vacías o fila de totales al pie
            if ($code === '') {
                continue;
            }

            $finalStock = $this->parseNumericCell($row[$colMap['final_stock']] ?? 0);
            $unitCost = $this->parseNumericCell($row[$colMap['unit_cost_bs']] ?? 0);

            $parsed[] = [
                'code' => $code,
                'description' => $colMap['description'] !== null ? trim((string) ($row[$colMap['description']] ?? '')) : '',
                'unit_cost_bs' => $unitCost,
                'initial_stock' => $colMap['initial_stock'] !== null ? $this->parseNumericCell($row[$colMap['initial_stock']] ?? 0) : 0.0,
                'purchase_entries' => $colMap['purchase_entries'] !== null ? $this->parseNumericCell($row[$colMap['purchase_entries']] ?? 0) : 0.0,
                'sales_exits' => $colMap['sales_exits'] !== null ? $this->parseNumericCell($row[$colMap['sales_exits']] ?? 0) : 0.0,
                'withdrawals' => $colMap['withdrawals'] !== null ? $this->parseNumericCell($row[$colMap['withdrawals']] ?? 0) : 0.0,
                'self_consumptions' => $colMap['self_consumptions'] !== null ? $this->parseNumericCell($row[$colMap['self_consumptions']] ?? 0) : 0.0,
                'final_stock' => $finalStock,
                'previous_value_bs' => $colMap['previous_value_bs'] !== null ? $this->parseNumericCell($row[$colMap['previous_value_bs']] ?? 0) : null,
                'purchase_entries_cost_bs' => $colMap['purchase_entries_cost_bs'] !== null ? $this->parseNumericCell($row[$colMap['purchase_entries_cost_bs']] ?? 0) : null,
                'sales_exits_cost_bs' => $colMap['sales_exits_cost_bs'] !== null ? $this->parseNumericCell($row[$colMap['sales_exits_cost_bs']] ?? 0) : null,
                'withdrawals_cost_bs' => $colMap['withdrawals_cost_bs'] !== null ? $this->parseNumericCell($row[$colMap['withdrawals_cost_bs']] ?? 0) : null,
                'self_consumptions_cost_bs' => $colMap['self_consumptions_cost_bs'] !== null ? $this->parseNumericCell($row[$colMap['self_consumptions_cost_bs']] ?? 0) : null,
                'final_inventory_value_bs' => $colMap['final_inventory_value_bs'] !== null ? $this->parseNumericCell($row[$colMap['final_inventory_value_bs']] ?? 0) : null,
            ];
        }

        return $parsed;
    }

    /**
     * Detecta índices de columnas en una fila (y opcionalmente su fila hija de sub-encabezados).
     *
     * @return array<string, mixed>|null
     */
    private function detectColumnMap(array $row, array $nextRow): ?array
    {
        $maxCols = max(count($row), count($nextRow));
        $codeIdx = null;
        $descIdx = null;

        for ($c = 0; $c < $maxCols; $c++) {
            $val = mb_strtoupper(trim((string) ($row[$c] ?? '')), 'UTF-8');
            if (str_contains($val, 'CODIGO')) {
                $codeIdx = $c;
            } elseif (str_contains($val, 'DESCRIPCION')) {
                $descIdx = $c;
            }
        }

        if ($codeIdx === null) {
            return null;
        }

        // Revisar si las columnas numéricas están en la fila siguiente o en la misma fila
        $usesNextRow = false;
        $targetRow = $row;
        $nextRowUpper = array_map(fn ($v) => mb_strtoupper(trim((string) $v), 'UTF-8'), $nextRow);
        foreach ($nextRowUpper as $cell) {
            if (str_contains($cell, 'COSTO PROMEDIO') || str_contains($cell, 'EXISTENCIA INICIAL')) {
                $usesNextRow = true;
                $targetRow = $nextRow;
                break;
            }
        }

        $map = [
            'uses_next_row' => $usesNextRow,
            'code' => $codeIdx,
            'description' => $descIdx,
            'unit_cost_bs' => null,
            'initial_stock' => null,
            'purchase_entries' => null,
            'sales_exits' => null,
            'withdrawals' => null,
            'self_consumptions' => null,
            'final_stock' => null,
            'previous_value_bs' => null,
            'purchase_entries_cost_bs' => null,
            'sales_exits_cost_bs' => null,
            'withdrawals_cost_bs' => null,
            'self_consumptions_cost_bs' => null,
            'final_inventory_value_bs' => null,
        ];

        for ($c = 0; $c < count($targetRow); $c++) {
            $h = mb_strtoupper(trim((string) ($targetRow[$c] ?? '')), 'UTF-8');
            if ($h === '') {
                continue;
            }

            if (str_contains($h, 'COSTO PROMEDIO') || str_contains($h, 'COSTO UNIT')) {
                $map['unit_cost_bs'] = $c;
            } elseif (str_contains($h, 'EXISTENCIA INICIAL')) {
                $map['initial_stock'] = $c;
            } elseif ($h === 'ENTRADA COMPRAS' || ($h === 'ENTRADAS' && $map['purchase_entries'] === null)) {
                $map['purchase_entries'] = $c;
            } elseif ($h === 'SALIDAS VENTAS' || ($h === 'SALIDAS' && $map['sales_exits'] === null)) {
                $map['sales_exits'] = $c;
            } elseif ($h === 'RETIROS') {
                $map['withdrawals'] = $c;
            } elseif ($h === 'AUTO CONSUMOS' || $h === 'AUTOCONSUMOS') {
                $map['self_consumptions'] = $c;
            } elseif ($h === 'EXISTENCIA' || str_contains($h, 'EXISTENCIA FINAL')) {
                $map['final_stock'] = $c;
            } elseif (str_contains($h, 'VALOR ANTERIOR')) {
                $map['previous_value_bs'] = $c;
            } elseif (str_contains($h, 'COSTOS ENTRADA')) {
                $map['purchase_entries_cost_bs'] = $c;
            } elseif (str_contains($h, 'COSTOS SALIDAS')) {
                $map['sales_exits_cost_bs'] = $c;
            } elseif (str_contains($h, 'COSTOS RETIROS')) {
                $map['withdrawals_cost_bs'] = $c;
            } elseif (str_contains($h, 'COSTOS AUTO')) {
                $map['self_consumptions_cost_bs'] = $c;
            } elseif (str_contains($h, 'VALOR DEL INVENTARIO') || str_contains($h, 'VALOR FINAL')) {
                $map['final_inventory_value_bs'] = $c;
            }
        }

        if ($map['final_stock'] === null || $map['unit_cost_bs'] === null) {
            return null;
        }

        return $map;
    }

    private function parseNumericCell(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        $str = trim((string) $value);
        if ($str === '' || $str === '-') {
            return 0.0;
        }

        // Si tiene coma y punto, determinar separador decimal
        if (str_contains($str, ',') && str_contains($str, '.')) {
            $lastComma = strrpos($str, ',');
            $lastDot = strrpos($str, '.');
            if ($lastComma > $lastDot) {
                $str = str_replace('.', '', $str);
                $str = str_replace(',', '.', $str);
            } else {
                $str = str_replace(',', '', $str);
            }
        } elseif (str_contains($str, ',')) {
            $str = str_replace(',', '.', $str);
        }

        return is_numeric($str) ? (float) $str : 0.0;
    }

    public function exportExcel(int $id): BinaryFileResponse
    {
        ini_set('memory_limit', '1024M');
        set_time_limit(300);

        $book = $this->inventoryBookRepository->getBookById($id);
        $periodTypeValue = is_object($book->period_type) ? $book->period_type->value : (string) $book->period_type;
        $periodSuffix = ($periodTypeValue === 'fortnightly')
            ? "Q{$book->fortnight}_{$book->month}_{$book->year}"
            : "M{$book->month}_{$book->year}";

        $filename = "libro_inventario_art177_{$periodSuffix}.xlsx";

        return Excel::download(new InventoryBookExport($book), $filename);
    }

    public function exportPdf(int $id)
    {
        ini_set('memory_limit', '1024M');
        set_time_limit(300);

        $book = $this->inventoryBookRepository->getBookById($id);
        $settings = GeneralSetting::first() ?? new GeneralSetting();

        $periodTypeValue = is_object($book->period_type) ? $book->period_type->value : (string) $book->period_type;
        $periodSuffix = ($periodTypeValue === 'fortnightly')
            ? "Q{$book->fortnight}_{$book->month}_{$book->year}"
            : "M{$book->month}_{$book->year}";

        $pdf = Pdf::loadView('pdf.inventory_book', [
            'book' => $book,
            'settings' => $settings,
        ])->setPaper('a4', 'landscape');

        return $pdf->download("libro_inventario_art177_{$periodSuffix}.pdf");
    }

    public function exportWithdrawalActPdf(int $id)
    {
        ini_set('memory_limit', '512M');
        set_time_limit(180);

        $book = $this->inventoryBookRepository->getBookById($id);
        $settings = GeneralSetting::first() ?? new GeneralSetting();

        $periodTypeValue = is_object($book->period_type) ? $book->period_type->value : (string) $book->period_type;
        $periodSuffix = ($periodTypeValue === 'fortnightly')
            ? "Q{$book->fortnight}_{$book->month}_{$book->year}"
            : "M{$book->month}_{$book->year}";

        $pdf = Pdf::loadView('pdf.inventory_withdrawal_act', [
            'book' => $book,
            'settings' => $settings,
        ])->setPaper('a4', 'portrait');

        return $pdf->download("acta_desincorporacion_iva_{$periodSuffix}.pdf");
    }
}
