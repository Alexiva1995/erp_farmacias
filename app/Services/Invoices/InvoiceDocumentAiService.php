<?php

declare(strict_types=1);

namespace App\Services\Invoices;

use App\Services\Ai\GeminiClientService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Servicio para extraer encabezado y renglones de facturas de compra (PDF o imagen)
 * usando Gemini multimodal y devolver un arreglo compatible con InvoicesJsonImportService.
 */
class InvoiceDocumentAiService
{
    private const REQUEST_TIMEOUT_SECONDS = 120;
    private const MAX_OUTPUT_TOKENS = 16384;
    private const ARITHMETIC_TOLERANCE = 0.50;

    /**
     * @var array<int, string>
     */
    private const SUPPORTED_MIME_TYPES = [
        'application/pdf',
        'image/jpeg',
        'image/jpg',
        'image/png',
        'image/webp',
    ];

    public function __construct(
        private readonly GeminiClientService $geminiClient
    ) {}

    /**
     * Extrae una o varias facturas desde un archivo PDF o imagen.
     *
     * @return array{
     *     invoices: array<int, array<string, mixed>>,
     *     warnings: array<int, string>,
     *     model_used: string|null
     * }
     */
    public function extractFromFile(string $filePath, ?string $mimeType = null, ?string $tempFileToken = null): array
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new RuntimeException('No se pudo leer el archivo de factura para analizar con IA.');
        }

        if (!$this->geminiClient->isConfigured()) {
            throw new RuntimeException('La integración de Gemini no está configurada o está deshabilitada en Configuración → Inteligencia Artificial.');
        }

        $resolvedMime = $this->resolveMimeType($filePath, $mimeType);
        $rawBytes = file_get_contents($filePath);
        if ($rawBytes === false || $rawBytes === '') {
            throw new RuntimeException('El archivo de factura está vacío o no pudo leerse.');
        }

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $this->buildPrompt()],
                        [
                            'inlineData' => [
                                'mimeType' => $resolvedMime,
                                'data' => base64_encode($rawBytes),
                            ],
                        ],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.1,
                'maxOutputTokens' => self::MAX_OUTPUT_TOKENS,
                'responseMimeType' => 'application/json',
                'responseSchema' => $this->buildResponseSchema(),
            ],
        ];

        $result = $this->geminiClient->generateContent(
            $payload,
            null,
            self::REQUEST_TIMEOUT_SECONDS,
            true
        );

        if (!$result['ok'] || !is_array($result['json'])) {
            $error = $result['error'] ?? 'Respuesta inválida de Gemini al analizar el documento.';
            Log::warning('InvoiceDocumentAiService: fallo en extracción de factura.', [
                'file' => basename($filePath),
                'mime' => $resolvedMime,
                'error' => $error,
            ]);

            throw new RuntimeException('No se pudo extraer la factura con IA: ' . $error);
        }

        $rawInvoices = $this->extractInvoiceList($result['json']);
        if (empty($rawInvoices)) {
            throw new RuntimeException('La IA no detectó facturas válidas en el documento subido.');
        }

        $warnings = [];
        $normalizedInvoices = [];

        foreach ($rawInvoices as $index => $rawInvoice) {
            if (!is_array($rawInvoice)) {
                continue;
            }

            $normalized = $this->normalizeAndValidateInvoice($rawInvoice, $index, $warnings);
            if ($tempFileToken !== null && $tempFileToken !== '') {
                $normalized['temp_file_token'] = $tempFileToken;
            }
            $normalizedInvoices[] = $normalized;
        }

        if (empty($normalizedInvoices)) {
            throw new RuntimeException('No se pudieron normalizar los datos extraídos por la IA.');
        }

        return [
            'invoices' => $normalizedInvoices,
            'warnings' => array_values(array_unique($warnings)),
            'model_used' => $result['model_used'],
        ];
    }

    /**
     * Construye el prompt estricto de extracción para facturas de compra (incluye PDF multipágina).
     */
    private function buildPrompt(): string
    {
        return implode("\n", [
            'Eres un sistema experto en digitalización de facturas de compra (farmacias y comercios en Venezuela y Colombia).',
            'Analiza TODAS las páginas del documento adjunto (PDF o imagen) sin omitir ningún renglón ni resumir ítems.',
            'Extrae la(s) factura(s) y devuélvelas estrictamente según el esquema JSON indicado.',
            '',
            'REGLAS DE NORMALIZACIÓN:',
            '1. Números: convierte formato venezolano/europeo (ej. "1.234,56" → 1234.56) a decimal estándar con punto.',
            '2. Fechas: convierte siempre a formato ISO YYYY-MM-DD. Para vencimiento de lote con mes/año (ej. "05/28" o "05-2028"), usa el último día de ese mes (ej. "2028-05-31"). Si no existe un dato, usa cadena vacía "".',
            '3. Moneda: devuelve estrictamente "Bs", "USD" o "COP". Identifica según el símbolo/texto (Bs, Bs.S, VES, VED → "Bs"; USD, US$, $ → "USD"; COP, Pesos → "COP").',
            '4. Tasa de cambio: si aparece tasa BCV / cambio impresa, inclúyela en exchange_rate; si no aparece, usa 0.',
            '5. RIF: limpia espacios extra y guiones innecesarios manteniendo la letra inicial y dígitos (ej. "J-12345678-9" → "J123456789").',
            '6. Renglones (items):',
            '   - Extrae cada línea de producto de TODAS las páginas en el orden en que aparecen.',
            '   - Si la factura tiene código de barras (EAN/UPC), colócalo en "barcode"; si no, "".',
            '   - Si tiene código interno del proveedor, colócalo en "supplier_code"; si no, "".',
            '   - "description": nombre completo y presentación del producto tal como figura en la factura.',
            '   - "tax_enabled": true si el renglón grava IVA (ej. marcado con (G), IVA 16% o no exento), false si es exento (ej. (E)).',
            '   - "unit_cost_bs" y "total_cost_bs": usa el costo unitario y total en la moneda de la factura (aunque el nombre del campo termine en _bs).',
            '7. Totales:',
            '   - "exempt_amount": base exenta. Si no hay, 0.',
            '   - "taxable_base": base imponible gravada. Si no hay, 0.',
            '   - "tax_amount": monto total de IVA. Si no hay, 0.',
            '   - "total_amount": total final de la factura en su moneda.',
            '   - "total_usd": si la factura indica el equivalente en dólares, inclúyelo; si no, 0.',
            '8. Si no se visualiza "control_number", coloca cadena vacía "".',
            '9. No inventes datos que no estén en el documento.',
        ]);
    }

    /**
     * Esquema JSON estricto alineado 1:1 con InvoicesJsonImportService.
     *
     * @return array<string, mixed>
     */
    private function buildResponseSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'invoices' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'supplier_name' => ['type' => 'string'],
                            'supplier_rif' => ['type' => 'string'],
                            'invoice_number' => ['type' => 'string'],
                            'control_number' => ['type' => 'string'],
                            'created_invoice_date' => ['type' => 'string'],
                            'exp_date' => ['type' => 'string'],
                            'currency' => ['type' => 'string'],
                            'exchange_rate' => ['type' => 'number'],
                            'exempt_amount' => ['type' => 'number'],
                            'taxable_base' => ['type' => 'number'],
                            'tax_amount' => ['type' => 'number'],
                            'total_amount' => ['type' => 'number'],
                            'total_usd' => ['type' => 'number'],
                            'items' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'supplier_code' => ['type' => 'string'],
                                        'barcode' => ['type' => 'string'],
                                        'description' => ['type' => 'string'],
                                        'quantity' => ['type' => 'number'],
                                        'lot_number' => ['type' => 'string'],
                                        'expiration_date' => ['type' => 'string'],
                                        'unit_cost_bs' => ['type' => 'number'],
                                        'total_cost_bs' => ['type' => 'number'],
                                        'tax_enabled' => ['type' => 'boolean'],
                                    ],
                                    'required' => [
                                        'description',
                                        'quantity',
                                        'unit_cost_bs',
                                        'total_cost_bs',
                                        'tax_enabled',
                                    ],
                                ],
                            ],
                        ],
                        'required' => [
                            'supplier_name',
                            'invoice_number',
                            'created_invoice_date',
                            'currency',
                            'total_amount',
                            'items',
                        ],
                    ],
                ],
            ],
            'required' => ['invoices'],
        ];
    }

    /**
     * Obtiene la lista de facturas aunque el modelo devuelva el objeto plano sin envolver en "invoices".
     *
     * @param array<string, mixed> $decoded
     * @return array<int, mixed>
     */
    private function extractInvoiceList(array $decoded): array
    {
        if (isset($decoded['invoices']) && is_array($decoded['invoices'])) {
            return $decoded['invoices'];
        }

        if (array_is_list($decoded)) {
            return $decoded;
        }

        if (isset($decoded['invoice_number']) || isset($decoded['items'])) {
            return [$decoded];
        }

        return [];
    }

    /**
     * Normaliza montos/fechas y ejecuta post-validación aritmética de encabezado y renglones.
     *
     * @param array<string, mixed> $raw
     * @param array<int, string> $warnings
     * @return array<string, mixed>
     */
    private function normalizeAndValidateInvoice(array $raw, int $index, array &$warnings): array
    {
        $invoiceNumber = trim((string) ($raw['invoice_number'] ?? ''));
        $label = $invoiceNumber !== '' ? "#{$invoiceNumber}" : ('#' . ($index + 1));

        $createdDate = $this->normalizeDate((string) ($raw['created_invoice_date'] ?? ''));
        if ($createdDate === '') {
            $createdDate = date('Y-m-d');
            $warnings[] = "IA factura {$label}: no se detectó fecha de emisión; se asignó la fecha actual ({$createdDate}).";
        }

        $expDate = $this->normalizeDate((string) ($raw['exp_date'] ?? ''));
        if ($expDate === '') {
            $expDate = Carbon::parse($createdDate)->addMonthNoOverflow()->format('Y-m-d');
        }

        $exemptAmount = round($this->toFloat($raw['exempt_amount'] ?? 0), 2);
        $taxableBase = round($this->toFloat($raw['taxable_base'] ?? 0), 2);
        $taxAmount = round($this->toFloat($raw['tax_amount'] ?? 0), 2);
        $totalAmount = round($this->toFloat($raw['total_amount'] ?? 0), 2);
        $exchangeRate = round($this->toFloat($raw['exchange_rate'] ?? 0), 4);
        $totalUsd = round($this->toFloat($raw['total_usd'] ?? 0), 2);

        $rawItems = is_array($raw['items'] ?? null) ? $raw['items'] : [];
        $items = [];
        $itemsSum = 0.0;

        foreach ($rawItems as $itemIndex => $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }

            $quantity = $this->toFloat($rawItem['quantity'] ?? 0);
            $unitCost = $this->toFloat($rawItem['unit_cost_bs'] ?? $rawItem['unit_cost'] ?? 0);
            $totalCost = $this->toFloat($rawItem['total_cost_bs'] ?? $rawItem['total_cost'] ?? 0);

            // Recalcular costo unitario o total cuando alguno venga vacío y sea consistente con la cantidad
            if ($quantity > 0) {
                if ($unitCost <= 0 && $totalCost > 0) {
                    $unitCost = $totalCost / $quantity;
                } elseif ($totalCost <= 0 && $unitCost > 0) {
                    $totalCost = $unitCost * $quantity;
                } elseif ($unitCost > 0 && $totalCost > 0) {
                    $expectedLine = $unitCost * $quantity;
                    if (abs($expectedLine - $totalCost) > self::ARITHMETIC_TOLERANCE) {
                        $warnings[] = "IA factura {$label}, renglón #" . ($itemIndex + 1)
                            . ': cantidad × costo unitario (' . number_format($expectedLine, 2, '.', '')
                            . ') difiere del total leído (' . number_format($totalCost, 2, '.', '') . ').';
                    }
                }
            }

            $unitCost = round($unitCost, 2);
            $totalCost = round($totalCost, 2);
            $itemsSum += $totalCost;

            $items[] = [
                'supplier_code' => trim((string) ($rawItem['supplier_code'] ?? '')),
                'barcode' => trim((string) ($rawItem['barcode'] ?? '')),
                'description' => trim((string) ($rawItem['description'] ?? '')),
                'quantity' => $quantity,
                'lot_number' => trim((string) ($rawItem['lot_number'] ?? '')),
                'expiration_date' => $this->normalizeDate((string) ($rawItem['expiration_date'] ?? '')),
                'unit_cost_bs' => $unitCost,
                'total_cost_bs' => $totalCost,
                'tax_enabled' => (bool) ($rawItem['tax_enabled'] ?? false),
            ];
        }

        if (empty($items)) {
            $warnings[] = "IA factura {$label}: no se detectaron renglones de productos.";
        }

        $itemsSum = round($itemsSum, 2);
        $subtotalHeader = round($exemptAmount + $taxableBase, 2);
        $calculatedTotal = round($subtotalHeader + $taxAmount, 2);

        // Si el total no vino pero sí los componentes, calcularlo
        if ($totalAmount <= 0 && $calculatedTotal > 0) {
            $totalAmount = $calculatedTotal;
            $warnings[] = "IA factura {$label}: total no detectado en el documento; se calculó como {$totalAmount}.";
        } elseif ($totalAmount <= 0 && $itemsSum > 0) {
            $totalAmount = $itemsSum;
            $warnings[] = "IA factura {$label}: total no detectado; se estimó sumando renglones ({$itemsSum}).";
        }

        // Verificar cuadre entre exento + base imponible + IVA y el total
        if ($calculatedTotal > 0 && $totalAmount > 0 && abs($calculatedTotal - $totalAmount) > self::ARITHMETIC_TOLERANCE) {
            $warnings[] = "IA factura {$label}: exento + base + IVA (" . number_format($calculatedTotal, 2, '.', '')
                . ') no cuadra con el total extraído (' . number_format($totalAmount, 2, '.', '') . '). Revise los montos.';
        }

        // Verificar cuadre entre suma de renglones y subtotal (exento + base)
        if ($subtotalHeader > 0 && $itemsSum > 0 && abs($itemsSum - $subtotalHeader) > self::ARITHMETIC_TOLERANCE) {
            $warnings[] = "IA factura {$label}: la suma de renglones (" . number_format($itemsSum, 2, '.', '')
                . ') difiere del subtotal exento + base (' . number_format($subtotalHeader, 2, '.', '') . '). Verifique si faltó algún renglón.';
        }

        return [
            'supplier_name' => trim((string) ($raw['supplier_name'] ?? '')),
            'supplier_rif' => $this->normalizeRif((string) ($raw['supplier_rif'] ?? '')),
            'invoice_number' => $invoiceNumber,
            'control_number' => trim((string) ($raw['control_number'] ?? '')),
            'created_invoice_date' => $createdDate,
            'exp_date' => $expDate,
            'payment_date' => $expDate,
            'currency' => trim((string) ($raw['currency'] ?? 'Bs')),
            'exchange_rate' => $exchangeRate,
            'exempt_amount' => $exemptAmount,
            'taxable_base' => $taxableBase,
            'tax_amount' => $taxAmount,
            'total_amount' => $totalAmount,
            'total_usd' => $totalUsd,
            'items' => $items,
        ];
    }

    private function resolveMimeType(string $filePath, ?string $mimeType): string
    {
        $detected = strtolower(trim((string) ($mimeType ?: mime_content_type($filePath))));

        if ($detected === 'image/jpg') {
            return 'image/jpeg';
        }

        if (in_array($detected, self::SUPPORTED_MIME_TYPES, true)) {
            return $detected;
        }

        $extension = strtolower((string) pathinfo($filePath, PATHINFO_EXTENSION));
        return match ($extension) {
            'pdf' => 'application/pdf',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => throw new RuntimeException("Formato de archivo no soportado para análisis con IA: {$extension}"),
        };
    }

    private function toFloat(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (!is_string($value)) {
            return 0.0;
        }

        $clean = trim($value);
        if ($clean === '') {
            return 0.0;
        }

        $clean = preg_replace('/[^0-9,.\-]/', '', $clean) ?? '';
        if ($clean === '') {
            return 0.0;
        }

        // Manejar separador decimal cuando ambos símbolos están presentes
        if (str_contains($clean, ',') && str_contains($clean, '.')) {
            if (strrpos($clean, ',') > strrpos($clean, '.')) {
                $clean = str_replace('.', '', $clean);
                $clean = str_replace(',', '.', $clean);
            } else {
                $clean = str_replace(',', '', $clean);
            }
        } elseif (str_contains($clean, ',')) {
            $clean = str_replace(',', '.', $clean);
        }

        return is_numeric($clean) ? (float) $clean : 0.0;
    }

    private function normalizeDate(string $value): string
    {
        $clean = trim($value);
        if ($clean === '') {
            return '';
        }

        if (preg_match('/^(\d{2})[-\/](\d{2})$/', $clean, $matches)) {
            $month = (int) $matches[1];
            $year = 2000 + (int) $matches[2];
            if ($month >= 1 && $month <= 12) {
                return Carbon::createFromDate($year, $month, 1)->endOfMonth()->format('Y-m-d');
            }
        }

        try {
            return Carbon::parse($clean)->format('Y-m-d');
        } catch (\Throwable) {
            return '';
        }
    }

    private function normalizeRif(string $rif): string
    {
        return preg_replace('/[^A-Z0-9]/', '', mb_strtoupper(trim($rif))) ?? '';
    }
}
