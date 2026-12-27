<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Ai\GeminiClientService;
use Illuminate\Support\Facades\Log;

class GeminiService
{
    public function __construct(
        private readonly ?GeminiClientService $client = null
    ) {}

    private function getClient(): GeminiClientService
    {
        return $this->client ?? app(GeminiClientService::class);
    }

    /**
     * Analizar la imagen de la factura en base64 y extraer la información estructurada.
     */
    public function analyzeInvoice(string $imagePath): ?array
    {
        $client = $this->getClient();
        if (!$client->isConfigured()) {
            Log::error('[GeminiService] No hay API Key de Gemini configurada en BD (general_settings).');
            return null;
        }

        if (!file_exists($imagePath)) {
            Log::error("[GeminiService] El archivo de imagen no existe en la ruta: {$imagePath}");
            return null;
        }

        try {
            $imageData = base64_encode(file_get_contents($imagePath));
            $mimeType = mime_content_type($imagePath) ?: 'image/jpeg';

            $prompt = "Analiza esta imagen que corresponde a una factura de compra. Extrae la información y devuélvela estrictamente en formato JSON con los siguientes campos:\n"
                . "- supplier_name: Nombre o Razón Social del Proveedor.\n"
                . "- supplier_rif: RIF, NIT, RUT o identificación tributaria del proveedor (sin guiones ni puntos si es posible, o limpia el formato).\n"
                . "- invoice_number: Número de factura.\n"
                . "- control_number: Número de control (si no tiene, usa el mismo número de factura o '0').\n"
                . "- currency: Moneda de la factura. Debe ser estrictamente uno de estos tres valores: 'Bs', 'USD', 'COP'. Si no es claro, asume la moneda local según el RIF/dirección (Bs para Venezuela, COP para Colombia, USD si está explícito en dólares).\n"
                . "- invoice_date: Fecha de emisión de la factura en formato YYYY-MM-DD.\n"
                . "- exempt_amount: Monto exento (número decimal o 0).\n"
                . "- taxable_base: Base imponible (número decimal o 0).\n"
                . "- tax_amount: Monto del impuesto/IVA (número decimal o 0).\n"
                . "- total_amount: Monto total de la factura (número decimal).\n"
                . "IMPORTANTE: Si el final de la factura está cortado o no se visualiza el bloque de totales, calcula el total sumando los precios de todos los artículos visibles y asígnalo a 'total_amount'.\n"
                . "Devuelve exclusivamente el JSON estructurado, sin rodeos, sin markdown block de tipo ```json, solo el objeto plano.";

            $result = $client->generateContent([
                'contents' => [
                    [
                        'parts' => [
                            ['text' => $prompt],
                            [
                                'inlineData' => [
                                    'mimeType' => $mimeType,
                                    'data' => $imageData,
                                ],
                            ],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                ],
            ], null, 30, true);

            if ($result['ok'] && is_array($result['json'])) {
                return $result['json'];
            }

            Log::error('[GeminiService] Error en la API de Gemini: ' . ($result['error'] ?? 'desconocido'));
            return null;
        } catch (\Throwable $e) {
            Log::error('[GeminiService] Excepción al analizar factura: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Extraer el número de referencia bancaria o número de transacción de una imagen de comprobante de pago.
     */
    public function extractPaymentReference(string $imagePath): ?string
    {
        $client = $this->getClient();
        if (!$client->isConfigured()) {
            Log::error('[GeminiService] No hay API Key de Gemini configurada en BD (general_settings).');
            return null;
        }

        if (!file_exists($imagePath)) {
            Log::error("[GeminiService] El archivo de imagen no existe en la ruta: {$imagePath}");
            return null;
        }

        try {
            $imageData = base64_encode(file_get_contents($imagePath));
            $mimeType = mime_content_type($imagePath) ?: 'image/jpeg';

            $prompt = "Analiza esta imagen que corresponde a un comprobante de pago, transferencia bancaria o pago móvil (ejemplos comunes en Venezuela: Banco de Venezuela 'Operación: XXXXXXXXXX', Banesco, Mercantil, Provincial, Pago Móvil, etc.). "
                . "Extrae exclusivamente el número de referencia, número de operación, número de transacción, número de aprobación o identificador numérico único de la transacción. "
                . "Si encuentras 'Operación: XXXXXXXXXX' o 'Referencia: XXXXXXXXXX', extrae exactamente esa secuencia de dígitos numéricos.";

            $result = $client->generateContent([
                'contents' => [
                    [
                        'parts' => [
                            ['text' => $prompt],
                            [
                                'inlineData' => [
                                    'mimeType' => $mimeType,
                                    'data' => $imageData,
                                ],
                            ],
                        ],
                    ],
                ],
                'generationConfig' => [
                    'responseMimeType' => 'application/json',
                    'responseSchema' => [
                        'type' => 'object',
                        'properties' => [
                            'reference' => [
                                'type' => 'string',
                                'description' => 'Número de referencia o número de operación extraído del comprobante bancario',
                            ],
                        ],
                        'required' => ['reference'],
                    ],
                ],
            ], null, 25, true);

            if ($result['ok'] && is_array($result['json']) && !empty($result['json']['reference'])) {
                return ltrim(trim((string) $result['json']['reference']), '# ');
            }

            Log::error('[GeminiService] Error API Gemini en extractPaymentReference: ' . ($result['error'] ?? 'sin respuesta'));
            return null;
        } catch (\Throwable $e) {
            Log::error('[GeminiService] Excepción al extraer referencia de pago: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Emparejar un producto local con candidatos del catálogo de proveedor.
     * Retorna { matched, product_supplier_id, confidence_score, reason } o null.
     */
    public function matchProduct(array $product, array $candidates, array $rejections = []): ?array
    {
        $client = $this->getClient();
        if (!$client->isConfigured() || empty($candidates)) {
            return null;
        }

        $candidateLines = '';
        foreach ($candidates as $cand) {
            $candArr = (array) $cand;
            $candidateLines .= '- ID:' . ($candArr['id'] ?? '') . ' | ' . ($candArr['name'] ?? '') . ' | Lab: ' . ($candArr['laboratory'] ?? '') . ' | IA: ' . ($candArr['active_ingredient'] ?? '') . "\n";
        }

        $rejectionsSection = '';
        if (!empty($rejections)) {
            $rejectionsSection = "\nHISTORIAL DE RECHAZOS ANTERIORES POR EL FARMACÉUTICO (NO SUGERIR ESTOS Y APRENDER DEL ERROR):\n";
            foreach ($rejections as $rej) {
                $rejArr = (array) $rej;
                $rejectionsSection .= "- Nombre Proveedor: '" . ($rejArr['supplier_product_name'] ?? '') . "' | Razón del rechazo: '" . ($rejArr['reason'] ?? '') . "'\n";
            }
            $rejectionsSection .= "Analiza por qué fueron rechazados. Por ejemplo, si se rechazó por ser de marca comercial diferente o forma farmacéutica incorrecta, no cometas el mismo error.\n";
        }

        $prodArr = (array) $product;
        $prodName = $prodArr['name'] ?? '';
        $prodLab = $prodArr['laboratory'] ?? '';
        $prodIA = $prodArr['active_ingredient'] ?? '';

        $prompt = "Eres un farmacéutico experto de control de inventario. Compara este producto de inventario con la lista de productos del proveedor.\n\n"
            . "PRODUCTO LOCAL:\n"
            . "  Nombre: {$prodName}\n"
            . "  Laboratorio (Marca): {$prodLab}\n"
            . "  Ingrediente Activo: {$prodIA}\n\n"
            . "REGLAS FARMACÉUTICAS ESTRICTAS:\n"
            . "1. Ingrediente Activo y Concentración: Solo marca matched=true si el ingrediente activo y la concentración numérica son EXACTAMENTE IDÉNTICOS (ej. 500mg != 250mg, 10ml != 15ml).\n"
            . "2. Forma Farmacéutica: Deben tener la misma vía de administración y forma (ej. Crema != Ungüento, Tabletas != Cápsulas, Inyectable != Gotas).\n"
            . "3. Marca / Genérico: Si el producto local es una marca comercial muy específica (ej: 'Advil') y el candidato de proveedor es un genérico puro (ej: 'Ibuprofeno'), NO asocies a menos que no haya otra opción, pero prioriza la marca exacta si existe. Si el local es genérico, sí puede matchear con genéricos de otros laboratorios.\n"
            . "4. Si hay duda razonable, prefiere matched=false.\n"
            . $rejectionsSection . "\n"
            . "CANDIDATOS DEL PROVEEDOR (ID | Nombre | Laboratorio | Ingrediente Activo):\n"
            . $candidateLines
            . "\nResponde con el ID del candidato que coincide o null si ninguno cumple las reglas.";

        $result = $client->generateContent([
            'contents' => [
                ['parts' => [['text' => $prompt]]],
            ],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'matched' => ['type' => 'boolean'],
                        'product_supplier_id' => [
                            'type' => 'integer',
                            'nullable' => true,
                        ],
                        'confidence_score' => ['type' => 'number', 'description' => '0.0 to 1.0'],
                        'reason' => ['type' => 'string'],
                    ],
                    'required' => ['matched'],
                ],
            ],
        ], null, 20, true);

        if ($result['ok'] && is_array($result['json']) && isset($result['json']['matched'])) {
            return $result['json'];
        }

        Log::warning('[GeminiService::matchProduct] Error en Gemini: ' . ($result['error'] ?? 'sin respuesta'));
        return null;
    }

    /**
     * Generar respuesta de texto libre usando el modelo más económico disponible con cuota.
     */
    public function generateText(string $prompt): ?string
    {
        $client = $this->getClient();
        if (!$client->isConfigured()) {
            return null;
        }

        $result = $client->generateContent([
            'contents' => [
                ['parts' => [['text' => $prompt]]],
            ],
        ], null, 25, false);

        return $result['ok'] ? $result['text'] : null;
    }

    /**
     * Clasificar productos de farmacia para identificar si son para tratamientos crónicos.
     */
    public function classifyChronicProducts(array $products): array
    {
        $client = $this->getClient();
        if (!$client->isConfigured() || empty($products)) {
            return [];
        }

        $itemsText = '';
        foreach ($products as $p) {
            $act = !empty($p['active_ingredient']) ? " | Principio Activo: {$p['active_ingredient']}" : '';
            $itemsText .= "- ID: {$p['id']} | Nombre: {$p['name']}{$act}\n";
        }

        $prompt = "Eres un profesional farmacéutico de alto nivel. Analiza los siguientes productos y determina cuáles corresponden a medicamentos para tratamientos crónicos o de uso continuado/recurrente (ejemplos: hipertensión, diabetes, tiroides, cardiología, asma, epilepsia, dislipidemias, glaucoma, salud prostática, anticonceptivos continuos, etc.).\n\n"
            . "PRODUCTOS:\n"
            . $itemsText . "\n\n"
            . "REGLAS:\n"
            . "1. is_chronic = true para medicamentos de patologías crónicas o recurrentes de larga duración.\n"
            . "2. is_chronic = false para cosméticos, productos de higiene personal, analgésicos agudos de venta libre ocasional, suplementos comunes no esenciales, golosinas, accesorios.\n"
            . "3. treatment_duration_days: Estima la duración típica en días por 1 unidad/caja del medicamento (por ejemplo 30 días para caja de 30 tabletas de 1 diaria, 15 días si son 2 al día, etc. Por defecto 30).\n"
            . "4. Devuelve estrictamente un objeto JSON con una propiedad results que es una lista de objetos: { id: int, is_chronic: bool, treatment_duration_days: int, reason: string }.";

        $result = $client->generateContent([
            'contents' => [
                ['parts' => [['text' => $prompt]]],
            ],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'results' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'id' => ['type' => 'integer'],
                                    'is_chronic' => ['type' => 'boolean'],
                                    'treatment_duration_days' => ['type' => 'integer'],
                                    'reason' => ['type' => 'string'],
                                ],
                                'required' => ['id', 'is_chronic', 'treatment_duration_days'],
                            ],
                        ],
                    ],
                    'required' => ['results'],
                ],
            ],
        ], null, 60, true);

        if ($result['ok'] && is_array($result['json']) && isset($result['json']['results'])) {
            return $result['json']['results'];
        }

        Log::error('[GeminiService::classifyChronicProducts] Error API: ' . ($result['error'] ?? 'sin respuesta'));
        return [];
    }
}
