<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\StandardizationLabActionEnum;
use App\Enums\StandardizationStatusEnum;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ProductNameStandardizationService
{
    public const NAME_SYNC_STATE_CACHE_KEY = 'master_name_standardization_state';
    public const NAME_SYNC_STOP_CACHE_KEY = 'master_name_standardization_stop';
    public const NORMALIZER_TENANT_ID = 'master_normalizer';
    public const STALE_LOCK_MINUTES = 10;
    /**
     * Glosario cerrado de formas farmacéuticas para la IA y validación.
     *
     * @var array<int, string>
     */
    private const ALLOWED_FORMS = [
        'TAB', 'CAP', 'AMP', 'JBE', 'SUSP', 'SOL', 'CREM', 'GEL', 'UNG',
        'GOT', 'SUP', 'SOB', 'FCO', 'OVU', 'SPRAY', 'AER', 'LOC',
        'SHAMP', 'JAB', 'POLV', 'PAR', 'VIAL', 'COL', 'POM', 'EMUL', 'ELIX',
        'COMP', 'GRAG', 'CAPS', 'UNI', 'KIT', 'BLIS', 'TUBO', 'BOLSA', 'ESTU',
    ];

    public function __construct(
        private readonly LaboratoryResolverService $laboratoryResolver
    ) {
    }

    /**
     * Convertir a mayúsculas sin tildes preservando la letra Ñ.
     */
    public function stripAccentsUpper(string $text): string
    {
        $clean = str_replace(['¥', '¤'], 'Ñ', $text);
        $clean = mb_strtoupper($clean, 'UTF-8');

        return strtr($clean, [
            'Á' => 'A', 'À' => 'A', 'Ä' => 'A', 'Â' => 'A', 'Ã' => 'A',
            'É' => 'E', 'È' => 'E', 'Ë' => 'E', 'Ê' => 'E',
            'Í' => 'I', 'Ì' => 'I', 'Ï' => 'I', 'Î' => 'I',
            'Ó' => 'O', 'Ò' => 'O', 'Ö' => 'O', 'Ô' => 'O', 'Õ' => 'O',
            'Ú' => 'U', 'Ù' => 'U', 'Ü' => 'U', 'Û' => 'U',
        ]);
    }

    /**
     * Normalizar de forma determinista el nombre de un producto al estándar canónico del ERP:
     * mayúsculas SIN tildes, separación de tokens pegados, unidades pegadas al número,
     * glosario cerrado de formas farmacéuticas, separador "X ", exclusión del laboratorio
     * y remoción opcional del principio activo cuando el producto tiene marca comercial.
     */
    public function normalizeDeterministic(
        string $name,
        ?string $laboratory = null,
        ?string $activeIngredientToStrip = null
    ): string {
        $text = preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);
        if ($text === '') {
            return '';
        }

        $text = $this->stripAccentsUpper($text);

        // Remover fechas de vencimiento y códigos referenciales incrustados en el nombre
        $text = $this->stripNonProductMetadata($text);

        // Normalizar comas decimales en concentraciones (ej. 0,9% -> 0.9%, 4,5 G -> 4.5 G)
        $text = preg_replace('/(\d),(\d)/u', '$1.$2', $text) ?? $text;

        // Expandir preposiciones abreviadas seguras (C/ -> CON, S/ -> SIN), protegiendo C/U, S/N, S/A, S/L, S/R
        $text = preg_replace('/\bC\/(?!(?:U|A)\b)([A-ZÑ]{2,})/u', 'CON $1', $text) ?? $text;
        $text = preg_replace('/\bS\/(?!(?:N|A|L|R)\b)([A-ZÑ]{2,})/u', 'SIN $1', $text) ?? $text;

        // Estandarizar variantes de público/edad a ADU y PED
        // Proteger "AD" sin punto cuando va precedido de VIT/VITAMINA (ej. VITAMINA AD)
        $text = preg_replace('/\bADULT(?:OS?|O)?\.?(?=\s|$|[),.;:\-\/])/u', 'ADU', $text) ?? $text;
        $text = preg_replace('/\bADUL\.?(?=\s|$|[),.;:\-\/])/u', 'ADU', $text) ?? $text;
        $text = preg_replace('/\bADU\.(?=\s|$|[),.;:\-\/])/u', 'ADU', $text) ?? $text;
        $text = preg_replace('/\bAD\.(?=\s|$|[),.;:\-\/])/u', 'ADU', $text) ?? $text;
        $text = preg_replace('/(?<!\bVIT\s)(?<!\bVITAMINA\s)(?<!\bVIT\.\s)\bAD\b(?=\s+(?:[A-ZÑ]{2,}|\d)|\s*$)/u', 'ADU', $text) ?? $text;

        $text = preg_replace('/\bPEDIATRIC[OA]S?\.?(?=\s|$|[),.;:\-\/])/u', 'PED', $text) ?? $text;
        $text = preg_replace('/\bPED\.?(?=\s|$|[),.;:\-\/])/u', 'PED', $text) ?? $text;
        $text = preg_replace('/\bINFANTIL(?:ES)?\.?(?=\s|$|[),.;:\-\/])/u', 'PED', $text) ?? $text;
        $text = preg_replace('/\bINF\.?(?=\s|$|[),.;:\-\/])/u', 'PED', $text) ?? $text;
        // Proteger "PARA NIÑOS" / "DE NIÑOS" (ej. ACEITE PARA NIÑOS) para no convertirlo en "PARA PED"
        $text = preg_replace('/(?<!\bPARA\s)(?<!\bDE\s)\bNI[NÑ][OA]S?(?=\s|$|[),.;:\-\/])/u', 'PED', $text) ?? $text;

        // Limpiar espacios internos en paréntesis: "( BREXIN )" -> "(BREXIN)"
        $text = preg_replace('/\(\s+/u', '(', $text) ?? $text;
        $text = preg_replace('/\s+\)/u', ')', $text) ?? $text;

        // Corregir errores tipográficos frecuentes de catálogos legados y expandir abreviatura de desodorante
        $typoReplacements = [
            '/\bACETAMINOFEM\b/u' => 'ACETAMINOFEN',
            '/\bMLO\b/u' => 'ML',
            '/\bMINERALUSO\b/u' => 'MINERAL USO',
            '/\bVTAMINA\b/u' => 'VITAMINA',
            '/\bDESOD(?:OR(?:ANT)?)?\.?(?=\s|$|[),.;:\-\/])/u' => 'DESODORANTE',
            '/\b(?:CEPILLO|CEP\.?)\s*[\/\s]\s*DENT(?:AL)?\.?(?=\s|$|[),.;:\-\/])/u' => 'CEPILLO DENTAL',
            '/\b(?:TOA\.?|TOALL\.?|TOALLAS?|TOALLITAS?)\s+HUM(?:EDAS?)?\.?(?=\s|$|[),.;:\-\/])/u' => 'TOALLAS HUMEDAS',
        ];
        foreach ($typoReplacements as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        // Normalizar adhesivos Micropore: material en español, quitar COVER y conservar solo pulgadas (sin YDS)
        if (str_contains($text, 'MICROPORE')) {
            $microporeReplacements = [
                '/\bPLASTIC\b/u' => 'PLASTICO',
                '/\bPAPER\b/u' => 'PAPEL',
                '/\b(?:CLOTH|FABRIC)\b/u' => 'TELA',
                '/\bSILK\b/u' => 'SEDA',
                '/\bCOVER\b/u' => '',
            ];
            foreach ($microporeReplacements as $pattern => $replacement) {
                $text = preg_replace($pattern, $replacement, $text) ?? $text;
            }
        }

        // Separar palabra de 3+ letras pegada a dosis (ej. IBUPROFENO400MG -> IBUPROFENO 400MG)
        $text = preg_replace('/([A-ZÑ]{3,})(\d+(?:\.\d+)?\s*(?:MG|MCG|UG|ML|CC|UI|MEQ|GRS?|G|%))/u', '$1 $2', $text) ?? $text;

        // Separar dosis/unidad pegada a forma farmacéutica o separador X (ej. 500MGTAB -> 500MG TAB, 50MGX10 -> 50MG X 10)
        $text = preg_replace(
            '/(\d+(?:\.\d+)?\s*(?:MG|MCG|UG|ML|CC|UI|MEQ|GRS?|G|%))(X\s*\d+|TABLETAS?|TAB|COMPRIMIDOS?|COMP|CAPSULAS?|CAP|AMPOLLAS?|AMP|JARABES?|JBE|SUSPENSION(?:ES)?|SUSP|SOLUCION(?:ES)?|SOL|CREMAS?|CREM|GEL|UNGUENTOS?|UNG|GOTAS?|GOT|SUPOSITORIOS?|SUP|SOBRES?|SOB|FRASCOS?|FCO|OVULOS?|OVU|INYECTABLES?|INJ|SPRAY|LOCION(?:ES)?|LOC|POLVOS?|POLV|POMADAS?|POM|GRAGEAS?|GRAG|BLISTER(?:ES)?|BLIS|VIAL|TUBO)\b/u',
            '$1 $2',
            $text
        ) ?? $text;

        // Si el producto tiene marca comercial, remover el principio activo redundante del nombre
        if ($activeIngredientToStrip !== null && trim($activeIngredientToStrip) !== '') {
            $text = $this->stripActiveIngredientFromBrandName($text, $activeIngredientToStrip);
        }

        // Remover el nombre del laboratorio al final o como token aislado si está presente en el nombre
        if ($laboratory !== null && trim($laboratory) !== '') {
            $labClean = $this->stripAccentsUpper(preg_replace('/\s+/u', ' ', trim($laboratory)) ?? '');
            $labShort = preg_replace('/\b(LABORATORIOS?|LAB\.?|PRODUCTOS|C\.?A\.?|S\.?A\.?|S\.?R\.?L\.?|MEDICAL GROUP)\b/u', '', $labClean) ?? $labClean;
            $labCandidates = array_unique(array_filter([
                trim($labClean),
                trim(preg_replace('/\s+/u', ' ', $labShort) ?? ''),
            ], static fn (string $c): bool => mb_strlen($c, 'UTF-8') >= 3));

            foreach ($labCandidates as $candidate) {
                $quoted = preg_quote($candidate, '/');
                $withoutLab = preg_replace('/(?:\s*[-–\/]\s*|\s+)' . $quoted . '\b/u', '', $text) ?? $text;
                if (trim($withoutLab) !== '') {
                    $text = trim($withoutLab);
                }
            }
        }

        // Unificar concentraciones compuestas con barra: "180 MG / 5 ML" -> "180MG/5ML", "100 MG / ML" -> "100MG/ML"
        $text = preg_replace('/(\d+(?:\.\d+)?)\s*(MG|MCG|UG|G|GR|ML|CC|UI|MEQ|%)\s*\/\s*(\d+(?:\.\d+)?)\s*(MG|MCG|UG|ML|CC|G|GR|L|AMP|TAB|CAP)\b/u', '$1$2/$3$4', $text) ?? $text;
        $text = preg_replace('/(\d+(?:\.\d+)?)\s*(MG|MCG|UG|G|GR|UI|MEQ)\s*\/\s*(ML|CC|G|L)\b/u', '$1$2/$3', $text) ?? $text;

        // Pegar unidades y porcentajes al número: "500 MG" -> "500MG", "5 %" -> "5%", "20 GR" -> "20G"
        $text = preg_replace('/(\d+(?:\.\d+)?)\s*%/u', '$1%', $text) ?? $text;
        $text = preg_replace('/(\d+(?:\.\d+)?)\s*(MG|MCG|UG|ML|CC|UI|MEQ|KG|CM|MM)\b/u', '$1$2', $text) ?? $text;
        $text = preg_replace('/(\d+(?:\.\d+)?)\s*(?:GRS?|GRAMOS?)\b/u', '$1G', $text) ?? $text;
        $text = preg_replace('/(\d+(?:\.\d+)?)\s*G\b/u', '$1G', $text) ?? $text;
        $text = preg_replace('/(\d+(?:\.\d+)?)\s*GR\b/u', '$1G', $text) ?? $text;

        // Separar cantidad pegada antes de aplicar glosario de formas: "X10TABLETAS" -> "X 10 TABLETAS"
        $text = preg_replace('/\bX\s*(\d+(?:\.\d+)?)([A-ZÑ]+)/u', 'X $1 $2', $text) ?? $text;
        $text = preg_replace('/\bX\s*(\d+(?:\.\d+)?)\b/u', 'X $1', $text) ?? $text;

        // Aplicar glosario cerrado de formas farmacéuticas (ALLOWED_FORMS)
        $formReplacements = [
            '/\bCOMPRIMIDOS?\s+(?:RECUBIERTOS?|EFERVESCENTES?|DISPERSABLES?|DE\s+LIBERACION\s+PROLONGADA)\b/u' => 'COMP',
            '/\bCOMPRIMIDOS?\s+MASTICABLES?\b/u' => 'COMP MAST',
            '/\bCOMPRIMIDOS?\b/u' => 'COMP',
            '/\bTABLETAS?\s+(?:RECUBIERTAS?|EFERVESCENTES?|DISPERSABLES?)\b/u' => 'TAB',
            '/\bTABLETAS?\s+MASTICABLES?\b/u' => 'TAB MAST',
            '/\b(?:TABLETAS?|TABL\.?)\b/u' => 'TAB',
            '/\bMASTICABLES?\.?(?=\s|$|[),.;:\-\/])/u' => 'MAST',
            '/\bMAST\.(?=\s|$|[),.;:\-\/])/u' => 'MAST',
            '/\bACIDO\s+CLAV\.?(?=\s|$|[),.;:\-\/])/u' => 'ACIDO CLAVULANICO',
            '/\bCAPSULAS?\s+(?:BLANDAS?|DURAS?|DE\s+LIBERACION\s+PROLONGADA)\b/u' => 'CAP',
            '/\bCAPSULAS?\b/u' => 'CAP',
            '/\b(?:AMPOLLAS?|AMPOLLETAS?|AMPLLAS?|APÑLLAS?)(?:\s+(?:BEBIBLES?|INYECTABLES?|INYECTAD[OA]S?))?\b/u' => 'AMP',
            '/\bAMP\.(?=\s|$|[),.;:\-\/])/u' => 'AMP',
            '/\bJARABES?\b/u' => 'JBE',
            '/\bSUSPENSION(?:ES)?(?:\s+(?:ORAL|OFTALMICA))?\b/u' => 'SUSP',
            '/\bSOLUCION(?:ES)?(?:\s+(?:ORAL|OFTALMICA|NASAL))?\b/u' => 'SOL',
            '/\bCREMAS?(?:\s+(?:DERMICA))?\b/u' => 'CREM',
            '/\bVAGINAL(?:ES)?\.?(?=\s|$|[),.;:\-\/])/u' => 'VAG',
            '/\bVAG\.(?=\s|$|[),.;:\-\/])/u' => 'VAG',
            '/\bTOPIC[OA]S?\.?(?=\s|$|[),.;:\-\/])/u' => 'TOP',
            '/\bTOP\.(?=\s|$|[),.;:\-\/])/u' => 'TOP',
            '/\bSUBLING(?:UAL(?:ES)?)?\.?(?=\s|$|[),.;:\-\/])/u' => 'SUBLINGUAL',
            '/\bUNGUENTOS?(?:\s+(?:OFTALMICO))?\b/u' => 'UNG',
            '/\bGOTAS?(?:\s+(?:OFTALMICAS?|OTICAS?|ORALES?|NASALES?))?\b/u' => 'GOT',
            '/\bSUPOSITORIOS?\b/u' => 'SUP',
            '/\bSOBRES?\b/u' => 'SOB',
            '/\bFRASCOS?\b/u' => 'FCO',
            '/\bOVULOS?\b/u' => 'OVU',
            '/\b(?:INYECTABLES?|INYECTAD[OA]S?|INJ\.?|INY\.?)(?=\s|$|[),.;:\-\/])/u' => 'AMP',
            '/\bAMP\s+AMP\b/u' => 'AMP',
            '/\bLOCION(?:ES)?\b/u' => 'LOC',
            '/\b(?:SHAMPOO|CHAMPU)\b/u' => 'SHAMP',
            '/\bJABON(?:ES)?\b/u' => 'JAB',
            '/\bPOLVOS?\b/u' => 'POLV',
            '/\bPOMADAS?\b/u' => 'POM',
            '/\bEMULSION(?:ES)?\b/u' => 'EMUL',
            '/\bELIXIR(?:ES)?\b/u' => 'ELIX',
            '/\bGRAGEAS?\b/u' => 'GRAG',
            '/\bBLISTER(?:ES)?\b/u' => 'BLISTER',
            '/\bBLIS\.?(?=\s|$|[),.;:\-\/])/u' => 'BLISTER',
            '/\bUNIDADES\b/u' => 'UNI',
        ];
        foreach ($formReplacements as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        // Normalizar separador de cantidad: "X10TAB" -> "X 10 TAB", "X10" -> "X 10", "X 60 ML" -> "X 60ML"
        $text = preg_replace('/\bX\s*(\d+(?:\.\d+)?)(TAB|COMP|CAP|AMP|SOB|UNI|ML|G|CC)?\b/u', 'X $1 $2', $text) ?? $text;
        $text = preg_replace('/\bX\s+(\d+(?:\.\d+)?)\s+(ML|G|CC)\b/u', 'X $1$2', $text) ?? $text;

        // Limpiar paréntesis vacíos y separadores residuales
        $text = preg_replace('/\(\s*\)/u', '', $text) ?? $text;
        $text = preg_replace('/\s+[-\/]\s+(?=\d|\b(?:TAB|COMP|CAP|AMP|JBE|SUSP|SOL|CREM|GEL|UNG|GOT|SUP|SOB|FCO|OVU|INJ|SPRAY)\b)/u', ' ', $text) ?? $text;

        // Colapsar espacios y limpiar puntuación residual en bordes
        $text = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);
        $text = $this->pairCombinedIngredientsWithDosages($text);
        $text = trim($text, " -–/|.,;:");

        return mb_substr($text, 0, 255);
    }

    /**
     * Eliminar metadatos ajenos al nombre comercial: fechas de vencimiento
     * y códigos referenciales internos (COD, REF, ART, SKU, ITEM).
     */
    private function stripNonProductMetadata(string $text): string
    {
        // Remover fechas de vencimiento incrustadas (ej. FV. 07/2029, F.V. 08-2026, EXP 12/2027)
        $clean = preg_replace('/\b(?:F\.?\s*V\.?|VENCE|EXP\.?)\s*[:\-]?\s*\d{1,2}[\/\-]\d{2,4}\b/u', '', $text) ?? $text;

        // Remover códigos referenciales con prefijo (ej. COD.63120F, COD 1234, REF: AB-12, ART. 905, SKU-001)
        $clean = preg_replace('/\b(?:COD(?:IGO)?|REF(?:ERENCIA)?|ART(?:ICULO)?|SKU|ITEM)\.?\s*[:#\-]?\s*[A-Z0-9][A-Z0-9\-\/]*\b/u', '', $clean) ?? $clean;

        // En adhesivos/micropore, remover longitud en yardas (ej. "1 X 10 YDS" -> "1")
        if (str_contains($clean, 'MICROPORE')) {
            $clean = preg_replace('/\s+X\s*\d+(?:\.\d+)?\s*(?:YDS?|YARDAS?)\b/u', '', $clean) ?? $clean;
        }

        return $clean;
    }

    /**
     * Remover el principio activo de un nombre de producto de marca comercial
     * sin dejar paréntesis vacíos ni vaciar el nombre si coincidiera totalmente.
     */
    private function stripActiveIngredientFromBrandName(string $nameUpper, string $activeIngredient): string
    {
        $ingredient = $this->stripAccentsUpper(preg_replace('/\s+/u', ' ', trim($activeIngredient)) ?? '');
        if (mb_strlen($ingredient, 'UTF-8') < 4) {
            return $nameUpper;
        }

        $candidates = [$ingredient];
        // Soportar combinaciones separadas por "/" o "+" (ej. "AMOXICILINA / ACIDO CLAVULANICO")
        if (str_contains($ingredient, '/') || str_contains($ingredient, '+')) {
            $parts = preg_split('/\s*[\/+]\s*/u', $ingredient) ?: [];
            $parts = array_values(array_filter(array_map('trim', $parts), static fn (string $p): bool => mb_strlen($p, 'UTF-8') >= 4));
            if (count($parts) >= 2) {
                $candidates[] = implode('\s*[\/+\-]\s*', array_map(static fn (string $p): string => preg_quote($p, '/'), $parts));
            }
        }

        $result = $nameUpper;
        foreach ($candidates as $index => $candidate) {
            $pattern = $index === 0 ? preg_quote($candidate, '/') : $candidate;

            // 1. Remover entre paréntesis: "ATAMEL (ACETAMINOFEN) 500MG" -> "ATAMEL 500MG"
            $cleaned = preg_replace('/\s*\(\s*' . $pattern . '\s*\)\s*/u', ' ', $result) ?? $result;

            // 2. Remover tras separador explícito: "ATAMEL - ACETAMINOFEN 500MG" -> "ATAMEL 500MG"
            $cleaned = preg_replace('/\s*[-–\/]\s*' . $pattern . '\b/u', ' ', $cleaned) ?? $cleaned;

            // 3. Remover como frase aislada solo si queda texto alfabético (la marca) antes o después
            $withoutPlain = preg_replace('/(?<=^|\s)' . $pattern . '(?=$|\s)/u', ' ', $cleaned) ?? $cleaned;
            $withoutPlain = trim(preg_replace('/\s+/u', ' ', $withoutPlain) ?? '');
            $alphaLeft = preg_replace('/[^A-ZÑ]/u', '', preg_replace('/\b(?:MG|MCG|UG|ML|CC|UI|MEQ|GR|G|TAB|COMP|CAP|AMP|JBE|SUSP|SOL|CREM|GEL|UNG|GOT|SUP|SOB|FCO|OVU|INJ|SPRAY|X)\b/u', '', $withoutPlain) ?? '') ?? '';

            if (mb_strlen($alphaLeft, 'UTF-8') >= 3) {
                $result = $withoutPlain;
            } elseif (trim($cleaned) !== '' && $cleaned !== $result) {
                $result = trim(preg_replace('/\s+/u', ' ', $cleaned) ?? '');
            }
        }

        return $result;
    }

    /**
     * Normalizar principio activo en mayúsculas y sin tildes.
     */
    public function normalizeActiveIngredient(?string $value): ?string
    {
        $clean = $this->cleanActiveIngredient($value);
        if ($clean === null) {
            return null;
        }

        $clean = preg_replace('/\bACETAMINOFEM\b/u', 'ACETAMINOFEN', $clean) ?? $clean;
        return mb_substr($clean, 0, 255);
    }

    /**
     * Obtener el nombre de la conexión al catálogo maestro sin fallback silencioso a central.
     */
    public function getMasterConnection(): string
    {
        $conn = 'master_catalog';
        try {
            if (config("database.connections.{$conn}") && Schema::connection($conn)->hasTable('products')) {
                return $conn;
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("ProductNameStandardizationService: conexión '{$conn}' no disponible: " . $e->getMessage());
            throw new \RuntimeException("La conexión '{$conn}' no está disponible.");
        }

        \Illuminate\Support\Facades\Log::warning("ProductNameStandardizationService: tabla 'products' no disponible en '{$conn}'.");
        throw new \RuntimeException("La conexión '{$conn}' no está inicializada.");
    }

    /**
     * Asegurar que la tabla de staging exista en la conexión indicada.
     */
    public function ensureStagingTableExists(?string $connection = null): void
    {
        $conn = $connection ?? $this->getMasterConnection();

        if (Schema::connection($conn)->hasTable('product_name_standardizations')) {
            return;
        }

        Schema::connection($conn)->create('product_name_standardizations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id')->unique();
            $table->string('barcode', 100)->nullable()->index();
            $table->string('original_name', 500);
            $table->string('proposed_name', 500)->nullable();
            $table->string('original_active_ingredient', 500)->nullable();
            $table->string('proposed_active_ingredient', 500)->nullable();
            $table->unsignedBigInteger('original_laboratory_id')->nullable();
            $table->string('extracted_laboratory', 255)->nullable();
            $table->unsignedBigInteger('resolved_laboratory_id')->nullable();
            $table->string('proposed_laboratory_name', 255)->nullable()->index();
            $table->string('lab_action', 40)->default(StandardizationLabActionEnum::None->value)->index();
            $table->string('confidence', 20)->default('low')->index();
            $table->json('validation_flags')->nullable();
            $table->string('status', 30)->default(StandardizationStatusEnum::Pending->value)->index();
            $table->string('batch_id', 64)->nullable()->index();
            $table->text('notes')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Resolver la lista de códigos de barras excluidos desde tenants, BDs hermanas o archivo CSV/TXT.
     *
     * @param array<int, string> $excludeTenants IDs, nombres de BD o dominios (ej: victoriadoreshop.com)
     * @param array<int, string> $excludeDbs Nombres de bases de datos MySQL hermanas
     * @return array{barcodes: array<string, true>, sources: array<int, string>}
     */
    public function resolveExcludedBarcodes(
        array $excludeTenants = [],
        array $excludeDbs = [],
        ?string $excludeBarcodesFile = null,
        ?string $excludeDbUser = null,
        ?string $excludeDbPass = null
    ): array {
        $barcodes = [];
        $sources = [];
        $centralConn = config('tenancy.database.central_connection', 'mysql');

        // 1. Resolver códigos desde tenants registrados en la BD central
        $tenantFilters = array_values(array_filter(array_map('trim', $excludeTenants)));
        if (!empty($tenantFilters) && Schema::connection($centralConn)->hasTable('tenants')) {
            $tenants = \App\Models\Tenant::on($centralConn)->with('domains')->get();

            foreach ($tenants as $tenant) {
                $dbName = (string) ($tenant->tenancy_db_name ?? $tenant->getAttribute('tenancy_db_name') ?? '');
                $domains = $tenant->domains->pluck('domain')->map(static fn ($d): string => strtolower((string) $d))->toArray();
                $matched = false;

                foreach ($tenantFilters as $filter) {
                    $needle = strtolower($filter);
                    if (
                        strtolower((string) $tenant->id) === $needle
                        || ($dbName !== '' && strtolower($dbName) === $needle)
                        || in_array($needle, $domains, true)
                        || count(array_filter($domains, static fn (string $d): bool => str_contains($d, $needle))) > 0
                    ) {
                        $matched = true;
                        break;
                    }
                }

                if (!$matched || $dbName === '') {
                    continue;
                }

                $loaded = $this->loadBarcodesFromDatabase($dbName, $centralConn);
                foreach ($loaded as $bc) {
                    $barcodes[$bc] = true;
                }
                $sources[] = "tenant:{$tenant->id} ({$dbName}: " . count($loaded) . ')';
            }
        }

        // 2. Resolver códigos desde bases de datos MySQL externas/hermanas
        foreach (array_values(array_filter(array_map('trim', $excludeDbs))) as $dbName) {
            $loaded = $this->loadBarcodesFromDatabase($dbName, $centralConn, $excludeDbUser, $excludeDbPass);
            foreach ($loaded as $bc) {
                $barcodes[$bc] = true;
            }
            $sources[] = "db:{$dbName} (" . count($loaded) . ')';
        }

        // 3. Resolver códigos desde archivo CSV o TXT (uno por línea o columna barcode)
        if ($excludeBarcodesFile !== null && trim($excludeBarcodesFile) !== '') {
            $path = trim($excludeBarcodesFile);
            if (!is_readable($path)) {
                throw new \RuntimeException("No se pudo leer el archivo de exclusión de códigos: {$path}");
            }

            $loaded = $this->loadBarcodesFromFile($path);
            foreach ($loaded as $bc) {
                $barcodes[$bc] = true;
            }
            $sources[] = "file:{$path} (" . count($loaded) . ')';
        }

        return [
            'barcodes' => $barcodes,
            'sources' => $sources,
        ];
    }

    /**
     * Asegurar que la columna is_name_locked exista en la tabla products de la conexión indicada.
     */
    public function ensureLockColumnExists(?string $connection = null): void
    {
        $conn = $connection ?? $this->getMasterConnection();

        if (!Schema::connection($conn)->hasTable('products') || Schema::connection($conn)->hasColumn('products', 'is_name_locked')) {
            return;
        }

        Schema::connection($conn)->table('products', function (Blueprint $table) {
            $table->boolean('is_name_locked')->default(false)->index();
        });
    }

    /**
     * Bloquear o desbloquear productos en la conexión indicada según lista de códigos de barras.
     *
     * @param array<int, string> $barcodes
     * @return array{total_barcodes: int, matched: int, updated: int}
     */
    public function lockProductsByBarcodes(
        array $barcodes,
        ?string $connection = null,
        bool $unlock = false
    ): array {
        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureLockColumnExists($conn);

        $cleanBarcodes = array_values(array_unique(array_filter(array_map('trim', $barcodes))));
        if (empty($cleanBarcodes)) {
            return ['total_barcodes' => 0, 'matched' => 0, 'updated' => 0];
        }

        $targetValue = !$unlock;
        $matched = 0;
        $updated = 0;

        foreach (array_chunk($cleanBarcodes, 500) as $chunk) {
            $matched += (int) DB::connection($conn)
                ->table('products')
                ->whereIn('barcode', $chunk)
                ->count();

            $updated += (int) DB::connection($conn)
                ->table('products')
                ->whereIn('barcode', $chunk)
                ->where('is_name_locked', '!=', $targetValue)
                ->update([
                    'is_name_locked' => $targetValue,
                    'updated_at' => now(),
                ]);
        }

        return [
            'total_barcodes' => count($cleanBarcodes),
            'matched' => $matched,
            'updated' => $updated,
        ];
    }

    /**
     * Obtener un lote de productos pendientes de procesar en staging (ordenado del primer ID creado al más nuevo).
     *
     * @param array<string, true> $excludedBarcodes Mapa de códigos de barras a omitir
     * @return Collection<int, object>
     */
    public function fetchPendingProducts(
        int $limit,
        ?string $connection = null,
        array $excludedBarcodes = []
    ): Collection {
        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureStagingTableExists($conn);

        $hasLabs = Schema::connection($conn)->hasTable('laboratories');
        $hasLockColumn = Schema::connection($conn)->hasColumn('products', 'is_name_locked');
        $collected = collect();
        $lastId = null;
        $scanChunkSize = max($limit, 500);

        while ($collected->count() < $limit) {
            $query = DB::connection($conn)
                ->table('products as p')
                ->leftJoin('product_name_standardizations as s', 's.product_id', '=', 'p.id')
                ->whereNull('s.id')
                ->whereNotNull('p.name')
                ->whereRaw("TRIM(p.name) != ''")
                ->where('p.name', '!=', '.')
                ->orderBy('p.id')
                ->limit($scanChunkSize);

            if ($hasLockColumn) {
                $query->where('p.is_name_locked', false);
            }

            if ($lastId !== null) {
                $query->where('p.id', '>', $lastId);
            }

            if ($hasLabs) {
                $query->leftJoin('laboratories as l', 'l.id', '=', 'p.laboratory_id')
                    ->select([
                        'p.id',
                        'p.barcode',
                        'p.name',
                        'p.active_ingredient',
                        'p.laboratory_id',
                        'l.name as laboratory_name',
                        'p.presentation',
                        'p.unit_of_measure',
                        'p.description',
                    ]);
            } else {
                $query->select([
                    'p.id',
                    'p.barcode',
                    'p.name',
                    'p.active_ingredient',
                    'p.laboratory_id',
                    DB::raw('NULL as laboratory_name'),
                    'p.presentation',
                    'p.unit_of_measure',
                    'p.description',
                ]);
            }

            $batch = $query->get();
            if ($batch->isEmpty()) {
                break;
            }

            foreach ($batch as $row) {
                $lastId = (int) $row->id;
                $barcode = $row->barcode !== null ? trim((string) $row->barcode) : '';

                // Saltar productos cuyo código de barras pertenece a un catálogo protegido
                if ($barcode !== '' && isset($excludedBarcodes[$barcode])) {
                    continue;
                }

                $collected->push($row);
                if ($collected->count() >= $limit) {
                    break;
                }
            }
        }

        return $collected;
    }

    /**
     * Procesar un lote de productos contra Gemini, validar reglas duras y preparar resultados.
     *
     * @param Collection<int, object> $products
     * @return array<int, array<string, mixed>>
     */
    public function processBatch(
        Collection $products,
        ?string $apiKey,
        string $batchId,
        ?string $connection = null
    ): array {
        if ($products->isEmpty()) {
            return [];
        }

        $conn = $connection ?? $this->getMasterConnection();
        if (!$this->laboratoryResolver->isLoaded()) {
            $this->laboratoryResolver->loadFromConnection($conn);
        }

        $productsById = $products->keyBy('id');

        // Preparar payload con pista previa de laboratorio detectado por reglas deterministas
        $payload = $products->map(function (object $product): array {
            $detectedLab = $this->laboratoryResolver->findLaboratoryInText(
                (string) $product->name,
                $product->laboratory_name ? (string) $product->laboratory_name : null
            );

            return [
                'id' => (int) $product->id,
                'name' => trim((string) $product->name),
                'active_ingredient' => $product->active_ingredient ? trim((string) $product->active_ingredient) : null,
                'current_laboratory' => $product->laboratory_name ? trim((string) $product->laboratory_name) : null,
                'detected_lab_hint' => $detectedLab,
                'presentation' => $product->presentation ? trim((string) $product->presentation) : null,
                'unit_of_measure' => $product->unit_of_measure ? trim((string) $product->unit_of_measure) : null,
            ];
        })->values()->toArray();

        $aiItems = $this->callGeminiWithBackoff($payload, $conn);
        if ($aiItems === null) {
            return [];
        }

        $results = [];
        $now = now();

        foreach ($aiItems as $item) {
            if (!isset($item['id']) || !$productsById->has((int) $item['id'])) {
                continue;
            }

            $product = $productsById->get((int) $item['id']);
            $originalName = trim((string) $product->name);
            $proposedIngredient = $this->cleanActiveIngredient($item['active_ingredient'] ?? null);
            $extractedLab = isset($item['extracted_laboratory']) && is_string($item['extracted_laboratory'])
                ? trim($item['extracted_laboratory'])
                : null;
            $confidence = $this->normalizeConfidence((string) ($item['confidence'] ?? 'low'));

            // Determinar si el producto es genérico o tiene marca comercial
            $brandName = isset($item['brand_name']) && is_string($item['brand_name'])
                ? $this->cleanProposedName($item['brand_name'])
                : '';
            $isGeneric = isset($item['is_generic'])
                ? (bool) $item['is_generic']
                : ($brandName === '' || ($proposedIngredient !== null && $brandName === $proposedIngredient));

            // Ensamblar/limpiar de forma determinista el nombre canónico (SIN tildes, sin lab y sin principio activo si hay marca)
            $labToStrip = $extractedLab ?: ($product->laboratory_name ? (string) $product->laboratory_name : null);
            $proposedName = $this->assembleCanonicalName(
                rawStandardized: (string) ($item['standardized_name'] ?? ''),
                isGeneric: $isGeneric,
                brandName: $brandName !== '' ? $brandName : null,
                activeIngredient: $proposedIngredient,
                dosage: isset($item['dosage']) && is_string($item['dosage']) ? trim($item['dosage']) : null,
                form: isset($item['form']) && is_string($item['form']) ? trim($item['form']) : null,
                packQty: isset($item['pack_qty']) && is_string($item['pack_qty']) ? trim($item['pack_qty']) : null,
                laboratoryToStrip: $labToStrip,
                originalName: $originalName
            );

            // Resolver acción sobre el laboratorio (conservar, asignar existente, crear o conflicto)
            $labResolution = $this->laboratoryResolver->resolveAction(
                $product->laboratory_id !== null ? (int) $product->laboratory_id : null,
                $extractedLab,
                $originalName
            );

            // Ejecutar validaciones deterministas post-IA
            $flags = $this->validateProposal(
                $originalName,
                $proposedName,
                $product->laboratory_name ? (string) $product->laboratory_name : null,
                $extractedLab,
                $labResolution['flag'],
                $proposedIngredient,
                $isGeneric
            );

            $status = ($confidence === 'high' && empty($flags))
                ? StandardizationStatusEnum::Approved->value
                : StandardizationStatusEnum::NeedsReview->value;

            $results[] = [
                'product_id' => (int) $product->id,
                'barcode' => $product->barcode ? trim((string) $product->barcode) : null,
                'original_name' => $originalName,
                'proposed_name' => $proposedName !== '' ? $proposedName : null,
                'original_active_ingredient' => $product->active_ingredient ? trim((string) $product->active_ingredient) : null,
                'proposed_active_ingredient' => $proposedIngredient,
                'original_laboratory_id' => $product->laboratory_id !== null ? (int) $product->laboratory_id : null,
                'extracted_laboratory' => ($extractedLab !== null && $extractedLab !== '') ? Str::upper($extractedLab) : null,
                'resolved_laboratory_id' => $labResolution['resolved_laboratory_id'],
                'proposed_laboratory_name' => $labResolution['proposed_laboratory_name'],
                'lab_action' => $labResolution['action']->value,
                'confidence' => $confidence,
                'validation_flags' => json_encode($flags, JSON_UNESCAPED_UNICODE),
                'status' => $status,
                'batch_id' => $batchId,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $results;
    }

    /**
     * Persistir resultados en la tabla de staging product_name_standardizations.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public function saveStagingResults(array $rows, ?string $connection = null): void
    {
        if (empty($rows)) {
            return;
        }

        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureStagingTableExists($conn);

        DB::connection($conn)
            ->table('product_name_standardizations')
            ->upsert(
                $rows,
                ['product_id'],
                [
                    'barcode',
                    'original_name',
                    'proposed_name',
                    'original_active_ingredient',
                    'proposed_active_ingredient',
                    'original_laboratory_id',
                    'extracted_laboratory',
                    'resolved_laboratory_id',
                    'proposed_laboratory_name',
                    'lab_action',
                    'confidence',
                    'validation_flags',
                    'status',
                    'batch_id',
                    'updated_at',
                ]
            );
    }

    /**
     * Aplicar en products y laboratories los registros aprobados en staging.
     *
     * @param array<string, true> $excludedBarcodes Mapa de códigos de barras protegidos a omitir
     * @return array{applied: int, labs_created: int, labs_assigned: int, skipped: int}
     */
    public function applyApproved(
        bool $createMissingLabs = true,
        ?string $connection = null,
        array $excludedBarcodes = []
    ): array {
        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureStagingTableExists($conn);
        $this->laboratoryResolver->loadFromConnection($conn);

        $rows = DB::connection($conn)
            ->table('product_name_standardizations')
            ->where('status', StandardizationStatusEnum::Approved->value)
            ->whereNull('applied_at')
            ->orderBy('product_id')
            ->get();

        $applied = 0;
        $labsCreated = 0;
        $labsAssigned = 0;
        $skipped = 0;

        $hasLockColumn = Schema::connection($conn)->hasColumn('products', 'is_name_locked');
        $lockedIds = [];
        if ($hasLockColumn) {
            $lockedIds = DB::connection($conn)
                ->table('products')
                ->where('is_name_locked', true)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->flip()
                ->toArray();
        }

        /** @var array<string, int> $newLabsCache */
        $newLabsCache = [];

        foreach ($rows as $row) {
            if (isset($lockedIds[(int) $row->product_id])) {
                $skipped++;
                continue;
            }

            $barcode = $row->barcode !== null ? trim((string) $row->barcode) : '';
            if ($barcode !== '' && isset($excludedBarcodes[$barcode])) {
                $skipped++;
                continue;
            }

            if (empty($row->proposed_name)) {
                $skipped++;
                continue;
            }

            $labIdToAssign = null;
            $labAction = StandardizationLabActionEnum::tryFrom((string) $row->lab_action);

            if ($labAction === StandardizationLabActionEnum::AssignExisting && !empty($row->resolved_laboratory_id)) {
                $labIdToAssign = (int) $row->resolved_laboratory_id;
            } elseif ($labAction === StandardizationLabActionEnum::CreateNew && !empty($row->proposed_laboratory_name)) {
                if (!$createMissingLabs) {
                    $skipped++;
                    continue;
                }

                $normalizedNew = $this->laboratoryResolver->normalize((string) $row->proposed_laboratory_name);
                if (isset($newLabsCache[$normalizedNew])) {
                    $labIdToAssign = $newLabsCache[$normalizedNew];
                } else {
                    $existing = $this->laboratoryResolver->findExisting((string) $row->proposed_laboratory_name);
                    if ($existing !== null) {
                        $labIdToAssign = $existing['id'];
                        $newLabsCache[$normalizedNew] = $labIdToAssign;
                    } else {
                        $labIdToAssign = (int) DB::connection($conn)->table('laboratories')->insertGetId([
                            'name' => $this->laboratoryResolver->formatCanonicalLabName((string) $row->proposed_laboratory_name),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $newLabsCache[$normalizedNew] = $labIdToAssign;
                        $labsCreated++;
                    }
                }
            }

            $updatePayload = [
                'name' => (string) $row->proposed_name,
                'updated_at' => now(),
            ];

            // Actualizar active_ingredient si estaba vacío o si la versión normalizada mejora/corrige la actual
            $origNormalizedIng = $this->normalizeActiveIngredient(
                $row->original_active_ingredient !== null ? (string) $row->original_active_ingredient : null
            );
            $propNormalizedIng = $this->normalizeActiveIngredient(
                $row->proposed_active_ingredient !== null ? (string) $row->proposed_active_ingredient : null
            );
            if ($propNormalizedIng !== null && $propNormalizedIng !== '' && $propNormalizedIng !== $origNormalizedIng) {
                $updatePayload['active_ingredient'] = $propNormalizedIng;
            }

            if ($labIdToAssign !== null) {
                $updatePayload['laboratory_id'] = $labIdToAssign;
                $labsAssigned++;
            }

            DB::connection($conn)->transaction(function () use ($conn, $row, $updatePayload, $labIdToAssign): void {
                DB::connection($conn)
                    ->table('products')
                    ->where('id', $row->product_id)
                    ->update($updatePayload);

                $stagingUpdate = [
                    'status' => StandardizationStatusEnum::Applied->value,
                    'applied_at' => now(),
                    'updated_at' => now(),
                ];

                if ($labIdToAssign !== null) {
                    $stagingUpdate['resolved_laboratory_id'] = $labIdToAssign;
                }

                DB::connection($conn)
                    ->table('product_name_standardizations')
                    ->where('id', $row->id)
                    ->update($stagingUpdate);
            });

            $applied++;
        }

        return [
            'applied' => $applied,
            'labs_created' => $labsCreated,
            'labs_assigned' => $labsAssigned,
            'skipped' => $skipped,
        ];
    }

    /**
     * Obtener resumen de registros en staging agrupados por estado y acción de laboratorio.
     *
     * @return array{by_status: array<string, int>, by_lab_action: array<string, int>, new_labs: array<int, string>}
     */
    public function getStagingSummary(?string $connection = null): array
    {
        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureStagingTableExists($conn);

        $byStatus = DB::connection($conn)
            ->table('product_name_standardizations')
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(static fn ($v): int => (int) $v)
            ->toArray();

        $byLabAction = DB::connection($conn)
            ->table('product_name_standardizations')
            ->selectRaw('lab_action, COUNT(*) as total')
            ->groupBy('lab_action')
            ->pluck('total', 'lab_action')
            ->map(static fn ($v): int => (int) $v)
            ->toArray();

        $newLabs = DB::connection($conn)
            ->table('product_name_standardizations')
            ->where('lab_action', StandardizationLabActionEnum::CreateNew->value)
            ->whereNull('applied_at')
            ->whereNotNull('proposed_laboratory_name')
            ->distinct()
            ->orderBy('proposed_laboratory_name')
            ->pluck('proposed_laboratory_name')
            ->toArray();

        return [
            'by_status' => $byStatus,
            'by_lab_action' => $byLabAction,
            'new_labs' => $newLabs,
        ];
    }

    /**
     * Exportar a CSV los registros que requieren revisión manual.
     */
    public function exportNeedsReviewCsv(string $filePath, ?string $connection = null): int
    {
        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureStagingTableExists($conn);

        $rows = DB::connection($conn)
            ->table('product_name_standardizations')
            ->where('status', StandardizationStatusEnum::NeedsReview->value)
            ->orderBy('id')
            ->get();

        $dir = dirname($filePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $handle = fopen($filePath, 'w');
        if ($handle === false) {
            throw new \RuntimeException("No se pudo abrir el archivo CSV para escritura: {$filePath}");
        }

        // Escribir BOM UTF-8 para correcta visualización en Excel
        fwrite($handle, "\xEF\xBB\xBF");

        fputcsv($handle, [
            'product_id',
            'barcode',
            'original_name',
            'proposed_name',
            'original_active_ingredient',
            'proposed_active_ingredient',
            'original_laboratory_id',
            'extracted_laboratory',
            'proposed_laboratory_name',
            'lab_action',
            'confidence',
            'validation_flags',
        ]);

        foreach ($rows as $row) {
            fputcsv($handle, [
                $row->product_id,
                $row->barcode,
                $row->original_name,
                $row->proposed_name,
                $row->original_active_ingredient,
                $row->proposed_active_ingredient,
                $row->original_laboratory_id,
                $row->extracted_laboratory,
                $row->proposed_laboratory_name,
                $row->lab_action,
                $row->confidence,
                $row->validation_flags,
            ]);
        }

        fclose($handle);

        return $rows->count();
    }

    private ?string $lastAiError = null;

    /**
     * Retornar el último error ocurrido en la llamada a Gemini (para diagnóstico en UI/Job).
     */
    public function getLastAiError(): ?string
    {
        return $this->lastAiError;
    }

    /**
     * Ejecutar llamada a Gemini mediante el cliente centralizado (rotación dinámica por costo/cuota, solo BD).
     *
     * @param array<int, array<string, mixed>> $productsPayload
     * @return array<int, array<string, mixed>>|null
     */
    private function callGeminiWithBackoff(array $productsPayload, ?string $connection = null): ?array
    {
        $this->lastAiError = null;
        $prompt = $this->buildPrompt($productsPayload);

        $responseSchema = [
            'type' => 'ARRAY',
            'items' => [
                'type' => 'OBJECT',
                'properties' => [
                    'id' => ['type' => 'INTEGER'],
                    'is_generic' => ['type' => 'BOOLEAN'],
                    'brand_name' => ['type' => 'STRING', 'nullable' => true],
                    'active_ingredient' => ['type' => 'STRING', 'nullable' => true],
                    'dosage' => ['type' => 'STRING', 'nullable' => true],
                    'form' => ['type' => 'STRING', 'nullable' => true],
                    'pack_qty' => ['type' => 'STRING', 'nullable' => true],
                    'standardized_name' => ['type' => 'STRING'],
                    'extracted_laboratory' => ['type' => 'STRING', 'nullable' => true],
                    'confidence' => ['type' => 'STRING', 'enum' => ['high', 'medium', 'low']],
                ],
                'required' => [
                    'id',
                    'is_generic',
                    'standardized_name',
                    'confidence',
                ],
            ],
        ];

        $client = app(\App\Services\Ai\GeminiClientService::class);
        $result = $client->generateContent([
            'contents' => [
                [
                    'parts' => [
                        ['text' => $prompt],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0,
                'responseMimeType' => 'application/json',
                'responseSchema' => $responseSchema,
                'thinkingConfig' => ['thinkingBudget' => 0],
            ],
        ], $connection, 90, true);

        if ($result['ok'] && is_array($result['json'])) {
            return $result['json'];
        }

        $this->lastAiError = $result['error'] ?? 'Gemini no devolvió resultados válidos.';
        return null;
    }

    /**
     * Construir el prompt canónico con separación estricta Marca vs Genérico, SIN TILDES y glosario cerrado.
     *
     * @param array<int, array<string, mixed>> $productsPayload
     */
    private function buildPrompt(array $productsPayload): string
    {
        $forms = implode(', ', self::ALLOWED_FORMS);
        $jsonPayload = json_encode($productsPayload, JSON_UNESCAPED_UNICODE);

        return <<<PROMPT
Actúa como un Farmacéutico Experto en estandarización de catálogos ERP en Venezuela.
Debes descomponer y normalizar cada producto al formato canónico exacto del ERP.

PLANTILLAS DE "standardized_name":
- Sólidos orales: [BASE] [DOSIS] [FORMA] X [CANTIDAD]
- Líquidos/suspensiones/gotas: [BASE] [CONCENTRACION] [FORMA] X [VOLUMEN]
- Tópicos: [BASE] [CONCENTRACION] [FORMA] X [PESO]
- Misceláneos/insumos/ortopedia: [MARCA/PRODUCTO] [VARIANTE/TALLA/MEDIDA/COLOR] (agregar "X [CANTIDAD]" SOLO si el nombre original trae una cantidad explícita)

REGLAS OBLIGATORIAS (CUMPLIMIENTO ESTRICTO):
1. SIEMPRE EN MAYUSCULAS Y SIN TILDES (A, E, I, O, U sin acentos; conservar Ñ). Ejemplo: "ACIDO", "POTASICO", "SOLUCION", "PEDIATRICO".
2. SEPARACION MARCA COMERCIAL VS PRINCIPIO ACTIVO (CRITICO):
   - Si el producto tiene MARCA COMERCIAL (ej: ATAMEL, COZAAR, BRUGESIC, AUGMENTIN, BREXIN, DOL, TERAGRIP, TACHIPIRIN, LOSEC, FUNGEX, ZUKADRYL), INCLUSO si la marca aparece ENTRE PARENTESIS después del principio activo (ej: "DIFENHIDRAMINA HCI / CALAMINA ( ZUKADRYL ) LOCION 100 ML"):
     * "is_generic" = false
     * "brand_name" = SOLO la marca comercial (y su variante comercial como FORTE, PLUS, PED, ADU, RETARD, DUO, XR).
     * "active_ingredient" = OBLIGATORIO identificar el principio activo completo en MAYUSCULAS SIN TILDES (sin dosis, sin sales redundantes innecesarias si aplica, sin forma; si son 2+ moléculas separarlas con " + "), AUNQUE EL NOMBRE ORIGINAL NO LO MENCIONE (ej: FUNGEX -> "TERBINAFINA", ATAMEL -> "ACETAMINOFEN", COZAAR -> "LOSARTAN POTASICO", "DIFENHIDRAMINA HCI / CALAMINA ( ZUKADRYL )" -> "DIFENHIDRAMINA + CALAMINA"). Si es un medicamento de marca poco común y no estás seguro de su molécula, devuelve null y "confidence" = "medium".
     * PROHIBIDO incluir el principio activo dentro de "standardized_name" ni entre paréntesis ni pegado a la marca. Cuando la entrada traiga "PRINCIPIO ACTIVO ( MARCA )", extraer la marca como "brand_name" y sacar el principio activo a "active_ingredient".
   - Si el producto es GENERICO (no tiene marca comercial, se vende por el nombre del principio activo):
     * "is_generic" = true
     * "brand_name" = null
     * "active_ingredient" = principio activo limpio en MAYUSCULAS SIN TILDES (separando combinaciones con " + ").
     * La presencia de siglas de liberación prolongada o variante (LP, XR, SR, ER, CR, MR, RETARD, AP) NO significa que se deba borrar, omitir ni vaciar el nombre/principio activo del producto en "standardized_name" ni tratarlo como marca separada; conservar siempre el principio activo + la sigla en "standardized_name" (ej: "METFORMINA LAT500 LP 30TA" -> "is_generic": true, "brand_name": null, "active_ingredient": "METFORMINA", "standardized_name": "METFORMINA 500MG LP TAB X 30").
     * En "standardized_name", si es de 1 molécula: "[PRINCIPIO] [DOSIS] [FORMA] X [CANTIDAD]".
     * En "standardized_name", si es COMBINADO (2+ principios activos con dosis), usar SIEMPRE el formato emparejado con " + ": "[PRINCIPIO 1] [DOSIS 1] + [PRINCIPIO 2] [DOSIS 2] [FORMA] X [CANTIDAD]" (ej: "AMOXICILINA 875MG + ACIDO CLAVULANICO 125MG TAB X 10", NUNCA "AMOXICILINA / ACIDO CLAVULANICO 875/125MG TAB X 10").
   - Si es misceláneo, cosmético, higiene o insumo médico sin principio activo farmacológico:
     * "is_generic" = false, "active_ingredient" = null, "brand_name" = marca/nombre comercial limpio.
3. PROHIBIDO incluir el nombre o abreviatura del laboratorio fabricante dentro de "standardized_name" ni en "brand_name".
   - Si el texto contiene laboratorio (ej: GENVEN, OFTALMI, CALOX, ELTER, MK, LA SANTE, LETI, VALMORCA, MEYER, BIOFARMA, LAB. X, o "detected_lab_hint" / "current_laboratory"), extraerlo en "extracted_laboratory" (sin C.A., S.A., LAB.). Si no hay laboratorio en el texto, devolver null.
4. FORMATO Y ESPACIADO:
   - Unidades pegadas al número: 50MG, 500MG, 60ML, 15G, 0.05%, 250MG/5ML, 875/125MG.
   - Separar siempre dosis y forma con un espacio: "500MG TAB", NUNCA "500MGTAB".
   - Separador de cantidad siempre "X " con espacio: "X 10", "X 30", "X 60ML", "X 15G".
   - Expandir preposiciones abreviadas: "C/" -> "CON " (ej: C/BOLSA -> CON BOLSA, C/ORIFICIO -> CON ORIFICIO) y "S/" -> "SIN " (ej: S/AZUCAR -> SIN AZUCAR). No expandir C/U, S/N, S/A, S/L ni fracciones con números.
   - Estandarizar público/edad SIEMPRE a "ADU" (ADULTO, ADULTOS, AD., ADU., ADUL.) y "PED" (PEDIATRICO, PEDIATRICA, PED., INFANTIL, NIÑO, NIÑOS). PROHIBIDO omitir "PED" si aparece en el nombre original (ej: "PEDIACORT 3MG JBE PED X 60ML" debe conservar "PED"). Excepciones: no alterar "VITAMINA AD", ni convertir "PARA NIÑOS" / "DE NIÑOS" en "PARA PED" / "DE PED" (ej: "ACEITE PARA NIÑOS X 220ML" se conserva como "ACEITE PARA NIÑOS X 220ML").
   - Cuando la presentación sea vaginal (VAGINAL, VAGINALES, VAG.), conservar SIEMPRE "VAG" junto a la forma (ej: "CAP VAG", "TAB VAG", "CREM VAG", "GEL VAG").
   - Cuando la presentación sea tópica (TOPICO, TOPICA, TOPICOS, TOPICAS, TOP.), conservar SIEMPRE "TOP" junto a la forma (ej: "SOL TOP", "CREM TOP", "UNG TOP", "GEL TOP").
   - Cuando la presentación sea masticable (MASTICABLE, MASTICABLES, MAST.), conservar SIEMPRE "MAST" junto a la forma (ej: "TAB MAST", "COMP MAST", "ALBENDAZOL 200MG TAB MAST X 2").
   - Todo lo referente a inyectable, inyectado, ampolla o ampolleta (INYECTABLE, INYECTADO, INJ, INY, AMPOLLA, AMPOLLETA) se estandariza SIEMPRE a "AMP".
   - Expandir abreviaturas de desodorante (DESOD, DESOD., DESODOR, DESODOR., DESODORANT) siempre a "DESODORANTE".
   - Expandir abreviaturas de cepillo dental (CEPILLO/DENT, CEPILLO DENT, CEP/DENT) siempre a "CEPILLO DENTAL".
   - Expandir abreviaturas de toallas húmedas (TOA HUM, TOA. HUM., TOALL HUM, TOALLAS HUM) siempre a "TOALLAS HUMEDAS".
   - En productos MICROPORE: traducir material al español (PLASTIC -> PLASTICO, PAPER -> PAPEL, CLOTH/FABRIC -> TELA, SILK -> SEDA), eliminar "COVER", y eliminar la medida en yardas ("X 10 YDS") dejando solo el primer número (pulgadas). Ej: "ADHESIVO MICROPORE PLASTIC COVER 1 X 10 YDS" -> "ADHESIVO MICROPORE PLASTICO 1".
   - Si el nombre original contiene "BLISTER" (o "BLÍSTER", "BLISTERES", "BLIS"), conservar SIEMPRE la palabra "BLISTER" (sin tilde) en "standardized_name". Ej: "FESTAL TAB X 4 BLÍSTER" -> "FESTAL TAB X 4 BLISTER".
   - Si el nombre original contiene "SUBLINGUAL" (o "SUBLINGUALES", "SUBLING."), conservar SIEMPRE "SUBLINGUAL" junto a la forma (ej: "DOLAK SL 30MG TAB SUBLINGUAL X 4").
   - Si el nombre original contiene "YODADO" o "YODADA" (o "IODADO"/"IODADA"), conservarlo SIEMPRE en "standardized_name" (ej: "ALCOHOL YODADO SPRAY X 120ML", "POVIDONA YODADA SOL TOP").
   - Usar únicamente formas del glosario cerrado en "form" y en "standardized_name": {$forms}.
   - Sin paréntesis innecesarios, sin guiones sueltos, sin fechas de vencimiento (FV/EXP).
5. ANTI-ALUCINACION, LIMPIEZA DE CODIGOS Y VARIANTES (CRITICO):
   - PROHIBIDO inventar dosis, concentraciones, formas o cantidades ("X 1", "X 10", etc.) que NO estén presentes en el nombre original. Si no trae cantidad, devuelve "pack_qty": null y NO agregues "X 1".
   - ELIMINAR siempre códigos referenciales con prefijo (COD, CODIGO, REF, REFERENCIA, ART, ARTICULO, SKU, ITEM) como "COD.63120F", "REF. 4450", "ART 123", "SKU-99".
   - PROHIBIDO eliminar atributos diferenciadores como TALLA (ej: TALLA S, TALLA M, TALLA L, TALLA XL, TALLA XXL, TALLA UNICA), tamaño, calibre, edad (ADU/PED), sabor, color o presentación. En ortopedia e insumos (rodilleras, fajas, soportes, vendas, pañales, guantes), CONSERVA SIEMPRE la talla en "standardized_name" y en "brand_name".
   - Si el texto es ambiguo o truncado, marca "confidence" como "medium" o "low".

EJEMPLOS EXACTOS (SEGUIR ESTE ESTANDAR):
- Entrada: "CABESTRILLO C/BOLSA AD. FUCSIA FORMA ELASTICA COD.63120F"
  Salida: {"id":10,"is_generic":false,"brand_name":"CABESTRILLO CON BOLSA ADU FUCSIA FORMA ELASTICA","active_ingredient":null,"dosage":null,"form":null,"pack_qty":null,"standardized_name":"CABESTRILLO CON BOLSA ADU FUCSIA FORMA ELASTICA","extracted_laboratory":null,"confidence":"high"}
- Entrada: "METREN 500MG CAP BLANDAS VAGINALES X 10"
  Salida: {"id":11,"is_generic":false,"brand_name":"METREN","active_ingredient":"METRONIDAZOL","dosage":"500MG","form":"CAP","pack_qty":"10","standardized_name":"METREN 500MG CAP VAG X 10","extracted_laboratory":null,"confidence":"high"}
- Entrada: "RODILLERA C/ORIFICIO NEOPRENO TALLA XL DISPRO"
  Salida: {"id":8,"is_generic":false,"brand_name":"RODILLERA CON ORIFICIO NEOPRENO TALLA XL","active_ingredient":null,"dosage":null,"form":null,"pack_qty":null,"standardized_name":"RODILLERA CON ORIFICIO NEOPRENO TALLA XL","extracted_laboratory":"DISPRO","confidence":"high"}
- Entrada: "SOPORTE DE ROTULA TALLA L DISPROMED"
  Salida: {"id":9,"is_generic":false,"brand_name":"SOPORTE DE ROTULA TALLA L","active_ingredient":null,"dosage":null,"form":null,"pack_qty":null,"standardized_name":"SOPORTE DE ROTULA TALLA L","extracted_laboratory":"DISPROMED","confidence":"high"}
- Entrada: "AMOXICILINA 875MG + ACIDO CLAV. 125MG CJ X 10 TABL (VINCENTI) FV. 11/2027"
  Salida: {"id":12,"is_generic":true,"brand_name":null,"active_ingredient":"AMOXICILINA + ACIDO CLAVULANICO","dosage":"875/125MG","form":"TAB","pack_qty":"10","standardized_name":"AMOXICILINA 875MG + ACIDO CLAVULANICO 125MG TAB X 10","extracted_laboratory":"VINCENTI","confidence":"high"}
- Entrada: "DIFENHIDRAMINA HCI / CALAMINA ( ZUKADRYL ) LOCION 100 ML"
  Salida: {"id":13,"is_generic":false,"brand_name":"ZUKADRYL","active_ingredient":"DIFENHIDRAMINA + CALAMINA","dosage":null,"form":"LOC","pack_qty":"100ML","standardized_name":"ZUKADRYL LOC X 100ML","extracted_laboratory":null,"confidence":"high"}
- Entrada: "ATAMEL (ACETAMINOFEN) 500 MG TABLETAS X10 PFIZER"
  Salida: {"id":1,"is_generic":false,"brand_name":"ATAMEL","active_ingredient":"ACETAMINOFEN","dosage":"500MG","form":"TAB","pack_qty":"10","standardized_name":"ATAMEL 500MG TAB X 10","extracted_laboratory":"PFIZER","confidence":"high"}
- Entrada: "BRUGESIC IBUPROFENO 400MGTAB X20"
  Salida: {"id":2,"is_generic":false,"brand_name":"BRUGESIC","active_ingredient":"IBUPROFENO","dosage":"400MG","form":"TAB","pack_qty":"20","standardized_name":"BRUGESIC 400MG TAB X 20","extracted_laboratory":null,"confidence":"high"}
- Entrada: "COZAAR LOSARTAN POTASICO 50MG COMP X 30"
  Salida: {"id":3,"is_generic":false,"brand_name":"COZAAR","active_ingredient":"LOSARTAN POTASICO","dosage":"50MG","form":"COMP","pack_qty":"30","standardized_name":"COZAAR 50MG COMP X 30","extracted_laboratory":null,"confidence":"high"}
- Entrada: "LOSARTAN POTÁSICO 50 MG TAB X30 GENVEN"
  Salida: {"id":4,"is_generic":true,"brand_name":null,"active_ingredient":"LOSARTAN POTASICO","dosage":"50MG","form":"TAB","pack_qty":"30","standardized_name":"LOSARTAN POTASICO 50MG TAB X 30","extracted_laboratory":"GENVEN","confidence":"high"}
- Entrada: "AUGMENTIN AMOXICILINA/ACIDO CLAVULANICO 875/125MG TAB X 14 GSK"
  Salida: {"id":5,"is_generic":false,"brand_name":"AUGMENTIN","active_ingredient":"AMOXICILINA + ACIDO CLAVULANICO","dosage":"875/125MG","form":"TAB","pack_qty":"14","standardized_name":"AUGMENTIN 875/125MG TAB X 14","extracted_laboratory":"GSK","confidence":"high"}
- Entrada: "AMOXICILINA 250MG/5ML SUSPENSION 60 ML CALOX"
  Salida: {"id":6,"is_generic":true,"brand_name":null,"active_ingredient":"AMOXICILINA","dosage":"250MG/5ML","form":"SUSP","pack_qty":"60ML","standardized_name":"AMOXICILINA 250MG/5ML SUSP X 60ML","extracted_laboratory":"CALOX","confidence":"high"}
- Entrada: "BETAMETASONA 0,05% CREMA 15 GR"
  Salida: {"id":7,"is_generic":true,"brand_name":null,"active_ingredient":"BETAMETASONA","dosage":"0.05%","form":"CREM","pack_qty":"15G","standardized_name":"BETAMETASONA 0.05% CREM X 15G","extracted_laboratory":null,"confidence":"high"}

PRODUCTOS A PROCESAR:
{$jsonPayload}

RESPUESTA: Devuelve ÚNICAMENTE el arreglo JSON conforme al esquema.
PROMPT;
    }

    /**
     * Ensamblar y normalizar de forma determinista el nombre canónico a partir de los campos
     * devueltos por la IA, garantizando ausencia de tildes, laboratorios, tokens pegados y
     * remoción obligatoria del principio activo cuando el producto tiene marca comercial.
     */
    private function assembleCanonicalName(
        string $rawStandardized,
        bool $isGeneric,
        ?string $brandName,
        ?string $activeIngredient,
        ?string $dosage,
        ?string $form,
        ?string $packQty,
        ?string $laboratoryToStrip,
        ?string $originalName = null
    ): string {
        $ingredientToStrip = (!$isGeneric && $brandName !== null && $activeIngredient !== null)
            ? $activeIngredient
            : null;

        $origUpper = $originalName !== null ? $this->stripAccentsUpper($originalName) : '';
        // Evitar cantidad inventada "X 1" si el original no traía cantidad explícita
        $origHasExplicitOne = $origUpper === ''
            || preg_match('/(?:\bX\s*1\b|\b1\s*(?:UNI|UND|UNID|UNIDAD|PIEZA|PZA|PAR|CAJA|FCO|AMP|SOB|TAB|CAP)\b)/u', $origUpper) === 1;

        $safePackQty = $packQty;
        if ($safePackQty !== null && !$origHasExplicitOne && preg_match('/^X?\s*1$/u', trim($safePackQty)) === 1) {
            $safePackQty = null;
        }

        // Intentar ensamblar desde componentes atómicos si tenemos base clara
        $base = $isGeneric ? $activeIngredient : $brandName;
        $candidate = '';

        if ($base !== null && trim($base) !== '') {
            $cleanBase = $this->normalizeDeterministic($base, $laboratoryToStrip, $ingredientToStrip);
            $cleanDosage = ($dosage !== null && trim($dosage) !== '')
                ? $this->normalizeDeterministic($dosage)
                : '';

            $pairedBase = ($isGeneric && $cleanDosage !== '')
                ? $this->buildPairedGenericBase($cleanBase, $cleanDosage)
                : null;

            $parts = [$pairedBase ?? $cleanBase];

            if ($pairedBase === null && $cleanDosage !== '' && !str_contains($cleanBase, $cleanDosage)) {
                $parts[] = $cleanDosage;
            }

            if ($form !== null && trim($form) !== '') {
                $cleanForm = $this->normalizeDeterministic($form);
                if ($cleanForm !== '' && !preg_match('/\b' . preg_quote($cleanForm, '/') . '\b/u', implode(' ', $parts))) {
                    $parts[] = $cleanForm;
                }
            }

            if ($safePackQty !== null && trim($safePackQty) !== '') {
                $cleanPack = $this->stripAccentsUpper(trim($safePackQty));
                $cleanPack = preg_replace('/^X\s*/u', '', $cleanPack) ?? $cleanPack;
                $cleanPack = preg_replace('/(\d+(?:\.\d+)?)\s*(ML|G|GR|CC|UNI|TAB|CAP|COMP|SOB|AMP)\b/u', '$1$2', $cleanPack) ?? $cleanPack;
                $cleanPack = preg_replace('/(\d+(?:\.\d+)?)GR\b/u', '$1G', $cleanPack) ?? $cleanPack;
                if ($cleanPack !== '') {
                    $parts[] = 'X ' . $cleanPack;
                }
            }

            $assembled = trim(implode(' ', array_filter($parts)));
            if ($assembled !== '') {
                $candidate = $assembled;
            }
        }

        // Si no se pudo ensamblar desde atómicos o la IA dio más detalle válido (ej. misceláneo sin dosificación), usar rawStandardized normalizado
        if ($candidate === '' || ($dosage === null && $form === null && $safePackQty === null && trim($rawStandardized) !== '')) {
            $candidate = trim($rawStandardized) !== '' ? $rawStandardized : $candidate;
        }

        $final = $this->stripAccentsUpper($this->normalizeDeterministic($candidate, $laboratoryToStrip, $ingredientToStrip));

        // Quitar "X 1" al final si fue inventado por la IA y el original no lo contenía
        if (!$origHasExplicitOne) {
            $final = trim(preg_replace('/\s+X\s*1$/u', '', $final) ?? $final);
        }

        // Restaurar VAG si el nombre original indica vía vaginal (ej. VAGINAL, VAGINALES, VAG.) y la IA lo omitió
        if (
            $origUpper !== ''
            && preg_match('/\b(?:VAGINAL(?:ES)?|VAG)\b/u', $origUpper) === 1
            && preg_match('/\b(?:VAG|OVU)\b/u', $final) !== 1
        ) {
            if (preg_match('/\s+X\s+\d/u', $final) === 1) {
                $final = preg_replace('/(\s+X\s+\d)/u', ' VAG$1', $final, 1) ?? ($final . ' VAG');
            } else {
                $final = trim($final . ' VAG');
            }
        }

        // Restaurar PED si el nombre original indica uso pediátrico/infantil y la IA lo omitió
        // Excluir frases naturales como "PARA NIÑOS" / "DE NIÑOS" (ej. ACEITE PARA NIÑOS X 220ML)
        if (
            $origUpper !== ''
            && preg_match('/\b(?:PEDIATRIC[OA]S?|PED|INFANTIL(?:ES)?|INF)\.?(?=\s|$|[),.;:\-\/])|(?<!\bPARA\s)(?<!\bDE\s)\bNI[NÑ][OA]S?(?=\s|$|[),.;:\-\/])/u', $origUpper) === 1
            && preg_match('/\bPED\b/u', $final) !== 1
            && preg_match('/\b(?:PARA|DE)\s+NI[NÑ][OA]S?\b/u', $origUpper) !== 1
        ) {
            if (preg_match('/\s+X\s+\d/u', $final) === 1) {
                $final = preg_replace('/(\s+X\s+\d)/u', ' PED$1', $final, 1) ?? ($final . ' PED');
            } else {
                $final = trim($final . ' PED');
            }
        }

        // Restaurar LP (liberación prolongada) si el nombre original lo contenía como token independiente y la IA lo omitió
        if (
            $origUpper !== ''
            && preg_match('/\bLP\b/u', $origUpper) === 1
            && preg_match('/\bLP\b/u', $final) !== 1
        ) {
            if (preg_match('/\s+X\s+\d/u', $final) === 1) {
                $final = preg_replace('/(\s+X\s+\d)/u', ' LP$1', $final, 1) ?? ($final . ' LP');
            } else {
                $final = trim($final . ' LP');
            }
        }

        // Restaurar MAST si el nombre original indica presentación masticable (MASTICABLE, MASTICABLES, MAST.) y la IA lo omitió
        if (
            $origUpper !== ''
            && preg_match('/\b(?:MASTICABLES?|MAST)\.?(?=\s|$|[),.;:\-\/])/u', $origUpper) === 1
            && preg_match('/\bMAST\b/u', $final) !== 1
        ) {
            if (preg_match('/\s+X\s+\d/u', $final) === 1) {
                $final = preg_replace('/(\s+X\s+\d)/u', ' MAST$1', $final, 1) ?? ($final . ' MAST');
            } else {
                $final = trim($final . ' MAST');
            }
        }

        // Restaurar TOP si el nombre original indica vía tópica (ej. TOPICO, TOPICA, TOP.) y la IA lo omitió
        if (
            $origUpper !== ''
            && preg_match('/\b(?:TOPIC[OA]S?|TOP)\b/u', $origUpper) === 1
            && preg_match('/\bTOP\b/u', $final) !== 1
        ) {
            if (preg_match('/\s+X\s+\d/u', $final) === 1) {
                $final = preg_replace('/(\s+X\s+\d)/u', ' TOP$1', $final, 1) ?? ($final . ' TOP');
            } else {
                $final = trim($final . ' TOP');
            }
        }

        // Restaurar SUBLINGUAL si el nombre original lo contenía y la IA lo omitió
        if (
            $origUpper !== ''
            && preg_match('/\bSUBLING(?:UAL(?:ES)?)?\b/u', $origUpper) === 1
            && preg_match('/\bSUBLINGUAL\b/u', $final) !== 1
        ) {
            if (preg_match('/\s+X\s+\d/u', $final) === 1) {
                $final = preg_replace('/(\s+X\s+\d)/u', ' SUBLINGUAL$1', $final, 1) ?? ($final . ' SUBLINGUAL');
            } else {
                $final = trim($final . ' SUBLINGUAL');
            }
        }

        // Restaurar YODADO/YODADA si el nombre original lo contenía y la IA lo omitió
        if (
            $origUpper !== ''
            && preg_match('/\b(?:YODAD[OA]|IODAD[OA])\b/u', $origUpper, $iodineMatch) === 1
            && preg_match('/\b(?:YODAD[OA]|IODAD[OA])\b/u', $final) !== 1
        ) {
            $iodineToken = str_starts_with($iodineMatch[0], 'I')
                ? ('Y' . mb_substr($iodineMatch[0], 1))
                : $iodineMatch[0];
            if (preg_match('/\b(ALCOHOL|POVIDONA)\b/u', $final) === 1) {
                $final = preg_replace('/\b(ALCOHOL|POVIDONA)\b/u', '$1 ' . $iodineToken, $final, 1) ?? ($final . ' ' . $iodineToken);
            } elseif (preg_match('/\s+(?:TAB|CAP|COMP|AMP|JBE|SUSP|SOL|CREM|GEL|UNG|GOT|SUP|SOB|FCO|OVU|SPRAY|LOC|POLV|POM|X\s+\d)/u', $final) === 1) {
                $final = preg_replace('/(\s+(?:TAB|CAP|COMP|AMP|JBE|SUSP|SOL|CREM|GEL|UNG|GOT|SUP|SOB|FCO|OVU|SPRAY|LOC|POLV|POM|X\s+\d))/u', ' ' . $iodineToken . '$1', $final, 1) ?? ($final . ' ' . $iodineToken);
            } else {
                $final = trim($final . ' ' . $iodineToken);
            }
        }

        // Restaurar BLISTER si el nombre original lo contenía y la IA lo omitió
        if (
            $origUpper !== ''
            && preg_match('/\b(?:BLISTER(?:ES)?|BLIS)\b/u', $origUpper) === 1
            && preg_match('/\bBLISTER\b/u', $final) !== 1
        ) {
            $final = trim($final . ' BLISTER');
        }

        // Restaurar TALLA del nombre original si la IA la omitió (ej. TALLA XL, TALLA L, TALLA M, TALLA UNICA)
        if ($origUpper !== '' && preg_match('/\b(TALLA\s+(?:XXXS|XXS|XS|S|M|L|XL|XXL|XXXL|UNICA|U|\d+(?:[\/\-]\d+)?))\b/u', $origUpper, $sizeMatch) === 1) {
            $sizeToken = preg_replace('/\s+/u', ' ', trim($sizeMatch[1])) ?? $sizeMatch[1];
            if (!str_contains($final, $sizeToken)) {
                if (preg_match('/\s+X\s+\d/u', $final) === 1) {
                    $final = preg_replace('/(\s+X\s+\d)/u', ' ' . $sizeToken . '$1', $final, 1) ?? ($final . ' ' . $sizeToken);
                } else {
                    $final = trim($final . ' ' . $sizeToken);
                }
            }
        }

        return $this->stripAccentsUpper($final);
    }

    /**
     * Emparejar principios activos combinados con sus dosis correspondientes:
     * ("AMOXICILINA + ACIDO CLAVULANICO", "875/125MG") -> "AMOXICILINA 875MG + ACIDO CLAVULANICO 125MG".
     */
    private function buildPairedGenericBase(string $cleanBase, string $cleanDosage): ?string
    {
        $ingredients = array_values(array_filter(array_map(
            'trim',
            preg_split('/\s*[+\/]\s*/u', $cleanBase) ?: []
        )));

        if (count($ingredients) < 2) {
            return null;
        }

        $doses = array_values(array_filter(array_map(
            'trim',
            preg_split('/\s*[+\/]\s*/u', $cleanDosage) ?: []
        )));

        if (count($doses) !== count($ingredients)) {
            return null;
        }

        // Si las primeras dosis no tienen unidad y la última sí (ej. 875/125MG), heredar la unidad final
        $lastDose = $doses[count($doses) - 1];
        $sharedUnit = '';
        if (preg_match('/(MG|MCG|UG|ML|CC|UI|MEQ|G|%)$/u', $lastDose, $unitMatch) === 1) {
            $sharedUnit = $unitMatch[1];
        }

        $paired = [];
        foreach ($ingredients as $index => $ingredient) {
            $dose = $doses[$index];
            if ($sharedUnit !== '' && preg_match('/^\d+(?:\.\d+)?$/u', $dose) === 1) {
                $dose .= $sharedUnit;
            }
            $paired[] = trim($ingredient . ' ' . $dose);
        }

        return implode(' + ', $paired);
    }

    /**
     * Reescribir cadenas con formato "MOL1 / MOL2 875/125MG ..." a "MOL1 875MG + MOL2 125MG ...".
     */
    private function pairCombinedIngredientsWithDosages(string $text): string
    {
        $pattern = '/^([A-ZÑ][A-ZÑ\s]*?)\s*[+\/]\s*([A-ZÑ][A-ZÑ\s]*?)\s+(\d+(?:\.\d+)?(?:MG|MCG|UG|ML|CC|UI|MEQ|G|%)?)\s*\/\s*(\d+(?:\.\d+)?(?:MG|MCG|UG|ML|CC|UI|MEQ|G|%))(.*)$/u';
        if (preg_match($pattern, $text, $m) !== 1) {
            return $text;
        }

        $ing1 = trim($m[1]);
        $ing2 = trim($m[2]);
        $dose1 = $m[3];
        $dose2 = $m[4];
        $tail = $m[5];

        if (preg_match('/^\d+(?:\.\d+)?$/u', $dose1) === 1 && preg_match('/(MG|MCG|UG|ML|CC|UI|MEQ|G|%)$/u', $dose2, $unitMatch) === 1) {
            $dose1 .= $unitMatch[1];
        }

        return trim("{$ing1} {$dose1} + {$ing2} {$dose2}{$tail}");
    }

    /**
     * Ejecutar validaciones deterministas post-IA (cero laboratorios, cero tildes,
     * cero principio activo en marca comercial, cero tokens pegados, números intactos, anti-invención).
     *
     * @return array<int, string>
     */
    private function validateProposal(
        string $originalName,
        string $proposedName,
        ?string $currentLabName,
        ?string $extractedLab,
        ?string $labFlag,
        ?string $proposedIngredient = null,
        bool $isGeneric = true
    ): array {
        $flags = [];

        if ($labFlag !== null) {
            $flags[] = $labFlag;
        }

        if ($proposedName === '') {
            $flags[] = 'empty_proposed_name';
            return $flags;
        }

        // Regla 0: Detectar nombres basura, solo numéricos o demasiado cortos (ej. "01")
        $alphaNum = preg_replace('/[^A-ZÑ0-9]/u', '', $proposedName) ?? '';
        if (mb_strlen($alphaNum, 'UTF-8') < 3 || preg_match('/^\d+$/', $alphaNum) === 1) {
            $flags[] = 'invalid_short_name';
        }

        // Regla 0b: Detectar tildes residuales
        if (preg_match('/[ÁÉÍÓÚÜÀÈÌÒÙáéíóúü]/u', $proposedName) === 1) {
            $flags[] = 'contains_accents';
        }

        // Regla 0c: Detectar tokens pegados sin espacio (ej. 500MGTAB, 100MLJBE)
        if (preg_match('/\d+(?:MG|MCG|UG|ML|CC|UI|G)(?:TAB|CAP|COMP|AMP|JBE|SUSP|SOL|CREM|GEL|UNG|GOT|SOB|FCO|OVU)/u', $proposedName) === 1) {
            $flags[] = 'glued_tokens';
        }

        // Regla 0d: Detectar principio activo aún presente dentro de un nombre comercial (no genérico)
        if (!$isGeneric && $proposedIngredient !== null && mb_strlen($proposedIngredient, 'UTF-8') >= 4) {
            $normProp = ' ' . $this->stripAccentsUpper($proposedName) . ' ';
            $normIng = $this->stripAccentsUpper($proposedIngredient);
            if (str_contains($normProp, ' ' . $normIng . ' ') || str_contains($normProp, '(' . $normIng . ')')) {
                $flags[] = 'contains_active_ingredient';
            }
        }

        // Regla 1: Ningún laboratorio debe permanecer dentro de proposed_name
        $labInProposed = $this->laboratoryResolver->findLaboratoryInText($proposedName, $extractedLab);
        if ($labInProposed === null && $currentLabName !== null) {
            $labInProposed = $this->laboratoryResolver->findLaboratoryInText($proposedName, $currentLabName);
        }
        if ($labInProposed !== null) {
            $flags[] = 'contains_laboratory:' . $labInProposed;
        }

        // Regla 2: Integridad numérica (ningún número del producto debe perderse o alterarse; se ignoran fechas/códigos referenciales)
        $cleanOriginalForNumbers = $this->stripNonProductMetadata($this->stripAccentsUpper($originalName));
        $origNumbers = $this->extractNumbers($cleanOriginalForNumbers);
        $propNumbers = $this->extractNumbers($proposedName);

        foreach ($origNumbers as $num) {
            if (!in_array($num, $propNumbers, true)) {
                $flags[] = 'missing_number:' . $num;
            }
        }

        // Regla 3: Anti-invención de cantidad (X N) si el original no tenía esa cantidad
        if (preg_match('/\bX\s*(\d+(?:\.\d+)?)\b/u', $proposedName, $match)) {
            $proposedQty = $this->normalizeNumber($match[1]);
            if (!in_array($proposedQty, $origNumbers, true)) {
                $flags[] = 'invented_quantity:' . $proposedQty;
            }
        }

        return array_values(array_unique($flags));
    }

    /**
     * Extraer todos los valores numéricos normalizados de una cadena.
     *
     * @return array<int, string>
     */
    private function extractNumbers(string $text): array
    {
        if (!preg_match_all('/\d+(?:[.,]\d+)?/u', $text, $matches)) {
            return [];
        }

        $numbers = [];
        foreach ($matches[0] as $raw) {
            $numbers[] = $this->normalizeNumber($raw);
        }

        return array_values(array_unique($numbers));
    }

    /**
     * Normalizar un número textual (coma -> punto, quitar ceros innecesarios).
     */
    private function normalizeNumber(string $raw): string
    {
        $normalized = str_replace(',', '.', trim($raw));
        if (str_contains($normalized, '.')) {
            $normalized = rtrim(rtrim($normalized, '0'), '.');
        }

        if ($normalized === '') {
            return '0';
        }

        $trimmed = ltrim($normalized, '0');
        return $trimmed !== '' ? $trimmed : '0';
    }

    /**
     * Limpiar formato básico del nombre propuesto (siempre mayúsculas sin tildes).
     */
    private function cleanProposedName(string $name): string
    {
        $clean = preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);
        return $this->stripAccentsUpper($clean);
    }

    /**
     * Limpiar principio activo en mayúsculas, sin tildes y con '+' como separador de combinaciones.
     */
    private function cleanActiveIngredient(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $clean = trim($value);
        if ($clean === '') {
            return null;
        }

        $clean = Str::upper(Str::ascii($clean));
        // Unificar separador de combinaciones a " + " (sin alterar concentraciones numéricas)
        $clean = preg_replace('/\s*\/\s*/u', ' + ', $clean) ?? $clean;
        $clean = preg_replace('/\s*\+\s*/u', ' + ', $clean) ?? $clean;
        return preg_replace('/\s+/u', ' ', trim($clean)) ?? trim($clean);
    }

    /**
     * Normalizar valor de confianza devuelto por la IA.
     */
    private function normalizeConfidence(string $confidence): string
    {
        $lower = strtolower(trim($confidence));
        return in_array($lower, ['high', 'medium', 'low'], true) ? $lower : 'low';
    }

    /**
     * Cargar códigos de barras no vacíos desde otra base de datos MySQL en el servidor.
     *
     * @return array<int, string>
     */
    private function loadBarcodesFromDatabase(
        string $dbName,
        string $centralConn,
        ?string $customUser = null,
        ?string $customPass = null
    ): array {
        $connName = 'exclude_src_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $dbName);
        $baseConfig = config("database.connections.{$centralConn}");
        if (!is_array($baseConfig)) {
            return [];
        }

        $customConfig = array_merge($baseConfig, ['database' => $dbName]);
        if ($customUser !== null && trim($customUser) !== '') {
            $customConfig['username'] = trim($customUser);
            $customConfig['password'] = $customPass ?? '';
        }

        config(["database.connections.{$connName}" => $customConfig]);
        DB::purge($connName);

        try {
            if (!Schema::connection($connName)->hasTable('products')) {
                return [];
            }

            return DB::connection($connName)
                ->table('products')
                ->whereNotNull('barcode')
                ->whereRaw("TRIM(barcode) != ''")
                ->distinct()
                ->pluck('barcode')
                ->map(static fn ($bc): string => trim((string) $bc))
                ->filter()
                ->values()
                ->toArray();
        } catch (\Throwable $e) {
            Log::warning("ProductNameStandardizationService: no se pudo leer códigos excluidos desde BD {$dbName}.", [
                'message' => $e->getMessage(),
            ]);
            return [];
        } finally {
            DB::purge($connName);
        }
    }

    /**
     * Cargar códigos de barras desde un archivo CSV o TXT.
     *
     * @return array<int, string>
     */
    private function loadBarcodesFromFile(string $path): array
    {
        $barcodes = [];
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return [];
        }

        $barcodeColumnIndex = 0;
        $firstLine = fgetcsv($handle);
        if (is_array($firstLine)) {
            $normalizedHeaders = array_map(
                static fn ($h): string => strtolower(trim((string) $h)),
                $firstLine
            );
            $foundIdx = array_search('barcode', $normalizedHeaders, true);
            if ($foundIdx !== false) {
                $barcodeColumnIndex = (int) $foundIdx;
            } else {
                $firstVal = trim((string) ($firstLine[0] ?? ''));
                if ($firstVal !== '') {
                    $barcodes[] = $firstVal;
                }
            }
        }

        while (($row = fgetcsv($handle)) !== false) {
            $value = trim((string) ($row[$barcodeColumnIndex] ?? ''));
            if ($value !== '') {
                $barcodes[] = $value;
            }
        }

        fclose($handle);

        return array_values(array_unique($barcodes));
    }

    /**
     * Procesar un lote de productos usando únicamente reglas deterministas (sin IA).
     *
     * @param Collection<int, object> $products
     * @return array<int, array<string, mixed>>
     */
    public function processDeterministicBatch(
        Collection $products,
        string $batchId,
        ?string $connection = null
    ): array {
        if ($products->isEmpty()) {
            return [];
        }

        $conn = $connection ?? $this->getMasterConnection();
        if (!$this->laboratoryResolver->isLoaded()) {
            $this->laboratoryResolver->loadFromConnection($conn);
        }

        $results = [];
        $now = now();

        foreach ($products as $product) {
            $originalName = trim((string) $product->name);
            $currentLab = $product->laboratory_name ? (string) $product->laboratory_name : null;
            $detectedLab = $this->laboratoryResolver->findLaboratoryInText($originalName, $currentLab);
            $proposedIngredient = $this->normalizeActiveIngredient(
                $product->active_ingredient ? (string) $product->active_ingredient : null
            );

            // Determinar heurísticamente si es producto de marca con principio activo incrustado (ej. "ATAMEL (ACETAMINOFEN) 500MG")
            $isGeneric = true;
            $ingredientToStrip = null;
            if ($proposedIngredient !== null && mb_strlen($proposedIngredient, 'UTF-8') >= 4) {
                $upperOrig = $this->stripAccentsUpper($originalName);
                $startsWithIngredient = str_starts_with($upperOrig, $proposedIngredient);
                if (!$startsWithIngredient && str_contains($upperOrig, $proposedIngredient)) {
                    $isGeneric = false;
                    $ingredientToStrip = $proposedIngredient;
                }
            }

            $proposedName = $this->normalizeDeterministic($originalName, $detectedLab ?? $currentLab, $ingredientToStrip);

            $labResolution = $this->laboratoryResolver->resolveAction(
                $product->laboratory_id !== null ? (int) $product->laboratory_id : null,
                $detectedLab,
                $originalName
            );

            $flags = $this->validateProposal(
                $originalName,
                $proposedName,
                $currentLab,
                $detectedLab,
                $labResolution['flag'],
                $proposedIngredient,
                $isGeneric
            );

            $status = empty($flags)
                ? StandardizationStatusEnum::Approved->value
                : StandardizationStatusEnum::NeedsReview->value;

            $results[] = [
                'product_id' => (int) $product->id,
                'barcode' => $product->barcode ? trim((string) $product->barcode) : null,
                'original_name' => $originalName,
                'proposed_name' => $proposedName !== '' ? $proposedName : null,
                'original_active_ingredient' => $product->active_ingredient ? trim((string) $product->active_ingredient) : null,
                'proposed_active_ingredient' => $proposedIngredient,
                'original_laboratory_id' => $product->laboratory_id !== null ? (int) $product->laboratory_id : null,
                'extracted_laboratory' => ($detectedLab !== null && $detectedLab !== '') ? Str::upper($detectedLab) : null,
                'resolved_laboratory_id' => $labResolution['resolved_laboratory_id'],
                'proposed_laboratory_name' => $labResolution['proposed_laboratory_name'],
                'lab_action' => $labResolution['action']->value,
                'confidence' => empty($flags) ? 'medium' : 'low',
                'validation_flags' => json_encode($flags, JSON_UNESCAPED_UNICODE),
                'status' => $status,
                'batch_id' => $batchId,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $results;
    }

    /**
     * Crea solicitudes pendientes en master_product_change_requests a partir de resultados de staging,
     * evitando duplicar solicitudes ya pendientes para el mismo producto.
     *
     * @param array<int, array<string, mixed>> $stagingRows
     */
    public function enqueueChangeRequestsFromStaging(
        array $stagingRows,
        string $sourceLabel = 'Normalizador Automático',
        ?string $connection = null
    ): int {
        if (empty($stagingRows)) {
            return 0;
        }

        $conn = $connection ?? $this->getMasterConnection();
        if (!Schema::connection($conn)->hasTable('master_product_change_requests')) {
            return 0;
        }

        $productIds = array_values(array_unique(array_map(
            static fn (array $r): int => (int) ($r['product_id'] ?? 0),
            $stagingRows
        )));
        $productIds = array_filter($productIds, static fn (int $id): bool => $id > 0);
        if (empty($productIds)) {
            return 0;
        }

        $existingPending = DB::connection($conn)
            ->table('master_product_change_requests')
            ->whereIn('master_product_id', $productIds)
            ->where('status', 'pending')
            ->whereNull('deleted_at')
            ->pluck('master_product_id')
            ->map(static fn ($id): int => (int) $id)
            ->flip()
            ->toArray();

        $toInsert = [];
        $now = now();
        $groupResolver = app(GroupResolverService::class);
        $groupResolver->loadFromConnection($conn);

        $existingProducts = DB::connection($conn)
            ->table('products')
            ->whereIn('id', $productIds)
            ->pluck('group_id', 'id')
            ->toArray();

        foreach ($stagingRows as $row) {
            $productId = (int) ($row['product_id'] ?? 0);
            if ($productId <= 0 || isset($existingPending[$productId])) {
                continue;
            }

            $previous = [];
            $proposed = [];

            $origName = trim((string) ($row['original_name'] ?? ''));
            $propName = trim((string) ($row['proposed_name'] ?? ''));
            if ($propName !== '' && $propName !== $origName) {
                $previous['name'] = $origName;
                $proposed['name'] = $propName;
            }

            $origIngredient = $row['original_active_ingredient'] !== null ? trim((string) $row['original_active_ingredient']) : null;
            $propIngredient = $row['proposed_active_ingredient'] !== null ? trim((string) $row['proposed_active_ingredient']) : null;
            $origIngredientNorm = $this->normalizeActiveIngredient($origIngredient);
            if ($propIngredient !== null && $propIngredient !== '' && $propIngredient !== $origIngredientNorm) {
                $previous['active_ingredient'] = $origIngredient;
                $proposed['active_ingredient'] = $propIngredient;
            }

            $origLabId = $row['original_laboratory_id'] !== null ? (int) $row['original_laboratory_id'] : null;
            $resolvedLabId = $row['resolved_laboratory_id'] !== null ? (int) $row['resolved_laboratory_id'] : null;
            if ($resolvedLabId !== null && $resolvedLabId !== $origLabId) {
                $previous['laboratory_id'] = $origLabId;
                $proposed['laboratory_id'] = $resolvedLabId;
            }

            // Enlazar automáticamente al grupo de equivalencia si el producto aún no tiene group_id
            $currentGroupId = isset($existingProducts[$productId]) && $existingProducts[$productId] !== null
                ? (int) $existingProducts[$productId]
                : null;
            $effectiveIngredient = ($propIngredient !== null && $propIngredient !== '') ? $propIngredient : $origIngredientNorm;
            if ($currentGroupId === null && $effectiveIngredient !== null && $effectiveIngredient !== '') {
                $groupMatch = $groupResolver->resolveGroup(
                    $effectiveIngredient,
                    $propName !== '' ? $propName : $origName,
                    $conn,
                    $productId
                );
                if ($groupMatch['group_id'] !== null) {
                    $previous['group_id'] = null;
                    $proposed['group_id'] = $groupMatch['group_id'];
                }
            }

            if (empty($proposed)) {
                continue;
            }

            $flags = json_decode((string) ($row['validation_flags'] ?? '[]'), true);
            $confidence = (string) ($row['confidence'] ?? 'low');
            $reasonParts = ["Confianza: {$confidence}"];
            if (is_array($flags) && !empty($flags)) {
                $reasonParts[] = 'Alertas: ' . implode(', ', $flags);
            }

            $toInsert[] = [
                'tenant_id' => self::NORMALIZER_TENANT_ID,
                'master_product_id' => $productId,
                'tenant_product_id' => null,
                'barcode' => $row['barcode'] ?? null,
                'previous_values' => json_encode($previous, JSON_UNESCAPED_UNICODE),
                'proposed_changes' => json_encode($proposed, JSON_UNESCAPED_UNICODE),
                'reason' => implode(' | ', $reasonParts),
                'status' => 'pending',
                'requested_by_user_id' => null,
                'requested_by_name' => $sourceLabel,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $existingPending[$productId] = true;
        }

        if (empty($toInsert)) {
            return 0;
        }

        foreach (array_chunk($toInsert, 200) as $chunk) {
            DB::connection($conn)->table('master_product_change_requests')->insert($chunk);
        }

        return count($toInsert);
    }

    /**
     * Retorna el estado agregado del ciclo de normalización de nombres en tovaerp_master.
     *
     * @return array<string, mixed>
     */
    public function getNormalizationStatus(?string $connection = null): array
    {
        $conn = $connection ?? $this->getMasterConnection();
        $this->ensureStagingTableExists($conn);

        $hasLockColumn = Schema::connection($conn)->hasColumn('products', 'is_name_locked');
        $lockedExpr = $hasLockColumn ? 'p.is_name_locked = 1' : '0 = 1';
        $notLockedExpr = $hasLockColumn ? 'p.is_name_locked = 0' : '1 = 1';

        $productStats = DB::connection($conn)
            ->table('products as p')
            ->leftJoin('product_name_standardizations as s', 's.product_id', '=', 'p.id')
            ->whereNull('p.deleted_at')
            ->selectRaw("
                COUNT(*) as total_products,
                SUM(CASE WHEN {$lockedExpr} THEN 1 ELSE 0 END) as locked_count,
                SUM(CASE WHEN {$notLockedExpr} AND s.id IS NULL AND p.name IS NOT NULL AND TRIM(p.name) != '' AND p.name != '.' THEN 1 ELSE 0 END) as pending_to_analyze,
                SUM(CASE WHEN s.id IS NOT NULL THEN 1 ELSE 0 END) as analyzed_count
            ")
            ->first();

        $totalProducts = (int) ($productStats->total_products ?? 0);
        $lockedCount = (int) ($productStats->locked_count ?? 0);
        $pendingToAnalyze = (int) ($productStats->pending_to_analyze ?? 0);
        $analyzedCount = (int) ($productStats->analyzed_count ?? 0);

        $crStats = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
        if (Schema::connection($conn)->hasTable('master_product_change_requests')) {
            $crRows = DB::connection($conn)
                ->table('master_product_change_requests')
                ->where('tenant_id', self::NORMALIZER_TENANT_ID)
                ->whereNull('deleted_at')
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status');

            $crStats['pending'] = (int) ($crRows['pending'] ?? 0);
            $crStats['approved'] = (int) ($crRows['approved'] ?? 0);
            $crStats['rejected'] = (int) ($crRows['rejected'] ?? 0);
        }

        $eligibleTotal = $analyzedCount + $pendingToAnalyze;
        $progressPercent = $eligibleTotal > 0
            ? round(($analyzedCount / $eligibleTotal) * 100, 1)
            : 100.0;

        $state = \Illuminate\Support\Facades\Cache::get(self::NAME_SYNC_STATE_CACHE_KEY, []);
        $cachedStatus = (string) ($state['status'] ?? 'idle');
        $isStale = $this->isRunStateStale($state);
        $cycleCompleted = $pendingToAnalyze === 0;

        $runtimeStatus = match (true) {
            $isStale => 'failed',
            $cachedStatus === 'running' || $cachedStatus === 'queued' => $cachedStatus,
            $cachedStatus === 'failed' => 'failed',
            $cycleCompleted => 'cycle_completed',
            default => 'idle',
        };

        $lastError = $state['last_error'] ?? null;
        if ($isStale && empty($lastError)) {
            $lastError = 'El lote anterior superó el tiempo máximo de ejecución y quedó interrumpido. Puedes reanudar o destrabar.';
        }

        return [
            'runtime_status' => $runtimeStatus,
            'is_stale' => $isStale,
            'continuous' => (bool) ($state['continuous'] ?? false),
            'stop_requested' => $this->isStopRequested(),
            'queue_connection' => (string) config('queue.default', 'sync'),
            'cycle_completed' => $cycleCompleted,
            'total_products' => $totalProducts,
            'locked_count' => $lockedCount,
            'analyzed_count' => $analyzedCount,
            'pending_to_analyze' => $pendingToAnalyze,
            'progress_percent' => $progressPercent,
            'change_requests' => $crStats,
            'started_at' => $state['started_at'] ?? null,
            'finished_at' => $state['finished_at'] ?? null,
            'last_run_stats' => $state['last_run_stats'] ?? null,
            'last_error' => $lastError,
        ];
    }

    /**
     * Determina si un estado en ejecución/encolado quedó colgado más allá de STALE_LOCK_MINUTES.
     *
     * @param array<string, mixed> $state
     */
    public function isRunStateStale(array $state): bool
    {
        $status = (string) ($state['status'] ?? 'idle');
        if (!in_array($status, ['running', 'queued'], true)) {
            return false;
        }

        $heartbeat = $state['heartbeat_at'] ?? $state['started_at'] ?? null;
        if (!is_string($heartbeat) || trim($heartbeat) === '') {
            return true;
        }

        try {
            return \Illuminate\Support\Carbon::parse($heartbeat)
                ->addMinutes(self::STALE_LOCK_MINUTES)
                ->isPast();
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Solicita detener la ejecución continua y libera un estado bloqueado/colgado si aplica.
     */
    public function stopOrResetRunState(): void
    {
        \Illuminate\Support\Facades\Cache::put(self::NAME_SYNC_STOP_CACHE_KEY, true, now()->addHours(2));

        $state = \Illuminate\Support\Facades\Cache::get(self::NAME_SYNC_STATE_CACHE_KEY, []);
        $state['status'] = 'idle';
        $state['continuous'] = false;
        $state['finished_at'] = now()->toIso8601String();
        $state['last_error'] = null;

        \Illuminate\Support\Facades\Cache::put(self::NAME_SYNC_STATE_CACHE_KEY, $state, now()->addDays(7));
    }

    /**
     * Limpia la bandera de detención al iniciar un nuevo lote.
     */
    public function clearStopRequest(): void
    {
        \Illuminate\Support\Facades\Cache::forget(self::NAME_SYNC_STOP_CACHE_KEY);
    }

    /**
     * Regenera las propuestas de solicitudes pendientes (seleccionadas o todas las del normalizador)
     * aplicando las reglas vigentes (sin tildes, tallas intactas, sin X 1 inventado, PA e intento de grupo).
     *
     * @param array<int, int> $requestIds
     * @return array{processed: int, updated: int, failed: int, errors: array<int, string>}
     */
    public function regeneratePendingChangeRequests(
        array $requestIds = [],
        bool $useAi = true,
        ?string $connection = null
    ): array {
        $conn = $connection ?? $this->getMasterConnection();
        if (!Schema::connection($conn)->hasTable('master_product_change_requests')) {
            return ['processed' => 0, 'updated' => 0, 'failed' => 0, 'errors' => []];
        }

        $crQuery = DB::connection($conn)
            ->table('master_product_change_requests')
            ->where('status', 'pending')
            ->whereNull('deleted_at')
            ->orderByDesc('id');

        if (!empty($requestIds)) {
            $crQuery->whereIn('id', array_map('intval', $requestIds));
        } else {
            $crQuery->where('tenant_id', self::NORMALIZER_TENANT_ID);
        }

        $changeRequests = $crQuery->limit(100)->get(['id', 'master_product_id']);
        if ($changeRequests->isEmpty()) {
            return ['processed' => 0, 'updated' => 0, 'failed' => 0, 'errors' => []];
        }

        $productIds = $changeRequests->pluck('master_product_id')
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->toArray();

        $hasLabs = Schema::connection($conn)->hasTable('laboratories');
        $productsQuery = DB::connection($conn)
            ->table('products as p')
            ->whereIn('p.id', $productIds);

        if ($hasLabs) {
            $productsQuery->leftJoin('laboratories as l', 'l.id', '=', 'p.laboratory_id')
                ->select([
                    'p.id',
                    'p.barcode',
                    'p.name',
                    'p.active_ingredient',
                    'p.laboratory_id',
                    'l.name as laboratory_name',
                    'p.group_id',
                    'p.presentation',
                    'p.unit_of_measure',
                    'p.description',
                ]);
        } else {
            $productsQuery->select([
                'p.id',
                'p.barcode',
                'p.name',
                'p.active_ingredient',
                'p.laboratory_id',
                DB::raw('NULL as laboratory_name'),
                'p.group_id',
                'p.presentation',
                'p.unit_of_measure',
                'p.description',
            ]);
        }

        $products = $productsQuery->get();
        if ($products->isEmpty()) {
            return ['processed' => 0, 'updated' => 0, 'failed' => 0, 'errors' => ['No se encontraron productos maestros vinculados.']];
        }

        $aiConfigured = $useAi && app(\App\Services\Ai\GeminiClientService::class)->isConfigured($conn);
        $batchId = 'regen_' . now()->format('Ymd_His') . '_' . Str::lower(Str::random(5));

        $stagingByProductId = [];
        $errors = [];

        foreach ($products->chunk(20) as $chunk) {
            $results = $aiConfigured
                ? $this->processBatch($chunk->values(), null, $batchId, $conn)
                : $this->processDeterministicBatch($chunk->values(), $batchId, $conn);

            if (empty($results)) {
                $errors[] = $aiConfigured
                    ? ($this->getLastAiError() ?: 'Gemini no devolvió resultados para un lote de regeneración.')
                    : 'El lote determinista no devolvió resultados.';
                continue;
            }

            $this->saveStagingResults($results, $conn);
            foreach ($results as $row) {
                $stagingByProductId[(int) $row['product_id']] = $row;
            }
        }

        $groupResolver = app(GroupResolverService::class);
        $groupResolver->loadFromConnection($conn);
        $productsById = $products->keyBy('id');

        $processed = 0;
        $updated = 0;
        $failed = 0;
        $now = now();

        foreach ($changeRequests as $cr) {
            $processed++;
            $pid = (int) ($cr->master_product_id ?? 0);
            $row = $stagingByProductId[$pid] ?? null;
            if ($row === null) {
                $failed++;
                continue;
            }

            $previous = [];
            $proposed = [];

            $origName = trim((string) ($row['original_name'] ?? ''));
            $propName = trim((string) ($row['proposed_name'] ?? ''));
            if ($propName !== '' && $propName !== $origName) {
                $previous['name'] = $origName;
                $proposed['name'] = $propName;
            }

            $origIng = $row['original_active_ingredient'] !== null ? trim((string) $row['original_active_ingredient']) : null;
            $propIng = $row['proposed_active_ingredient'] !== null ? trim((string) $row['proposed_active_ingredient']) : null;
            $origIngNorm = $this->normalizeActiveIngredient($origIng);
            if ($propIng !== null && $propIng !== '' && $propIng !== $origIngNorm) {
                $previous['active_ingredient'] = $origIng;
                $proposed['active_ingredient'] = $propIng;
            }

            $origLabId = $row['original_laboratory_id'] !== null ? (int) $row['original_laboratory_id'] : null;
            $resolvedLabId = $row['resolved_laboratory_id'] !== null ? (int) $row['resolved_laboratory_id'] : null;
            if ($resolvedLabId !== null && $resolvedLabId !== $origLabId) {
                $previous['laboratory_id'] = $origLabId;
                $proposed['laboratory_id'] = $resolvedLabId;
            }

            $prodObj = $productsById->get($pid);
            $currentGroupId = ($prodObj && $prodObj->group_id !== null) ? (int) $prodObj->group_id : null;
            $effectiveIng = ($propIng !== null && $propIng !== '') ? $propIng : $origIngNorm;
            if ($currentGroupId === null && $effectiveIng !== null && $effectiveIng !== '') {
                $groupMatch = $groupResolver->resolveGroup(
                    $effectiveIng,
                    $propName !== '' ? $propName : $origName,
                    $conn,
                    $pid
                );
                if ($groupMatch['group_id'] !== null) {
                    $previous['group_id'] = null;
                    $proposed['group_id'] = $groupMatch['group_id'];
                }
            }

            if (empty($proposed)) {
                $previous['name'] = $origName;
                $proposed['name'] = $propName !== '' ? $propName : $origName;
            }

            $flags = json_decode((string) ($row['validation_flags'] ?? '[]'), true);
            $confidence = (string) ($row['confidence'] ?? 'low');
            $reasonParts = ["Confianza: {$confidence}"];
            if (is_array($flags) && !empty($flags)) {
                $reasonParts[] = 'Alertas: ' . implode(', ', $flags);
            }

            DB::connection($conn)
                ->table('master_product_change_requests')
                ->where('id', (int) $cr->id)
                ->update([
                    'previous_values' => json_encode($previous, JSON_UNESCAPED_UNICODE),
                    'proposed_changes' => json_encode($proposed, JSON_UNESCAPED_UNICODE),
                    'reason' => implode(' | ', $reasonParts),
                    'requested_by_name' => $aiConfigured ? 'Regenerado (IA)' : 'Regenerado (Reglas)',
                    'updated_at' => $now,
                ]);

            $updated++;
        }

        return [
            'processed' => $processed,
            'updated' => $updated,
            'failed' => $failed,
            'errors' => $errors,
        ];
    }

    /**
     * Indica si el usuario solicitó detener la corrida continua.
     */
    public function isStopRequested(): bool
    {
        return (bool) \Illuminate\Support\Facades\Cache::get(self::NAME_SYNC_STOP_CACHE_KEY, false);
    }
}
