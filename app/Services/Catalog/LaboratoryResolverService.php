<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\StandardizationLabActionEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class LaboratoryResolverService
{
    /**
     * Nombres genéricos que equivalen a no tener laboratorio real asignado.
     *
     * @var array<int, string>
     */
    private const GENERIC_LAB_NAMES = [
        'GENERALES',
        'GENERAL',
        'GENERICO',
        'GENERICOS',
        'SIN LABORATORIO',
        'NO APLICA',
        'N/A',
        'NA',
        'VARIOS',
        'OTROS',
        'OTRO',
        'DESCONOCIDO',
    ];

    /**
     * Tokens cortos o comunes que no deben usarse para detección automática en nombres de producto.
     *
     * @var array<int, string>
     */
    private const STOP_TOKENS = [
        'LAB',
        'LABS',
        'LABORATORIO',
        'LABORATORIOS',
        'PHARMA',
        'FARMACEUTICA',
        'FARMACEUTICOS',
        'MEDICA',
        'MEDICAL',
        'SALUD',
        'VITA',
        'BIO',
        'PRO',
        'PLUS',
        'MAX',
        'SOL',
        'GEL',
        'TAB',
        'CAP',
        'AMP',
        'CREM',
        'SUSP',
        'JBE',
        'GOT',
        'FCO',
        'UNI',
        'CAJA',
        'GENERAL',
        'GENERALES',
        'VARIOS',
        'OTROS',
    ];

    /**
     * Alias conocidos de abreviaturas hacia el nombre normalizado oficial.
     *
     * @var array<string, string>
     */
    private const KNOWN_ALIASES = [
        'LS' => 'LA SANTE',
        'L S' => 'LA SANTE',
        'LASANTE' => 'LA SANTE',
        'GENV' => 'GENVEN',
        'GV' => 'GENVEN',
        'OFTAL' => 'OFTALMI',
        'MEYER' => 'MEYER',
        'VALMOR' => 'VALMORCA',
        'LETIF' => 'LETI',
        'CALOX INT' => 'CALOX',
        'FARMA' => 'FARMA',
        'BIOFARMA' => 'BIOFARMA',
        'MK' => 'MK',
        'TECNOQUIMICAS' => 'TECNOQUIMICAS',
        'TQ' => 'TECNOQUIMICAS',
    ];

    /**
     * Índice normalizado de laboratorios: normalized_key => ['id' => int, 'name' => string].
     *
     * @var array<string, array{id: int, name: string}>
     */
    private array $normalizedIndex = [];

    /**
     * Mapa rápido por ID: id => ['id' => int, 'name' => string, 'normalized' => string, 'is_generic' => bool].
     *
     * @var array<int, array{id: int, name: string, normalized: string, is_generic: bool}>
     */
    private array $byId = [];

    /**
     * Claves normalizadas ordenadas por longitud descendente para detectar primero nombres compuestos.
     *
     * @var array<int, string>
     */
    private array $searchableKeys = [];

    private bool $loaded = false;

    /**
     * Cargar el índice de laboratorios desde la conexión indicada.
     */
    public function loadFromConnection(string $connection): void
    {
        $this->normalizedIndex = [];
        $this->byId = [];
        $this->searchableKeys = [];

        if (!Schema::connection($connection)->hasTable('laboratories')) {
            $this->loaded = true;
            return;
        }

        $rows = DB::connection($connection)
            ->table('laboratories')
            ->select(['id', 'name'])
            ->whereNotNull('name')
            ->whereRaw("TRIM(name) != ''")
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $id = (int) $row->id;
            $rawName = trim((string) $row->name);
            $normalized = $this->normalize($rawName);
            $isGeneric = $this->isGenericName($rawName);

            $this->byId[$id] = [
                'id' => $id,
                'name' => $rawName,
                'normalized' => $normalized,
                'is_generic' => $isGeneric,
            ];

            if ($normalized !== '' && !$isGeneric && !isset($this->normalizedIndex[$normalized])) {
                $this->normalizedIndex[$normalized] = [
                    'id' => $id,
                    'name' => $rawName,
                ];
            }
        }

        $keys = array_filter(
            array_keys($this->normalizedIndex),
            fn (string $key): bool => $this->isSafeSearchKey($key)
        );

        usort($keys, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $this->searchableKeys = array_values($keys);
        $this->loaded = true;
    }

    /**
     * Normalizar un nombre de laboratorio para comparaciones y deduplicación.
     */
    public function normalize(string $name): string
    {
        $clean = Str::upper(Str::ascii(trim($name)));
        // Eliminar sufijos societarios y prefijos comunes de laboratorio
        $clean = preg_replace('/\b(LABORATORIOS|LABORATORIO|LABS|LAB|C\.?A\.?|S\.?A\.?|S\.?R\.?L\.?|LTDA\.?|INC\.?|CORP\.?|LLC|CIA\.?|CO\.?)\b/u', ' ', $clean) ?? $clean;
        // Reemplazar signos de puntuación por espacios
        $clean = preg_replace('/[^A-Z0-9\s]/u', ' ', $clean) ?? $clean;
        $clean = preg_replace('/\s+/u', ' ', trim($clean)) ?? trim($clean);

        return $clean;
    }

    /**
     * Determinar si el nombre representa un laboratorio genérico o vacío.
     */
    public function isGenericName(?string $name): bool
    {
        if ($name === null || trim($name) === '') {
            return true;
        }

        $upper = Str::upper(Str::ascii(trim($name)));
        $upper = preg_replace('/\s+/u', ' ', $upper) ?? $upper;

        return in_array($upper, self::GENERIC_LAB_NAMES, true);
    }

    /**
     * Obtener metadatos de un laboratorio por ID.
     *
     * @return array{id: int, name: string, normalized: string, is_generic: bool}|null
     */
    public function getById(?int $id): ?array
    {
        if ($id === null) {
            return null;
        }

        return $this->byId[$id] ?? null;
    }

    /**
     * Buscar un laboratorio existente por nombre o alias normalizado.
     *
     * @return array{id: int, name: string}|null
     */
    public function findExisting(string $name): ?array
    {
        $normalized = $this->normalize($name);
        if ($normalized === '' || $this->isGenericName($name)) {
            return null;
        }

        if (isset($this->normalizedIndex[$normalized])) {
            return $this->normalizedIndex[$normalized];
        }

        if (isset(self::KNOWN_ALIASES[$normalized])) {
            $aliasTarget = self::KNOWN_ALIASES[$normalized];
            if (isset($this->normalizedIndex[$aliasTarget])) {
                return $this->normalizedIndex[$aliasTarget];
            }
        }

        return null;
    }

    /**
     * Detectar si un texto contiene el nombre de un laboratorio conocido o uno adicional indicado.
     */
    public function findLaboratoryInText(string $text, ?string $extraLabName = null): ?string
    {
        $normalizedText = ' ' . $this->normalizeRawText($text) . ' ';

        if ($extraLabName !== null && trim($extraLabName) !== '' && !$this->isGenericName($extraLabName)) {
            $extraNorm = $this->normalize($extraLabName);
            if ($this->isSafeSearchKey($extraNorm) && str_contains($normalizedText, ' ' . $extraNorm . ' ')) {
                return trim($extraLabName);
            }
        }

        foreach ($this->searchableKeys as $key) {
            if (str_contains($normalizedText, ' ' . $key . ' ')) {
                return $this->normalizedIndex[$key]['name'];
            }
        }

        return null;
    }

    /**
     * Resolver la acción de laboratorio para un producto dado el laboratorio actual y el extraído por IA.
     *
     * @return array{
     *     action: StandardizationLabActionEnum,
     *     resolved_laboratory_id: int|null,
     *     proposed_laboratory_name: string|null,
     *     flag: string|null
     * }
     */
    public function resolveAction(
        ?int $currentLabId,
        ?string $extractedLabName,
        string $originalProductName
    ): array {
        $currentLab = $this->getById($currentLabId);
        $hasRealCurrentLab = $currentLab !== null && !$currentLab['is_generic'];

        $cleanExtracted = $extractedLabName !== null ? trim($extractedLabName) : '';
        if ($cleanExtracted === '' || $this->isGenericName($cleanExtracted)) {
            return [
                'action' => $hasRealCurrentLab ? StandardizationLabActionEnum::Keep : StandardizationLabActionEnum::None,
                'resolved_laboratory_id' => $hasRealCurrentLab ? $currentLab['id'] : null,
                'proposed_laboratory_name' => $hasRealCurrentLab ? $currentLab['name'] : null,
                'flag' => null,
            ];
        }

        $matchedExisting = $this->findExisting($cleanExtracted);
        $extractedNormalized = $this->normalize($cleanExtracted);

        // Si el producto ya tiene laboratorio real asignado
        if ($hasRealCurrentLab) {
            $sameAsCurrent = ($matchedExisting !== null && $matchedExisting['id'] === $currentLab['id'])
                || $currentLab['normalized'] === $extractedNormalized;

            if ($sameAsCurrent) {
                return [
                    'action' => StandardizationLabActionEnum::Keep,
                    'resolved_laboratory_id' => $currentLab['id'],
                    'proposed_laboratory_name' => $currentLab['name'],
                    'flag' => null,
                ];
            }

            return [
                'action' => StandardizationLabActionEnum::ConflictReview,
                'resolved_laboratory_id' => $matchedExisting['id'] ?? null,
                'proposed_laboratory_name' => $matchedExisting['name'] ?? $this->formatCanonicalLabName($cleanExtracted),
                'flag' => 'lab_conflict',
            ];
        }

        // Si no tiene laboratorio o está en GENERALES, pero sí existe en master
        if ($matchedExisting !== null) {
            return [
                'action' => StandardizationLabActionEnum::AssignExisting,
                'resolved_laboratory_id' => $matchedExisting['id'],
                'proposed_laboratory_name' => $matchedExisting['name'],
                'flag' => null,
            ];
        }

        // Si no existe, proponer creación nueva (protegiendo contra confundir marca del producto con laboratorio)
        $canonicalNewName = $this->formatCanonicalLabName($cleanExtracted);
        $normalizedProduct = $this->normalizeRawText($originalProductName);

        if ($extractedNormalized === '' || mb_strlen($extractedNormalized) < 2 || $extractedNormalized === $normalizedProduct) {
            return [
                'action' => StandardizationLabActionEnum::None,
                'resolved_laboratory_id' => null,
                'proposed_laboratory_name' => null,
                'flag' => 'invalid_extracted_lab',
            ];
        }

        return [
            'action' => StandardizationLabActionEnum::CreateNew,
            'resolved_laboratory_id' => null,
            'proposed_laboratory_name' => $canonicalNewName,
            'flag' => null,
        ];
    }

    /**
     * Formatear un nombre de laboratorio nuevo para guardarlo limpio en la tabla laboratories.
     */
    public function formatCanonicalLabName(string $name): string
    {
        $clean = $this->normalize($name);
        if ($clean === '') {
            return Str::upper(trim($name));
        }

        return $clean;
    }

    /**
     * Verificar si el índice ya fue cargado.
     */
    public function isLoaded(): bool
    {
        return $this->loaded;
    }

    /**
     * Normalizar texto de producto preservando palabras para buscar tokens completos.
     */
    private function normalizeRawText(string $text): string
    {
        $clean = Str::upper(Str::ascii(trim($text)));
        $clean = preg_replace('/[^A-Z0-9\s]/u', ' ', $clean) ?? $clean;
        return preg_replace('/\s+/u', ' ', trim($clean)) ?? trim($clean);
    }

    /**
     * Validar si una clave normalizada es segura para buscar dentro de nombres de producto.
     */
    private function isSafeSearchKey(string $key): bool
    {
        if (mb_strlen($key) < 4) {
            // Solo permitir siglas de 2-3 caracteres si están en alias explícitos
            return isset(self::KNOWN_ALIASES[$key]) && $key === 'MK';
        }

        if (in_array($key, self::STOP_TOKENS, true)) {
            return false;
        }

        return true;
    }
}
