<?php

declare(strict_types=1);

namespace App\Services\Fiscal;

use App\Contracts\SalesBookContract;
use App\Enums\PurchaseBookPeriodType;
use App\Enums\PurchaseBookStatus;
use App\Models\FiscalZReport;
use App\Models\SalesBook;
use App\Models\SalesBookEntry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Servicio para validar, previsualizar e importar Reportes Z históricos
 * junto con sus entradas de Libro de Ventas (Notas de Crédito y Retenciones IVA) desde JSON.
 */
class ZReportsJsonImportService
{
    public function __construct(
        protected SalesBookContract $salesBookRepository
    ) {}

    /**
     * Analiza el archivo JSON sin escribir en base de datos.
     *
     * @return array<string, mixed>
     */
    public function preview(string $jsonPath): array
    {
        $payload = $this->parseAndValidateJson($jsonPath);
        $books = $payload['books'];
        $meta = $payload['meta'];

        $allZNumbers = [];
        foreach ($books as $book) {
            foreach ($book['z_reports'] ?? [] as $z) {
                $num = (int) ($z['report_number'] ?? 0);
                if ($num > 0) {
                    $allZNumbers[] = $num;
                }
            }
        }

        // Consultar existentes en una sola consulta para detectar duplicados
        $existingZNumbers = !empty($allZNumbers)
            ? FiscalZReport::whereIn('report_number', $allZNumbers)
                ->pluck('report_number')
                ->map(fn ($n) => (int) $n)
                ->all()
            : [];
        $existingZMap = array_flip($existingZNumbers);

        $booksSummary = [];
        $totalZReports = 0;
        $totalCreditNotes = 0;
        $totalWithholdings = 0;
        $totalDuplicates = 0;
        $existingBooksCount = 0;

        $totals = [
            'total_sales_with_vat' => 0.0,
            'non_taxable_sales' => 0.0,
            'taxpayer_taxable_base' => 0.0,
            'taxpayer_vat' => 0.0,
            'vat_withheld' => 0.0,
            'igtf_amount' => 0.0,
        ];

        foreach ($books as $bookData) {
            $zReports = $bookData['z_reports'] ?? [];
            $creditNotes = $bookData['credit_notes'] ?? [];
            $withholdings = $bookData['withholdings'] ?? [];
            $expected = $bookData['expected_totals'] ?? [];

            $bookDuplicates = 0;
            foreach ($zReports as $z) {
                if (isset($existingZMap[(int) ($z['report_number'] ?? 0)])) {
                    $bookDuplicates++;
                }
            }

            $existingBook = $this->findExistingSalesBook($bookData);
            if ($existingBook) {
                $existingBooksCount++;
            }

            $zCount = count($zReports);
            $cnCount = count($creditNotes);
            $retCount = count($withholdings);

            $totalZReports += $zCount;
            $totalCreditNotes += $cnCount;
            $totalWithholdings += $retCount;
            $totalDuplicates += $bookDuplicates;

            $bookTotalSales = (float) ($expected['total_sales_with_vat'] ?? 0);
            $bookExempt = (float) ($expected['non_taxable_sales'] ?? 0);
            $bookBase16 = (float) ($expected['taxpayer_taxable_base'] ?? 0);
            $bookVat16 = (float) ($expected['taxpayer_vat'] ?? 0);
            $bookRet = (float) ($expected['vat_withheld'] ?? 0);
            $bookIgtf = (float) ($expected['igtf_amount'] ?? 0);

            $totals['total_sales_with_vat'] = round($totals['total_sales_with_vat'] + $bookTotalSales, 2);
            $totals['non_taxable_sales'] = round($totals['non_taxable_sales'] + $bookExempt, 2);
            $totals['taxpayer_taxable_base'] = round($totals['taxpayer_taxable_base'] + $bookBase16, 2);
            $totals['taxpayer_vat'] = round($totals['taxpayer_vat'] + $bookVat16, 2);
            $totals['vat_withheld'] = round($totals['vat_withheld'] + $bookRet, 2);
            $totals['igtf_amount'] = round($totals['igtf_amount'] + $bookIgtf, 2);

            $booksSummary[] = [
                'sheet_name' => $bookData['sheet_name'] ?? '',
                'period_type' => $bookData['period_type'] ?? 'monthly',
                'year' => (int) ($bookData['year'] ?? 0),
                'month' => (int) ($bookData['month'] ?? 0),
                'fortnight' => $bookData['fortnight'] !== null ? (int) $bookData['fortnight'] : null,
                'start_date' => $bookData['start_date'] ?? null,
                'end_date' => $bookData['end_date'] ?? null,
                'taxpayer_type' => $bookData['taxpayer_type'] ?? '',
                'target_status' => $bookData['status'] ?? 'closed',
                'exists_in_db' => $existingBook !== null,
                'existing_book_status' => $existingBook?->status?->value,
                'z_reports_count' => $zCount,
                'z_duplicates_count' => $bookDuplicates,
                'credit_notes_count' => $cnCount,
                'withholdings_count' => $retCount,
                'totals' => [
                    'total_sales_with_vat' => $bookTotalSales,
                    'non_taxable_sales' => $bookExempt,
                    'taxpayer_taxable_base' => $bookBase16,
                    'taxpayer_vat' => $bookVat16,
                    'vat_withheld' => $bookRet,
                    'igtf_amount' => $bookIgtf,
                ],
            ];
        }

        $warnings = array_values(array_filter($meta['warnings'] ?? [], 'is_string'));
        if ($totalDuplicates > 0) {
            $warnings[] = "Se detectaron {$totalDuplicates} Reportes Z que ya existen en la base de datos por número consecutivo.";
        }
        if ($existingBooksCount > 0) {
            $warnings[] = "Existen {$existingBooksCount} libros de ventas ya registrados para los períodos del archivo.";
        }

        return [
            'summary' => [
                'company_name' => $meta['company_name'] ?? null,
                'company_rif' => $meta['company_rif'] ?? null,
                'machine_serial' => $meta['machine_serial'] ?? 'Z1F0000379',
                'source' => $meta['source'] ?? null,
                'books_count' => count($books),
                'z_reports_count' => $totalZReports,
                'credit_notes_count' => $totalCreditNotes,
                'withholdings_count' => $totalWithholdings,
                'duplicates_in_db' => $totalDuplicates,
                'existing_books_count' => $existingBooksCount,
                'totals' => $totals,
            ],
            'books' => $booksSummary,
            'warnings' => $warnings,
        ];
    }

    /**
     * Ejecuta la importación de Reportes Z y Libros de Ventas (o simulación dry-run).
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function execute(string $jsonPath, array $options = []): array
    {
        $payload = $this->parseAndValidateJson($jsonPath);
        $books = $payload['books'];
        $meta = $payload['meta'];

        $dryRun = (bool) ($options['dry_run'] ?? false);
        $duplicateStrategy = ($options['duplicate_strategy'] ?? 'skip') === 'update' ? 'update' : 'skip';
        $syncSalesBooks = array_key_exists('sync_sales_books', $options) ? (bool) $options['sync_sales_books'] : true;
        $closeSalesBooks = array_key_exists('close_sales_books', $options) ? (bool) $options['close_sales_books'] : true;
        $defaultSerial = (string) ($meta['machine_serial'] ?? 'Z1F0000379');
        $userId = Auth::id();

        $stats = [
            'books_created' => 0,
            'books_updated' => 0,
            'books_closed' => 0,
            'z_created' => 0,
            'z_updated' => 0,
            'z_skipped' => 0,
            'entries_created' => 0,
            'entries_updated' => 0,
            'entries_skipped' => 0,
            'errors' => 0,
        ];
        $warnings = [];

        $processor = function () use (
            $books,
            $duplicateStrategy,
            $syncSalesBooks,
            $closeSalesBooks,
            $defaultSerial,
            $userId,
            &$stats,
            &$warnings
        ): void {
            foreach ($books as $bookData) {
                $zModelsByNumber = [];

                // 1. Importar Reportes Z del período
                foreach ($bookData['z_reports'] ?? [] as $zData) {
                    $reportNumber = (int) ($zData['report_number'] ?? 0);
                    if ($reportNumber < 1 || empty($zData['report_date'])) {
                        $stats['errors']++;
                        $warnings[] = "Reporte Z inválido omitido en {$bookData['sheet_name']}.";
                        continue;
                    }

                    $exempt = round((float) ($zData['exempt_amount'] ?? 0), 2);
                    $base16 = round((float) ($zData['base_16_amount'] ?? 0), 2);
                    $iva16 = round((float) ($zData['iva_amount'] ?? 0), 2);
                    $igtf = round((float) ($zData['igtf_amount'] ?? 0), 2);
                    $igtfBase = round((float) ($zData['igtf_base_amount'] ?? 0), 2);
                    $totalAmount = round($exempt + $base16 + $iva16 + $igtf, 2);

                    $attributes = [
                        'report_number' => $reportNumber,
                        'report_date' => $zData['report_date'],
                        'opening_time' => $zData['opening_time'] ?? '08:00:00',
                        'closing_time' => $zData['closing_time'] ?? '23:59:59',
                        'first_invoice_number' => $zData['first_invoice_number'] ?? null,
                        'last_invoice_number' => $zData['last_invoice_number'] ?? null,
                        'invoices_count' => (int) ($zData['invoices_count'] ?? 0),
                        'exempt_amount' => $exempt,
                        'base_16_amount' => $base16,
                        'iva_amount' => $iva16,
                        'igtf_base_amount' => $igtfBase,
                        'igtf_amount' => $igtf,
                        'total_amount' => $totalAmount,
                        'status' => $zData['status'] ?? 'closed',
                    ];

                    $existingZ = FiscalZReport::where('report_number', $reportNumber)->first();
                    if ($existingZ) {
                        if ($duplicateStrategy === 'update') {
                            $existingZ->update($attributes);
                            $stats['z_updated']++;
                        } else {
                            $stats['z_skipped']++;
                        }
                        $zModelsByNumber[$reportNumber] = $existingZ;
                    } else {
                        $createdZ = FiscalZReport::create($attributes);
                        $stats['z_created']++;
                        $zModelsByNumber[$reportNumber] = $createdZ;
                    }
                }

                if (!$syncSalesBooks) {
                    continue;
                }

                // 2. Crear o localizar el Libro de Ventas respetando period_type del JSON
                $book = $this->findOrCreateSalesBook($bookData, $stats);

                // 3. Vincular entradas de Reportes Z en el Libro de Ventas
                foreach ($bookData['z_reports'] ?? [] as $zData) {
                    $reportNumber = (int) ($zData['report_number'] ?? 0);
                    $zModel = $zModelsByNumber[$reportNumber] ?? null;
                    if (!$zModel) {
                        continue;
                    }

                    $exempt = (float) $zModel->exempt_amount;
                    $base16 = (float) $zModel->base_16_amount;
                    $iva16 = (float) $zModel->iva_amount;
                    $igtf = (float) $zModel->igtf_amount;
                    // Total ventas con IVA excluye IGTF según normativa SENIAT del sistema
                    $totalWithVat = round($exempt + $base16 + $iva16, 2);

                    $entryAttributes = [
                        'sales_book_id' => $book->id,
                        'fiscal_z_report_id' => $zModel->id,
                        'fiscal_command_id' => null,
                        'operation_date' => $zModel->report_date?->format('Y-m-d') ?? $zData['report_date'],
                        'identification' => '0',
                        'client_name' => 'CLIENTES VARIOS',
                        'document_type' => 'REPORTE Z',
                        'z_report_number' => (string) $zModel->report_number,
                        'z_first_invoice' => (string) ($zModel->first_invoice_number ?? ''),
                        'z_last_invoice' => (string) ($zModel->last_invoice_number ?? ''),
                        'machine_serial' => (string) ($zData['machine_serial'] ?? $defaultSerial),
                        'transaction_type' => '01-REG',
                        'total_sales_with_vat' => $totalWithVat,
                        'non_taxable_sales' => $exempt,
                        'taxpayer_taxable_base' => $base16,
                        'taxpayer_aliquot' => $base16 > 0 ? 0.16 : 0.00,
                        'taxpayer_vat' => $iva16,
                        'non_taxpayer_taxable_base' => 0.00,
                        'non_taxpayer_aliquot' => 0.00,
                        'non_taxpayer_vat' => 0.00,
                        'vat_withheld' => 0.00,
                        'igtf_amount' => $igtf,
                        'is_manual_override' => false,
                    ];

                    $existingEntry = SalesBookEntry::where('sales_book_id', $book->id)
                        ->where('document_type', 'REPORTE Z')
                        ->where(function ($q) use ($zModel) {
                            $q->where('fiscal_z_report_id', $zModel->id)
                              ->orWhere('z_report_number', (string) $zModel->report_number);
                        })
                        ->first();

                    $this->upsertSalesBookEntry($existingEntry, $entryAttributes, $duplicateStrategy, $stats);
                }

                // 4. Insertar Notas de Crédito (is_manual_override = true para protegerlas de resincronización)
                foreach ($bookData['credit_notes'] ?? [] as $cnData) {
                    $cnNum = trim((string) ($cnData['credit_note_number'] ?? ''));
                    if ($cnNum === '') {
                        $stats['errors']++;
                        continue;
                    }

                    $negExempt = -abs(round((float) ($cnData['non_taxable_sales'] ?? 0), 2));
                    $negBase16 = -abs(round((float) ($cnData['taxpayer_taxable_base'] ?? 0), 2));
                    $negVat16 = -abs(round((float) ($cnData['taxpayer_vat'] ?? 0), 2));
                    $totalWithVat = round($negExempt + $negBase16 + $negVat16, 2);

                    $entryAttributes = [
                        'sales_book_id' => $book->id,
                        'fiscal_z_report_id' => null,
                        'fiscal_command_id' => null,
                        'operation_date' => $cnData['operation_date'],
                        'identification' => (string) ($cnData['identification'] ?? 'V000000000'),
                        'client_name' => (string) ($cnData['client_name'] ?? 'CLIENTE'),
                        'document_type' => 'NOTA DE CRÉDITO',
                        'credit_note_number' => $cnNum,
                        'affected_invoice_number' => (string) ($cnData['affected_invoice_number'] ?? ''),
                        'machine_serial' => (string) ($cnData['machine_serial'] ?? $defaultSerial),
                        'transaction_type' => '03-REG',
                        'total_sales_with_vat' => $totalWithVat,
                        'non_taxable_sales' => $negExempt,
                        'taxpayer_taxable_base' => $negBase16,
                        'taxpayer_aliquot' => $negBase16 != 0.0 ? 0.16 : 0.00,
                        'taxpayer_vat' => $negVat16,
                        'non_taxpayer_taxable_base' => 0.00,
                        'non_taxpayer_aliquot' => 0.00,
                        'non_taxpayer_vat' => 0.00,
                        'vat_withheld' => 0.00,
                        'igtf_amount' => 0.00,
                        'is_manual_override' => true,
                    ];

                    $existingEntry = SalesBookEntry::where('sales_book_id', $book->id)
                        ->where('credit_note_number', $cnNum)
                        ->first();

                    $this->upsertSalesBookEntry($existingEntry, $entryAttributes, $duplicateStrategy, $stats);
                }

                // 5. Insertar Comprobantes de Retención IVA (is_manual_override = true)
                foreach ($bookData['withholdings'] ?? [] as $retData) {
                    $receiptNum = trim((string) ($retData['withholding_receipt_number'] ?? ''));
                    if ($receiptNum === '') {
                        $stats['errors']++;
                        continue;
                    }

                    $entryAttributes = [
                        'sales_book_id' => $book->id,
                        'fiscal_z_report_id' => null,
                        'fiscal_command_id' => null,
                        'operation_date' => $retData['operation_date'],
                        'identification' => (string) ($retData['identification'] ?? ''),
                        'client_name' => (string) ($retData['client_name'] ?? ''),
                        'document_type' => 'COMPROBANTE DE RETENCIÓN DE IVA',
                        'invoice_number' => (string) ($retData['affected_invoice_number'] ?? ''),
                        'affected_invoice_number' => (string) ($retData['affected_invoice_number'] ?? ''),
                        'machine_serial' => (string) ($retData['machine_serial'] ?? $defaultSerial),
                        'transaction_type' => '05-RETENCIÓN',
                        'total_sales_with_vat' => 0.00,
                        'non_taxable_sales' => 0.00,
                        'taxpayer_taxable_base' => 0.00,
                        'taxpayer_aliquot' => 0.00,
                        'taxpayer_vat' => 0.00,
                        'non_taxpayer_taxable_base' => 0.00,
                        'non_taxpayer_aliquot' => 0.00,
                        'non_taxpayer_vat' => 0.00,
                        'vat_withheld' => round(abs((float) ($retData['vat_withheld'] ?? 0)), 2),
                        'withholding_receipt_number' => $receiptNum,
                        'withholding_receipt_date' => $retData['withholding_receipt_date'] ?? $retData['operation_date'],
                        'igtf_amount' => 0.00,
                        'is_manual_override' => true,
                    ];

                    $existingEntry = SalesBookEntry::where('sales_book_id', $book->id)
                        ->where('withholding_receipt_number', $receiptNum)
                        ->first();

                    $this->upsertSalesBookEntry($existingEntry, $entryAttributes, $duplicateStrategy, $stats);
                }

                // 6. Reordenar operaciones, recalcular totales y cerrar el libro si corresponde
                $this->salesBookRepository->reorderOperations($book);
                $this->salesBookRepository->recalculateTotals($book);

                if ($closeSalesBooks) {
                    $book->update([
                        'status' => PurchaseBookStatus::CLOSED,
                        'closed_at' => $book->closed_at ?? now(),
                        'closed_by' => $book->closed_by ?? $userId,
                    ]);
                    $stats['books_closed']++;
                }
            }
        };

        if ($dryRun) {
            DB::beginTransaction();
            try {
                $processor();
                DB::rollBack();
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }
        } else {
            DB::transaction($processor);
        }

        return [
            'stats' => $stats,
            'warnings' => $warnings,
        ];
    }

    /**
     * Valida y decodifica el archivo JSON de Reportes Z.
     *
     * @return array<string, mixed>
     */
    protected function parseAndValidateJson(string $jsonPath): array
    {
        if (!is_file($jsonPath)) {
            throw new InvalidArgumentException('No se encontró el archivo JSON cargado.');
        }

        $raw = file_get_contents($jsonPath);
        if ($raw === false || trim($raw) === '') {
            throw new InvalidArgumentException('El archivo JSON está vacío.');
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('El archivo no contiene un JSON válido.');
        }

        if (empty($decoded['books']) || !is_array($decoded['books'])) {
            throw new InvalidArgumentException('El JSON debe contener la clave "books" con al menos un período fiscal.');
        }

        foreach ($decoded['books'] as $idx => $book) {
            if (!is_array($book) || empty($book['year']) || empty($book['month']) || empty($book['start_date']) || empty($book['end_date'])) {
                throw new InvalidArgumentException("El libro en la posición {$idx} no tiene los campos obligatorios (year, month, start_date, end_date).");
            }
        }

        return [
            'meta' => is_array($decoded['meta'] ?? null) ? $decoded['meta'] : [],
            'books' => $decoded['books'],
        ];
    }

    /**
     * Busca un SalesBook existente por período exacto.
     *
     * @param array<string, mixed> $bookData
     */
    protected function findExistingSalesBook(array $bookData): ?SalesBook
    {
        $query = SalesBook::where('year', (int) $bookData['year'])
            ->where('month', (int) $bookData['month']);

        if (array_key_exists('fortnight', $bookData) && $bookData['fortnight'] !== null) {
            $query->where('fortnight', (int) $bookData['fortnight']);
        } else {
            $query->whereNull('fortnight');
        }

        return $query->first();
    }

    /**
     * Crea o recupera el SalesBook respetando el period_type definido en el JSON.
     *
     * @param array<string, mixed> $bookData
     * @param array<string, int> $stats
     */
    protected function findOrCreateSalesBook(array $bookData, array &$stats): SalesBook
    {
        $existing = $this->findExistingSalesBook($bookData);
        if ($existing) {
            $stats['books_updated']++;
            return $existing;
        }

        $periodType = ($bookData['period_type'] ?? 'monthly') === 'fortnightly'
            ? PurchaseBookPeriodType::FORTNIGHTLY
            : PurchaseBookPeriodType::MONTHLY;

        $book = SalesBook::create([
            'period_type' => $periodType,
            'year' => (int) $bookData['year'],
            'month' => (int) $bookData['month'],
            'fortnight' => $bookData['fortnight'] !== null ? (int) $bookData['fortnight'] : null,
            'start_date' => $bookData['start_date'],
            'end_date' => $bookData['end_date'],
            'status' => PurchaseBookStatus::OPEN,
            'enable_zoom_snapshot' => !empty($bookData['withholdings']),
        ]);

        $stats['books_created']++;

        return $book;
    }

    /**
     * Inserta o actualiza una entrada del Libro de Ventas según la estrategia de duplicados.
     *
     * @param array<string, mixed> $attributes
     * @param array<string, int> $stats
     */
    protected function upsertSalesBookEntry(
        ?SalesBookEntry $existing,
        array $attributes,
        string $duplicateStrategy,
        array &$stats
    ): void {
        if ($existing) {
            if ($duplicateStrategy === 'update') {
                $existing->update($attributes);
                $stats['entries_updated']++;
            } else {
                $stats['entries_skipped']++;
            }
            return;
        }

        $attributes['operation_number'] = 999999;
        SalesBookEntry::create($attributes);
        $stats['entries_created']++;
    }
}
