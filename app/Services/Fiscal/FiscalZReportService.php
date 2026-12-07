<?php

declare(strict_types=1);

namespace App\Services\Fiscal;

use App\Contracts\Repositories\FiscalZReportRepositoryInterface;
use App\Models\FiscalHistory;
use App\Models\FiscalZReport;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FiscalZReportService
{
    public const DEFAULT_START_NUMBER = 740;

    public function __construct(
        private FiscalZReportRepositoryInterface $repository
    ) {}

    /**
     * Obtiene el listado paginado con filtros.
     */
    public function getReports(array $filters, int $perPage = 10, ?string $sortBy = 'report_date', string $orderBy = 'desc'): LengthAwarePaginator
    {
        $this->closePastAndExecutedReports();
        $this->syncTodayReportIfHasInvoices();

        return $this->repository->getFilteredPaginated($filters, $perPage, $sortBy, $orderBy);
    }

    /**
     * Cierra reportes de fechas pasadas o que tengan orden REPORT_Z exitosa.
     */
    public function closePastAndExecutedReports(): void
    {
        $today = Carbon::today()->format('Y-m-d');

        // 1. Cerrar cualquier reporte de fechas anteriores que haya quedado como 'open'
        FiscalZReport::where('status', 'open')
            ->whereDate('report_date', '<', $today)
            ->update(['status' => 'closed']);

        // 2. Cerrar reportes que tengan un comando REPORT_Z exitoso
        $successfulDates = \App\Models\FiscalCommand::where('command', 'REPORT_Z')
            ->where('status', 'success')
            ->get()
            ->map(function ($cmd) {
                return $cmd->payload['target_date'] ?? $cmd->created_at?->format('Y-m-d');
            })
            ->filter()
            ->unique();

        if ($successfulDates->isNotEmpty()) {
            FiscalZReport::where('status', 'open')
                ->whereIn('report_date', $successfulDates)
                ->update(['status' => 'closed']);
        }
    }

    /**
     * Verifica y actualiza en tiempo real el reporte del día si hay facturas hoy.
     */
    public function syncTodayReportIfHasInvoices(): void
    {
        $today = Carbon::today()->format('Y-m-d');
        $hasInvoicesToday = FiscalHistory::whereDate('invoice_date', $today)
            ->orWhere(function ($q) use ($today) {
                $q->whereNull('invoice_date')->whereDate('created_at', $today);
            })
            ->exists();

        if ($hasInvoicesToday) {
            $this->generateForDate($today, null, true);
        }
    }

    /**
     * Alias de getReports para compatibilidad.
     */
    public function getFilteredPaginated(array $filters, int $perPage = 10, ?string $sortBy = 'report_date', string $orderBy = 'desc'): LengthAwarePaginator
    {
        return $this->getReports($filters, $perPage, $sortBy, $orderBy);
    }

    /**
     * Obtiene estadísticas agregadas de los reportes.
     */
    public function getSummaryStats(array $filters): array
    {
        return $this->repository->getSummaryStats($filters);
    }

    /**
     * Obtiene un reporte por ID.
     */
    public function getReportById(int $id): ?FiscalZReport
    {
        return $this->repository->findById($id);
    }

    /**
     * Alias de getReportById para compatibilidad.
     */
    public function findById(int $id): ?FiscalZReport
    {
        return $this->getReportById($id);
    }

    /**
     * Genera o recalcula el Reporte Z de una fecha específica.
     * 
     * @param string $date Fecha en formato Y-m-d
     * @param int|null $customReportNumber Número asignado (opcional)
     * @param bool $force Recalcular si ya existe
     * @return FiscalZReport
     */
    public function generateForDate(string $date, ?int $customReportNumber = null, bool $force = false): FiscalZReport
    {
        $existing = $this->repository->findByDate($date);
        if ($existing && !$force) {
            return $existing;
        }

        // Consultar ventas fiscales del día en fiscal_history
        $records = FiscalHistory::whereDate('invoice_date', $date)
            ->orWhere(function ($q) use ($date) {
                $q->whereNull('invoice_date')->whereDate('created_at', $date);
            })
            ->orderBy('id', 'asc')
            ->get();

        $invoicesCount = $records->count();
        $exemptAmount = round((float) $records->sum('exempt_amount'), 2);
        $base16Amount = round((float) $records->sum('taxable_amount'), 2);
        $ivaAmount = round((float) $records->sum('iva_amount'), 2);

        // IGTF / SPE
        $igtfAmount = round((float) $records->sum('spe_surcharge_amount'), 2);
        $igtfBaseAmount = round((float) $records->where('spe', true)->sum('taxable_amount'), 2);
        if ($igtfBaseAmount === 0.0 && $igtfAmount > 0) {
            $igtfBaseAmount = round((float) $records->where('spe_surcharge_amount', '>', 0)->sum(function ($r) {
                return (float)$r->exempt_amount + (float)$r->taxable_amount + (float)$r->iva_amount;
            }), 2);
        }

        // Total en Bs: Exento + Base 16% + IVA 16% + IGTF 3%
        $calculatedTotal = round($exemptAmount + $base16Amount + $ivaAmount + $igtfAmount, 2);
        $totalAmount = round((float) ($records->sum('total_amount') ?: $calculatedTotal), 2);

        // Facturas de inicio y fin
        $firstInvoice = $records->first();
        $lastInvoice = $records->last();
        $firstNumber = $firstInvoice ? ($firstInvoice->invoice_number ?: ('#' . ($firstInvoice->fiscal_id ?: $firstInvoice->id))) : null;
        $lastNumber = $lastInvoice ? ($lastInvoice->invoice_number ?: ('#' . ($lastInvoice->fiscal_id ?: $lastInvoice->id))) : null;

        // Determinar número consecutivo de Reporte Z
        $reportNumber = $existing?->report_number;
        if (!$reportNumber) {
            if ($customReportNumber !== null) {
                $reportNumber = $customReportNumber;
            } else {
                $lastNumberInDb = $this->repository->getLastReportNumber();
                $reportNumber = $lastNumberInDb ? ($lastNumberInDb + 1) : self::DEFAULT_START_NUMBER;
            }
        }

        $openingTime = $firstInvoice && $firstInvoice->created_at ? Carbon::parse($firstInvoice->created_at)->format('H:i:s') : '08:00:00';
        $closingTime = $lastInvoice && $lastInvoice->created_at ? Carbon::parse($lastInvoice->created_at)->format('H:i:s') : '23:59:59';

        $isToday = ($date === Carbon::today()->format('Y-m-d'));

        // Verificar si ya se emitió exitosamente un comando REPORT_Z para esta fecha
        $hasSuccessfulZCommand = \App\Models\FiscalCommand::where('command', 'REPORT_Z')
            ->where('status', 'success')
            ->where(function ($q) use ($date) {
                $q->where('payload->target_date', $date)
                  ->orWhereDate('created_at', $date);
            })
            ->exists();

        if ($existing && in_array($existing->status, ['COMPROBADO', 'DISCREPANCIA', 'closed'])) {
            $status = $existing->status;
        } elseif ($hasSuccessfulZCommand) {
            $status = 'closed';
        } else {
            $status = $isToday ? 'open' : 'closed';
        }

        $data = [
            'report_number'        => $reportNumber,
            'report_date'          => $date,
            'opening_time'         => $openingTime,
            'closing_time'         => $closingTime,
            'first_invoice_number' => $firstNumber,
            'last_invoice_number'  => $lastNumber,
            'invoices_count'       => $invoicesCount,
            'exempt_amount'        => $exemptAmount,
            'base_16_amount'       => $base16Amount,
            'iva_amount'           => $ivaAmount,
            'igtf_base_amount'     => $igtfBaseAmount,
            'igtf_amount'          => $igtfAmount,
            'total_amount'         => $totalAmount,
            'status'               => $status,
        ];

        return $this->repository->updateOrCreateByDate($date, $data);
    }

    /**
     * Inicializa o crea el nuevo Reporte Z abierto para el siguiente ciclo/período fiscal.
     */
    public function openNextReport(?string $nextDate = null, ?int $nextReportNumber = null): FiscalZReport
    {
        $today = Carbon::today()->format('Y-m-d');
        $date = $nextDate ?: $today;

        $existing = $this->repository->findByDate($date);
        if ($existing) {
            return $existing;
        }

        if ($nextReportNumber === null) {
            $lastNumber = $this->repository->getLastReportNumber();
            $nextReportNumber = $lastNumber ? ($lastNumber + 1) : self::DEFAULT_START_NUMBER;
        }

        $data = [
            'report_number'        => $nextReportNumber,
            'report_date'          => $date,
            'opening_time'         => now()->format('H:i:s'),
            'closing_time'         => '23:59:59',
            'first_invoice_number' => null,
            'last_invoice_number'  => null,
            'invoices_count'       => 0,
            'exempt_amount'        => 0.00,
            'base_16_amount'       => 0.00,
            'iva_amount'           => 0.00,
            'igtf_base_amount'     => 0.00,
            'igtf_amount'          => 0.00,
            'total_amount'         => 0.00,
            'status'               => 'open',
        ];

        return $this->repository->updateOrCreateByDate($date, $data);
    }

    /**
     * Elimina un reporte Z por número.
     */
    public function deleteByNumber(int $number): bool
    {
        return $this->repository->deleteByNumber($number);
    }

    /**
     * Elimina un reporte Z por fecha.
     */
    public function deleteByDate(string $date): bool
    {
        return $this->repository->deleteByDate($date);
    }

    /**
     * Genera todos los reportes Z para los días de un mes y año dados.
     * Si backward es true, el día más reciente (ayer o fin de mes) tendrá el targetNumber (ej. 739 o 740)
     * y los días anteriores se numerarán hacia atrás (738, 737...).
     * 
     * @param int $year
     * @param int $month
     * @param int $targetNumber Número asignado para el último día procesado
     * @param bool $force Recalcular si ya existen
     * @param bool $backward Si es true, numera hacia atrás desde el último día
     * @param bool $includeToday Si es false (por defecto), solo genera hasta el día de ayer
     * @return \Illuminate\Support\Collection
     */
    public function generateForMonth(
        int $year,
        int $month,
        int $targetNumber = self::DEFAULT_START_NUMBER,
        bool $force = true,
        bool $backward = true,
        bool $includeToday = false
    ): \Illuminate\Support\Collection {
        $startDate = Carbon::create($year, $month, 1)->startOfDay();
        $endDate = $startDate->copy()->endOfMonth()->startOfDay();
        $today = Carbon::today()->startOfDay();
        $yesterday = Carbon::yesterday()->startOfDay();

        // Si es el mes actual y no se incluye hoy, solo generar hasta ayer
        if ($endDate->isAfter($today)) {
            $endDate = $includeToday ? $today : $yesterday;
        } elseif ($endDate->equalTo($today) && !$includeToday) {
            $endDate = $yesterday;
        }

        // Si la fecha de inicio es posterior a la de fin (ej. día 1 del mes cuando hoy es día 1 y no se incluye hoy)
        if ($startDate->isAfter($endDate)) {
            return collect();
        }

        // Construir la lista de fechas en orden cronológico (del día 1 al día N)
        $dates = [];
        $tempDate = $startDate->copy();
        while ($tempDate->lte($endDate)) {
            $dates[] = $tempDate->copy()->format('Y-m-d');
            $tempDate->addDay();
        }

        $totalDays = count($dates);
        $generated = collect();

        if ($totalDays === 0) {
            return $generated;
        }

        if ($backward) {
            // El último día (índice $totalDays - 1) recibe $targetNumber
            // El día con índice $i recibe $targetNumber - ($totalDays - 1 - $i)
            foreach ($dates as $index => $dateStr) {
                $assignedNumber = $targetNumber - ($totalDays - 1 - $index);
                $report = $this->generateForDate($dateStr, $assignedNumber, $force);
                $generated->push($report);
            }
        } else {
            // Numeración hacia adelante a partir de $targetNumber
            foreach ($dates as $index => $dateStr) {
                $assignedNumber = $targetNumber + $index;
                $report = $this->generateForDate($dateStr, $assignedNumber, $force);
                $generated->push($report);
            }
        }

        return $generated;
    }

    /**
     * Sube y verifica la imagen del reporte Z contra los datos del sistema usando Gemini.
     */
    public function verifyImageWithAi(int $id, \Illuminate\Http\UploadedFile $file): FiscalZReport
    {
        $report = $this->repository->findById($id);
        if (!$report) {
            throw new \Exception("Reporte Z no encontrado.");
        }

        // Guardar imagen
        $path = $file->store('z_reports', 'public');
        $report->image_path = $path;
        $report->save();

        // Obtener clave de Gemini de config o env
        $apiKey = config('services.gemini.api_key') 
            ?: config('services.telegram.gemini_api_key') 
            ?: env('GEMINI_API_KEY');

        if (!$apiKey) {
            throw new \Exception("La clave de API de Gemini (GEMINI_API_KEY) no está configurada en el servidor.");
        }

        $base64 = base64_encode(file_get_contents($file->path()));
        $mimeType = $file->getMimeType() ?: 'image/jpeg';

        $prompt = "Eres un auditor fiscal experto. Analiza minuciosamente la imagen del comprobante / ticket físico de corte fiscal Reporte Z adjunto y compáralo con los datos registrados en el sistema.\n\n"
            . "Datos registrados en el sistema:\n"
            . "- Nro Reporte Z: {$report->report_number}\n"
            . "- Fecha de emisión: {$report->report_date}\n"
            . "- Cantidad de facturas/documentos: {$report->invoices_count}\n"
            . "- Total Exento (Bs): " . number_format((float)$report->exempt_amount, 2, '.', '') . "\n"
            . "- Base Imponible 16% (Bs): " . number_format((float)$report->base_16_amount, 2, '.', '') . "\n"
            . "- Total IVA 16% (Bs): " . number_format((float)$report->iva_amount, 2, '.', '') . "\n"
            . "- Total IGTF 3% (Bs): " . number_format((float)$report->igtf_amount, 2, '.', '') . "\n"
            . "- Gran Total (Bs): " . number_format((float)$report->total_amount, 2, '.', '') . "\n\n"
            . "Instrucciones de auditoría:\n"
            . "1. Extrae cuidadosamente de la foto física los valores impresos: Nro de Reporte Z, Fecha, Cantidad de Facturas/Documentos, Ventas Exentas (E), Base Imponible (G / BI 16%), Impuesto IVA (16%), IGTF (3% / SPE) y Total General.\n"
            . "2. Compara cada campo con el sistema. Se considera discrepancia si hay una diferencia en montos mayor a 0.05 Bs (por posibles redondeos) o si fecha/número difieren.\n"
            . "3. Retorna estrictamente un objeto JSON plano con la siguiente estructura exacta:\n"
            . "{\n"
            . "  \"match\": true o false,\n"
            . "  \"notes\": \"Explicación clara y concisa en español indicando el resultado del análisis\",\n"
            . "  \"extracted_data\": {\n"
            . "    \"report_number\": <número entero o null>,\n"
            . "    \"report_date\": \"<YYYY-MM-DD o null>\",\n"
            . "    \"invoices_count\": <número entero o null>,\n"
            . "    \"exempt_amount\": <float o null>,\n"
            . "    \"base_16_amount\": <float o null>,\n"
            . "    \"iva_amount\": <float o null>,\n"
            . "    \"igtf_amount\": <float o null>,\n"
            . "    \"total_amount\": <float o null>\n"
            . "  },\n"
            . "  \"discrepancies\": [\n"
            . "    {\n"
            . "      \"field\": \"exempt_amount\",\n"
            . "      \"label\": \"Ventas Exentas\",\n"
            . "      \"system_value\": 60942.75,\n"
            . "      \"photo_value\": 58000.00,\n"
            . "      \"diff\": -2942.75\n"
            . "    }\n"
            . "  ]\n"
            . "}";

        // Modelos soportados en orden de prioridad
        $candidateModels = ['gemini-2.5-flash', 'gemini-2.0-flash', 'gemini-3.1-pro-preview'];
        $lastError = null;
        $response = null;

        foreach ($candidateModels as $model) {
            $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}";

            try {
                $res = \Illuminate\Support\Facades\Http::withHeaders([
                    'x-goog-api-key' => $apiKey,
                ])->timeout(35)->post($url, [
                    'contents' => [
                        [
                            'parts' => [
                                ['text' => $prompt],
                                [
                                    'inlineData' => [
                                        'mimeType' => $mimeType,
                                        'data' => $base64,
                                    ]
                                ]
                            ]
                        ]
                    ],
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                    ],
                ]);

                if ($res->successful()) {
                    $response = $res;
                    break;
                }

                $lastError = $res->body();
            } catch (\Exception $e) {
                $lastError = $e->getMessage();
            }
        }

        if (!$response || !$response->successful()) {
            throw new \Exception("Error al comunicarse con la IA de Gemini: " . ($lastError ?: 'Sin respuesta del modelo.'));
        }

        $aiData = $response->json();
        $text = $aiData['candidates'][0]['content']['parts'][0]['text'] ?? '{}';
        
        // Limpiar JSON si viene con backticks de markdown
        $text = preg_replace('/```json\s*(.*?)\s*```/is', '$1', $text);
        $text = trim($text);

        $result = json_decode($text, true) ?: [];
        $extractedData = is_array($result['extracted_data'] ?? null) ? $result['extracted_data'] : [];
        $discrepancies = is_array($result['discrepancies'] ?? null) ? $result['discrepancies'] : [];
        $notes = $result['notes'] ?? 'Comprobación finalizada.';

        // Verificación programática de discrepancias como salvaguarda
        $fieldComparisons = [
            'exempt_amount'   => ['label' => 'Ventas Exentas', 'sys' => (float)$report->exempt_amount],
            'base_16_amount'  => ['label' => 'Base Imponible 16%', 'sys' => (float)$report->base_16_amount],
            'iva_amount'      => ['label' => 'IVA 16%', 'sys' => (float)$report->iva_amount],
            'igtf_amount'     => ['label' => 'IGTF 3%', 'sys' => (float)$report->igtf_amount],
            'total_amount'    => ['label' => 'Total General', 'sys' => (float)$report->total_amount],
        ];

        foreach ($fieldComparisons as $fKey => $fMeta) {
            if (isset($extractedData[$fKey]) && is_numeric($extractedData[$fKey])) {
                $photoVal = round((float)$extractedData[$fKey], 2);
                $sysVal = round($fMeta['sys'], 2);
                if (abs($photoVal - $sysVal) > 0.05) {
                    $alreadyAdded = false;
                    foreach ($discrepancies as $d) {
                        if (($d['field'] ?? '') === $fKey) {
                            $alreadyAdded = true;
                            break;
                        }
                    }
                    if (!$alreadyAdded) {
                        $discrepancies[] = [
                            'field'        => $fKey,
                            'label'        => $fMeta['label'],
                            'system_value' => $sysVal,
                            'photo_value'  => $photoVal,
                            'diff'         => round($photoVal - $sysVal, 2),
                        ];
                    }
                }
            }
        }

        $discrepancies = array_values(array_filter($discrepancies, function ($d) {
            return ($d['field'] ?? '') !== 'report_date';
        }));

        $isMatch = empty($discrepancies) && (bool)($result['match'] ?? false);

        $payloadToStore = [
            'match'          => $isMatch,
            'notes'          => $notes,
            'extracted_data' => $extractedData,
            'discrepancies'  => $discrepancies,
            'verified_at'    => now()->toIso8601String(),
        ];

        $report->ai_verification_notes = json_encode($payloadToStore, JSON_UNESCAPED_UNICODE);
        $report->status = $isMatch ? 'COMPROBADO' : 'DISCREPANCIA';
        $report->save();

        return $report;
    }

    /**
     * Crea un archivo ZIP temporal con todas las imágenes de los reportes Z del período solicitado.
     * 
     * @param array $filters
     * @return string|null Ruta del archivo ZIP generado o null si no hay imágenes
     */
    public function createImagesZip(array $filters): ?string
    {
        $reports = $this->repository->getWithImages($filters);

        if ($reports->isEmpty()) {
            return null;
        }

        $tempFile = tempnam(sys_get_temp_dir(), 'z_reports_zip_');
        $zipPath = $tempFile . '.zip';
        @unlink($tempFile);

        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \Exception("No se pudo crear el archivo ZIP para las imágenes de Reportes Z.");
        }

        $filesAdded = 0;
        $disk = \Illuminate\Support\Facades\Storage::disk('public');

        foreach ($reports as $report) {
            $imagePath = $report->image_path;
            if (!$imagePath) {
                continue;
            }

            if ($disk->exists($imagePath)) {
                $fileContents = $disk->get($imagePath);
                $ext = pathinfo($imagePath, PATHINFO_EXTENSION) ?: 'jpg';
                $reportNum = $report->report_number ? 'Z' . str_pad((string)$report->report_number, 6, '0', STR_PAD_LEFT) : 'Z000000';
                $filenameInsideZip = "{$reportNum}.{$ext}";

                $zip->addFromString($filenameInsideZip, $fileContents);
                $filesAdded++;
            }
        }

        $zip->close();

        if ($filesAdded === 0) {
            @unlink($zipPath);
            return null;
        }

        return $zipPath;
    }

    /**
     * Edita el número de Reporte Z, el rango de facturas, recalcula montos basados en dicho rango
     * y propaga automáticamente la actualización al Libro de Ventas abierto.
     */
    public function updateRangeAndRecalculate(int $id, array $data): FiscalZReport
    {
        $report = $this->repository->findById($id);
        if (!$report) {
            throw new \DomainException("Reporte Z no encontrado con ID {$id}.");
        }

        $oldReportNumber = (int) $report->report_number;
        $newReportNumber = isset($data['report_number']) && $data['report_number'] !== ''
            ? (int) $data['report_number']
            : $oldReportNumber;
        $resequenceSubsequent = (bool) ($data['resequence_subsequent'] ?? false);

        if ($newReportNumber < 1) {
            throw new \DomainException("El número de Reporte Z debe ser mayor o igual a 1.");
        }

        $firstInvoice = trim((string) ($data['first_invoice_number'] ?? ''));
        $lastInvoice = trim((string) ($data['last_invoice_number'] ?? ''));
        $hasRange = $firstInvoice !== '' && $lastInvoice !== '';
        $shouldRecalculate = (bool) ($data['recalculate'] ?? true);
        $cascadeInvoices = (bool) ($data['cascade_subsequent_invoices'] ?? true);

        $exempt = (float) $report->exempt_amount;
        $base16 = (float) $report->base_16_amount;
        $iva16 = (float) $report->iva_amount;
        $igtf = (float) $report->igtf_amount;
        $total = (float) $report->total_amount;
        $invoicesCount = (int) $report->invoices_count;

        if ($shouldRecalculate && $hasRange) {
            $recalculated = $this->recalculateAmountsFromRange($report, $firstInvoice, $lastInvoice);
            if ($recalculated !== null) {
                $invoicesCount = $recalculated['invoices_count'];
                $exempt = $recalculated['exempt_amount'];
                $base16 = $recalculated['base_16_amount'];
                $iva16 = $recalculated['iva_amount'];
                $igtf = $recalculated['igtf_amount'];
                $total = $recalculated['total_amount'];
            }
        } elseif (!$shouldRecalculate) {
            // Solo si se desactiva el recálculo automático se toman los montos manuales
            if (isset($data['exempt_amount'])) {
                $exempt = round((float) $data['exempt_amount'], 2);
            }
            if (isset($data['base_16_amount'])) {
                $base16 = round((float) $data['base_16_amount'], 2);
            }
            if (isset($data['iva_amount'])) {
                $iva16 = round((float) $data['iva_amount'], 2);
            }
            if (isset($data['igtf_amount'])) {
                $igtf = round((float) $data['igtf_amount'], 2);
            }
            if (isset($data['total_amount'])) {
                $total = round((float) $data['total_amount'], 2);
            } else {
                $total = round($exempt + $base16 + $iva16 + $igtf, 2);
            }
        }

        $affectedBooks = collect();

        DB::transaction(function () use (
            $report,
            $oldReportNumber,
            $newReportNumber,
            $resequenceSubsequent,
            $cascadeInvoices,
            $shouldRecalculate,
            $firstInvoice,
            $lastInvoice,
            $invoicesCount,
            $exempt,
            $base16,
            $iva16,
            $igtf,
            $total,
            &$affectedBooks
        ) {
            if ($newReportNumber !== $oldReportNumber) {
                $this->applyReportNumberChange($report, $newReportNumber, $resequenceSubsequent, $affectedBooks);
            }

            $report->update([
                'first_invoice_number' => $firstInvoice !== '' ? $firstInvoice : $report->first_invoice_number,
                'last_invoice_number'  => $lastInvoice !== '' ? $lastInvoice : $report->last_invoice_number,
                'invoices_count'       => $invoicesCount,
                'exempt_amount'        => $exempt,
                'base_16_amount'       => $base16,
                'iva_amount'           => $iva16,
                'igtf_amount'          => $igtf,
                'total_amount'         => $total,
            ]);

            $this->syncSalesBookEntries($report, $oldReportNumber, $affectedBooks);

            // Propagar en cascada la factura inicial siguiente a los reportes posteriores
            if ($cascadeInvoices && trim((string) $report->last_invoice_number) !== '') {
                $this->cascadeSubsequentInvoiceRanges($report, $shouldRecalculate, $affectedBooks);
            }
        });

        // Recalcular totales en cada libro de ventas impactado
        $salesRepo = app(\App\Contracts\SalesBookContract::class);
        foreach ($affectedBooks as $affectedBook) {
            $salesRepo->recalculateTotals($affectedBook);
        }

        return $report->fresh();
    }

    /**
     * Recalcula los montos y cantidad de documentos de un Reporte Z según un rango de facturas.
     *
     * @return array<string, float|int>|null
     */
    protected function recalculateAmountsFromRange(FiscalZReport $report, string $firstInvoice, string $lastInvoice): ?array
    {
        $cleanFirst = (int) preg_replace('/\D/', '', $firstInvoice);
        $cleanLast = (int) preg_replace('/\D/', '', $lastInvoice);
        $reportDate = $report->report_date ? Carbon::parse($report->report_date)->format('Y-m-d') : null;

        // Consultar facturas en ventana de fechas o por coincidencia directa de rango
        $candidates = FiscalHistory::query()
            ->where(function ($q) use ($reportDate, $firstInvoice, $lastInvoice) {
                if ($reportDate) {
                    $startWindow = Carbon::parse($reportDate)->subDays(3)->startOfDay();
                    $endWindow = Carbon::parse($reportDate)->addDays(3)->endOfDay();
                    $q->whereBetween('invoice_date', [$startWindow, $endWindow])
                      ->orWhereBetween('created_at', [$startWindow, $endWindow]);
                }
                if (!empty($firstInvoice) && !empty($lastInvoice)) {
                    $q->orWhereBetween('invoice_number', [$firstInvoice, $lastInvoice]);
                }
            })
            ->get();

        $records = $candidates->filter(function ($row) use ($cleanFirst, $cleanLast, $firstInvoice, $lastInvoice) {
            $rawInv = (string) ($row->invoice_number ?: $row->fiscal_id ?: '');
            $num = (int) preg_replace('/\D/', '', $rawInv);
            if ($cleanFirst > 0 && $cleanLast >= $cleanFirst) {
                return ($num >= $cleanFirst && $num <= $cleanLast);
            }
            return (!empty($rawInv) && $rawInv >= $firstInvoice && $rawInv <= $lastInvoice);
        });

        if ($records->isEmpty()) {
            return null;
        }

        $exempt = round((float) $records->sum('exempt_amount'), 2);
        $base16 = round((float) $records->sum('taxable_amount'), 2);
        $iva16 = round((float) $records->sum('iva_amount'), 2);
        $igtf = round((float) $records->sum('spe_surcharge_amount'), 2);

        return [
            'invoices_count' => $records->count(),
            'exempt_amount'  => $exempt,
            'base_16_amount' => $base16,
            'iva_amount'     => $iva16,
            'igtf_amount'    => $igtf,
            'total_amount'   => round($exempt + $base16 + $iva16 + $igtf, 2),
        ];
    }

    /**
     * Sincroniza los valores de un Reporte Z hacia sus entradas en Libros de Ventas abiertos.
     */
    protected function syncSalesBookEntries(
        FiscalZReport $report,
        int $oldReportNumber,
        \Illuminate\Support\Collection $affectedBooks
    ): void {
        $salesEntries = \App\Models\SalesBookEntry::where(function ($q) use ($report, $oldReportNumber) {
            $q->where('fiscal_z_report_id', $report->id)
              ->orWhere(function ($q2) use ($oldReportNumber) {
                  $q2->where('z_report_number', (string) $oldReportNumber)
                     ->where('document_type', 'REPORTE Z');
              });
        })->get();

        foreach ($salesEntries as $entry) {
            $book = $entry->salesBook;
            if ($book && $book->isOpen()) {
                $exempt = (float) $report->exempt_amount;
                $base16 = (float) $report->base_16_amount;
                $iva16 = (float) $report->iva_amount;
                $igtf = (float) $report->igtf_amount;

                // Total ventas con IVA en SENIAT excluye IGTF
                $totalSalesWithVat = round($exempt + $base16 + $iva16, 2);

                $entry->update([
                    'z_report_number'       => (string) $report->report_number,
                    'z_first_invoice'       => $report->first_invoice_number ?: $entry->z_first_invoice,
                    'z_last_invoice'        => $report->last_invoice_number ?: $entry->z_last_invoice,
                    'non_taxable_sales'     => $exempt,
                    'taxpayer_taxable_base' => $base16,
                    'taxpayer_aliquot'      => $base16 > 0 ? 0.16 : 0.00,
                    'taxpayer_vat'          => $iva16,
                    'total_sales_with_vat'  => $totalSalesWithVat,
                    'igtf_amount'           => $igtf,
                ]);

                if (!$affectedBooks->contains('id', $book->id)) {
                    $affectedBooks->push($book);
                }
            }
        }
    }

    /**
     * Propaga en cascada la factura inicial de los reportes posteriores a partir de la factura final del reporte editado.
     */
    protected function cascadeSubsequentInvoiceRanges(
        FiscalZReport $baseReport,
        bool $shouldRecalculate,
        \Illuminate\Support\Collection $affectedBooks
    ): void {
        $baseDate = $baseReport->report_date ? Carbon::parse($baseReport->report_date)->format('Y-m-d') : null;

        $subsequentReports = FiscalZReport::query()
            ->where('id', '!=', $baseReport->id)
            ->when($baseDate, function ($q) use ($baseDate, $baseReport) {
                $q->where(function ($sub) use ($baseDate, $baseReport) {
                    $sub->whereDate('report_date', '>', $baseDate)
                        ->orWhere(function ($sameDay) use ($baseDate, $baseReport) {
                            $sameDay->whereDate('report_date', '=', $baseDate)
                                    ->where('id', '>', $baseReport->id);
                        });
                });
            }, fn ($q) => $q->where('id', '>', $baseReport->id))
            ->orderBy('report_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $prevLastInvoice = trim((string) ($baseReport->last_invoice_number ?? ''));

        foreach ($subsequentReports as $subReport) {
            if ($prevLastInvoice === '') {
                break;
            }

            $oldFirst = trim((string) ($subReport->first_invoice_number ?? ''));
            $oldLast = trim((string) ($subReport->last_invoice_number ?? ''));

            // Omitir días sin actividad fiscal para no asignar rangos ficticios
            if ($oldFirst === '' && $oldLast === '' && (int) $subReport->invoices_count === 0) {
                continue;
            }

            $expectedFirst = $this->incrementInvoiceNumber($prevLastInvoice, 1);
            $newLast = $oldLast;

            if ($newLast !== '') {
                $expectedFirstNum = (int) preg_replace('/\D/', '', $expectedFirst);
                $oldFirstNum = (int) preg_replace('/\D/', '', $oldFirst);
                $currentLastNum = (int) preg_replace('/\D/', '', $newLast);

                // Si la factura final del día siguiente quedó por debajo de la nueva inicial, desplazar manteniendo el tamaño del rango
                if ($expectedFirstNum > 0 && $currentLastNum > 0 && $currentLastNum < $expectedFirstNum) {
                    $span = ($oldFirstNum > 0 && $currentLastNum >= $oldFirstNum) ? ($currentLastNum - $oldFirstNum) : 0;
                    $newLast = $this->incrementInvoiceNumber($expectedFirst, $span);
                }
            }

            $updatePayload = [
                'first_invoice_number' => $expectedFirst,
            ];

            if ($newLast !== '') {
                $updatePayload['last_invoice_number'] = $newLast;
                if ($shouldRecalculate) {
                    $recalculated = $this->recalculateAmountsFromRange($subReport, $expectedFirst, $newLast);
                    if ($recalculated !== null) {
                        $updatePayload = array_merge($updatePayload, $recalculated);
                    }
                }
            }

            $subReport->update($updatePayload);
            $this->syncSalesBookEntries($subReport, (int) $subReport->report_number, $affectedBooks);

            // Si el reporte siguiente no tiene factura final aún, no es posible inferir los posteriores
            $prevLastInvoice = $newLast;
        }
    }

    /**
     * Incrementa la parte numérica de un número de factura conservando prefijo y ceros a la izquierda.
     */
    protected function incrementInvoiceNumber(string $invoiceNumber, int $step = 1): string
    {
        if (preg_match('/^(.*?)(\d+)$/', trim($invoiceNumber), $matches)) {
            $prefix = $matches[1];
            $digits = $matches[2];
            $nextNum = max(0, (int) $digits + $step);
            $padded = str_pad((string) $nextNum, strlen($digits), '0', STR_PAD_LEFT);

            return $prefix . $padded;
        }

        return $invoiceNumber;
    }

    /**
     * Actualiza el número de Reporte Z validando unicidad y renumerando reportes posteriores si se solicita.
     */
    protected function applyReportNumberChange(
        FiscalZReport $report,
        int $newReportNumber,
        bool $resequenceSubsequent,
        \Illuminate\Support\Collection $affectedBooks
    ): void {
        if (!$resequenceSubsequent) {
            $exists = FiscalZReport::where('report_number', $newReportNumber)
                ->where('id', '!=', $report->id)
                ->exists();

            if ($exists) {
                throw new \DomainException("El número de Reporte Z #{$newReportNumber} ya está asignado a otro reporte.");
            }

            $report->update(['report_number' => $newReportNumber]);
            return;
        }

        $reportDate = $report->report_date ? Carbon::parse($report->report_date)->format('Y-m-d') : null;

        // Obtener el reporte actual y todos los posteriores ordenados cronológicamente
        $targets = FiscalZReport::query()
            ->where(function ($q) use ($report, $reportDate) {
                $q->where('id', $report->id);
                if ($reportDate) {
                    $q->orWhereDate('report_date', '>', $reportDate);
                }
            })
            ->orderBy('report_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $targetIds = $targets->pluck('id')->all();
        $endNumber = $newReportNumber + $targets->count() - 1;

        $conflict = FiscalZReport::whereNotIn('id', $targetIds)
            ->whereBetween('report_number', [$newReportNumber, $endNumber])
            ->first();

        if ($conflict) {
            throw new \DomainException("El número de Reporte Z #{$conflict->report_number} ya está asignado a un reporte anterior.");
        }

        // Desplazar temporalmente para evitar colisiones con el índice único durante la renumeración
        $tempBase = ((int) (FiscalZReport::max('report_number') ?? 0)) + 100000;
        foreach ($targets as $idx => $target) {
            $target->update(['report_number' => $tempBase + $idx]);
        }

        foreach ($targets as $idx => $target) {
            $assignedNumber = $newReportNumber + $idx;
            $oldNum = (int) $target->getOriginal('report_number');
            $target->update(['report_number' => $assignedNumber]);

            if ($target->id !== $report->id) {
                $entries = \App\Models\SalesBookEntry::where('fiscal_z_report_id', $target->id)->get();
                foreach ($entries as $entry) {
                    $book = $entry->salesBook;
                    if ($book && $book->isOpen()) {
                        $entry->update(['z_report_number' => (string) $assignedNumber]);
                        if (!$affectedBooks->contains('id', $book->id)) {
                            $affectedBooks->push($book);
                        }
                    }
                }
            }
        }

        $report->refresh();
    }
}
