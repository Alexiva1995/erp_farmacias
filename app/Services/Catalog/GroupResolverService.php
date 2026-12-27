<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class GroupResolverService
{
    /**
     * Índice normalizado de grupos: normalized_name => ['id' => int, 'name' => string].
     *
     * @var array<string, array{id: int, name: string}>
     */
    private array $normalizedIndex = [];

    private bool $loaded = false;

    /**
     * Carga el catálogo groups_products desde la conexión indicada.
     */
    public function loadFromConnection(string $connection): void
    {
        $this->normalizedIndex = [];

        if (!Schema::connection($connection)->hasTable('groups_products')) {
            $this->loaded = true;
            return;
        }

        $rows = DB::connection($connection)
            ->table('groups_products')
            ->select(['id', 'name'])
            ->whereNotNull('name')
            ->whereRaw("TRIM(name) != ''")
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $key = $this->normalize((string) $row->name);
            if ($key !== '' && !isset($this->normalizedIndex[$key])) {
                $this->normalizedIndex[$key] = [
                    'id' => (int) $row->id,
                    'name' => trim((string) $row->name),
                ];
            }
        }

        $this->loaded = true;
    }

    public function isLoaded(): bool
    {
        return $this->loaded;
    }

    /**
     * Normaliza un nombre de grupo a mayúsculas sin tildes preservando Ñ y números.
     */
    public function normalize(string $name): string
    {
        $clean = str_replace(['¥', '¤'], 'Ñ', trim($name));
        $clean = mb_strtoupper($clean, 'UTF-8');
        $clean = strtr($clean, [
            'Á' => 'A', 'À' => 'A', 'Ä' => 'A', 'Â' => 'A', 'Ã' => 'A',
            'É' => 'E', 'È' => 'E', 'Ë' => 'E', 'Ê' => 'E',
            'Í' => 'I', 'Ì' => 'I', 'Ï' => 'I', 'Î' => 'I',
            'Ó' => 'O', 'Ò' => 'O', 'Ö' => 'O', 'Ô' => 'O', 'Õ' => 'O',
            'Ú' => 'U', 'Ù' => 'U', 'Ü' => 'U', 'Û' => 'U',
        ]);
        $clean = preg_replace('/[^A-ZÑ0-9\/%\.\s]/u', ' ', $clean) ?? $clean;
        $clean = preg_replace('/(\d+(?:\.\d+)?)\s*(MG|MCG|UG|ML|CC|UI|MEQ|GR|G|%)\b/u', '$1$2', $clean) ?? $clean;
        $clean = preg_replace('/\s+/u', ' ', trim($clean)) ?? trim($clean);

        return $clean;
    }

    /**
     * Construye el nombre sugerido de grupo de equivalencia: [PRINCIPIO ACTIVO] [DOSIS] [FORMA].
     */
    public function buildSuggestedGroupName(
        ?string $activeIngredient,
        ?string $productName = null
    ): ?string {
        if ($activeIngredient === null || trim($activeIngredient) === '') {
            return null;
        }

        $base = $this->normalize($activeIngredient);
        if (mb_strlen($base, 'UTF-8') < 4) {
            return null;
        }

        $dosage = null;
        $form = null;

        if ($productName !== null && trim($productName) !== '') {
            $upperName = $this->normalize($productName);
            if (preg_match('/\b(\d+(?:\.\d+)?(?:\/\d+(?:\.\d+)?)?\s*(?:MG|MCG|UG|ML|CC|UI|MEQ|G|%)(?:\/\d*(?:ML|CC|G|L))?)\b/u', $upperName, $m) === 1) {
                $dosage = preg_replace('/\s+/u', '', $m[1]) ?? $m[1];
            }
            if (preg_match('/\b(TAB|COMP|CAP|AMP|JBE|SUSP|SOL|CREM|GEL|UNG|GOT|SUP|SOB|OVU|INJ|SPRAY|LOC|POLV|POM|EMUL|ELIX|GRAG)\b/u', $upperName, $m) === 1) {
                $form = $m[1];
            }
        }

        $parts = array_filter([$base, $dosage, $form]);
        return Str::limit(implode(' ', $parts), 255, '');
    }

    /**
     * Busca el mejor grupo existente en groups_products por:
     * 1) Equivalencia exacta [PRINCIPIO ACTIVO] [DOSIS] [FORMA]
     * 2) Fallback [PRINCIPIO ACTIVO] solo
     * 3) Grupo predominante entre productos hermanos del Master con el mismo principio activo
     *
     * @return array{group_id: int|null, group_name: string|null, suggested_name: string|null, match_type: string}
     */
    public function resolveGroup(
        ?string $activeIngredient,
        ?string $productName,
        string $connection,
        ?int $excludeProductId = null
    ): array {
        if (!$this->loaded) {
            $this->loadFromConnection($connection);
        }

        $suggestedName = $this->buildSuggestedGroupName($activeIngredient, $productName);
        if ($activeIngredient === null || trim($activeIngredient) === '') {
            return [
                'group_id' => null,
                'group_name' => null,
                'suggested_name' => null,
                'match_type' => 'none',
            ];
        }

        // 1. Coincidencia exacta por equivalencia completa (principio activo + dosis + forma)
        if ($suggestedName !== null) {
            $key = $this->normalize($suggestedName);
            if (isset($this->normalizedIndex[$key])) {
                return [
                    'group_id' => $this->normalizedIndex[$key]['id'],
                    'group_name' => $this->normalizedIndex[$key]['name'],
                    'suggested_name' => $suggestedName,
                    'match_type' => 'exact_equivalence',
                ];
            }
        }

        // 2. Coincidencia exacta por principio activo solo (si los grupos existentes son por molécula)
        $baseKey = $this->normalize($activeIngredient);
        if ($baseKey !== '' && isset($this->normalizedIndex[$baseKey])) {
            return [
                'group_id' => $this->normalizedIndex[$baseKey]['id'],
                'group_name' => $this->normalizedIndex[$baseKey]['name'],
                'suggested_name' => $suggestedName ?? $this->normalizedIndex[$baseKey]['name'],
                'match_type' => 'exact_ingredient',
            ];
        }

        // 3. Coincidencia por productos hermanos en Master con el mismo principio activo y group_id asignado
        if (
            mb_strlen($baseKey, 'UTF-8') >= 4
            && Schema::connection($connection)->hasTable('products')
            && Schema::connection($connection)->hasTable('groups_products')
            && Schema::connection($connection)->hasColumn('products', 'group_id')
        ) {
            $siblingQuery = DB::connection($connection)
                ->table('products as p')
                ->join('groups_products as g', 'g.id', '=', 'p.group_id')
                ->whereNotNull('p.group_id')
                ->whereRaw('UPPER(TRIM(p.active_ingredient)) = ?', [$baseKey])
                ->selectRaw('p.group_id, g.name as group_name, COUNT(*) as total')
                ->groupBy('p.group_id', 'g.name')
                ->orderByDesc('total');

            if ($excludeProductId !== null && $excludeProductId > 0) {
                $siblingQuery->where('p.id', '!=', $excludeProductId);
            }

            $sibling = $siblingQuery->first();
            if ($sibling) {
                return [
                    'group_id' => (int) $sibling->group_id,
                    'group_name' => (string) $sibling->group_name,
                    'suggested_name' => $suggestedName ?? (string) $sibling->group_name,
                    'match_type' => 'sibling_product',
                ];
            }
        }

        return [
            'group_id' => null,
            'group_name' => null,
            'suggested_name' => $suggestedName,
            'match_type' => 'suggested_new',
        ];
    }
}
