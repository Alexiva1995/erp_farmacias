<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class GroupResolverService
{
    /**
     * Palabras vacías y sales farmacéuticas ignoradas al comparar grupos por similitud de tokens.
     *
     * @var array<int, string>
     */
    private const IGNORED_MOLECULE_WORDS = [
        'DE', 'DEL', 'LA', 'LAS', 'EL', 'LOS', 'CON', 'SIN', 'EN', 'POR', 'PARA', 'Y',
        'MALEATO', 'POTASICO', 'SODICO', 'CLORHIDRATO', 'BROMHIDRATO', 'SULFATO',
        'FUMARATO', 'TARTRATO', 'BESILATO', 'MESILATO', 'FOSFATO', 'SUCCINATO',
        'ACETATO', 'MONOHIDRATO', 'DIHIDRATO', 'ANHIDRO', 'HEMIHIDRATO', 'TRIHIDRATO',
        'CALCIO', 'MAGNESIO', 'SODIO', 'POTASIO', 'ZINC', 'BASE', 'ACIDO',
        'TAB', 'COMP', 'CAP', 'AMP', 'JBE', 'SUSP', 'SOL', 'CREM', 'GEL', 'UNG',
        'GOT', 'SUP', 'SOB', 'OVU', 'INJ', 'SPRAY', 'LOC', 'POLV', 'POM', 'EMUL',
        'ELIX', 'GRAG', 'FCO', 'BLIS', 'UNI',
    ];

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
        // Preservar '+' y convertir '/' entre moléculas (no entre dígitos/dosis como 250MG/5ML) a ' + '
        $clean = preg_replace('/([A-ZÑ])\s*\/\s*([A-ZÑ])/u', '$1 + $2', $clean) ?? $clean;
        $clean = preg_replace('/\s*\+\s*/u', ' + ', $clean) ?? $clean;
        $clean = preg_replace('/[^A-ZÑ0-9+\/%\.\s]/u', ' ', $clean) ?? $clean;
        $clean = preg_replace('/(\d+(?:\.\d+)?)\s*(MG|MCG|UG|ML|CC|UI|MEQ|GR|G|%)\b/u', '$1$2', $clean) ?? $clean;
        $clean = preg_replace('/\s+/u', ' ', trim($clean)) ?? trim($clean);

        return $clean;
    }

    /**
     * Determina si el nombre de un producto corresponde a una presentación inyectable / ampolla.
     */
    public function isInjectable(?string $text): bool
    {
        if ($text === null || trim($text) === '') {
            return false;
        }

        $norm = $this->normalize($text);
        if ($norm === '') {
            return false;
        }

        return preg_match('/\b(AMP|AMPOLLAS?|INYECTABLES?|INY|INJ|SOL\.?\s*INY|USO\s+I\s*M|USO\s+I\s*V|VIAL(?:ES)?)\b/u', $norm) === 1
            || preg_match('/\bI\s*\.?\s*M\b/u', $norm) === 1 && preg_match('/\bI\s*\.?\s*V\b/u', $norm) === 1;
    }

    /**
     * Determina si el nombre de un grupo contiene marcador explícito de inyectable / ampolla.
     */
    public function groupHasInjectableMarker(?string $groupName): bool
    {
        if ($groupName === null || trim($groupName) === '') {
            return false;
        }

        $norm = $this->normalize($groupName);
        if ($norm === '') {
            return false;
        }

        return preg_match('/\b(AMP|AMPOLLAS?|INY|INJ|INYECTABLES?|VIAL(?:ES)?)\b/u', $norm) === 1;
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

            // Priorizar detección de inyectables (AMP) antes de formas genéricas como SOL
            if ($this->isInjectable($upperName)) {
                $form = 'AMP';
            } elseif (preg_match('/\b(TAB|COMP|CAP|AMP|JBE|SUSP|SOL|CREM|GEL|UNG|GOT|SUP|SOB|OVU|INJ|INY|SPRAY|LOC|POLV|POM|EMUL|ELIX|GRAG)\b/u', $upperName, $m) === 1) {
                $form = in_array($m[1], ['INJ', 'INY'], true) ? 'AMP' : $m[1];
            }

            if ($form !== 'OVU' && preg_match('/\b(?:VAGINAL(?:ES)?|VAG)\b/u', $upperName) === 1) {
                $form = trim(($form ?? '') . ' VAG');
            } elseif (preg_match('/\b(?:TOPIC[OA]S?|TOP)\b/u', $upperName) === 1) {
                $form = trim(($form ?? '') . ' TOP');
            } elseif (preg_match('/\b(?:SUBLING(?:UAL(?:ES)?)?|SL)\b/u', $upperName) === 1) {
                $form = trim(($form ?? '') . ' SL');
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

        $targetIsInjectable = $this->isInjectable($productName);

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

        // 2. Coincidencia exacta por principio activo solo (no aplicar si es inyectable para evitar mezclar con tabletas)
        $baseKey = $this->normalize($activeIngredient);
        if (!$targetIsInjectable && $baseKey !== '' && isset($this->normalizedIndex[$baseKey])) {
            return [
                'group_id' => $this->normalizedIndex[$baseKey]['id'],
                'group_name' => $this->normalizedIndex[$baseKey]['name'],
                'suggested_name' => $suggestedName ?? $this->normalizedIndex[$baseKey]['name'],
                'match_type' => 'exact_ingredient',
            ];
        }

        // 3. Coincidencia por productos hermanos en Master con el mismo principio activo y group_id asignado
        // Si el producto es inyectable, exigir que el grupo hermano contenga marcador AMP/INY/INJ/AMPOLLA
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

            if ($targetIsInjectable) {
                $siblingQuery->where(function ($q): void {
                    $q->whereRaw("UPPER(g.name) LIKE '%AMP%'")
                        ->orWhereRaw("UPPER(g.name) LIKE '%INY%'")
                        ->orWhereRaw("UPPER(g.name) LIKE '%INJ%'")
                        ->orWhereRaw("UPPER(g.name) LIKE '%VIAL%'");
                });
            } else {
                $siblingQuery->whereRaw("UPPER(g.name) NOT LIKE '%AMP%'")
                    ->whereRaw("UPPER(g.name) NOT LIKE '%INY%'")
                    ->whereRaw("UPPER(g.name) NOT LIKE '%INJ%'")
                    ->whereRaw("UPPER(g.name) NOT LIKE '%VIAL%'");
            }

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

        // 4. Coincidencia difusa / por tokens dentro de los grupos existentes
        // Tolera diferencias de orden, sales (ej. MALEATO DE), separadores (/ vs +) y errores tipográficos leves
        $fuzzyMatch = $this->findBestFuzzyGroup($activeIngredient, $productName);
        if ($fuzzyMatch !== null) {
            return [
                'group_id' => $fuzzyMatch['id'],
                'group_name' => $fuzzyMatch['name'],
                'suggested_name' => $fuzzyMatch['name'],
                'match_type' => 'fuzzy_match',
            ];
        }

        return [
            'group_id' => null,
            'group_name' => null,
            'suggested_name' => $suggestedName,
            'match_type' => 'suggested_new',
        ];
    }

    /**
     * Busca el grupo existente más parecido por tokens de moléculas y dosis.
     *
     * @return array{id: int, name: string, score: float}|null
     */
    private function findBestFuzzyGroup(string $activeIngredient, ?string $productName): ?array
    {
        if (empty($this->normalizedIndex)) {
            return null;
        }

        $targetMolecules = $this->extractMoleculeTokens($activeIngredient);
        if (empty($targetMolecules)) {
            return null;
        }

        $dosageSource = $this->normalize($activeIngredient . ' ' . ($productName ?? ''));
        $targetDosages = $this->extractDosageTokens($dosageSource);
        $targetIsInjectable = $this->isInjectable($productName);

        $best = null;
        $bestScore = 0.0;

        foreach ($this->normalizedIndex as $normName => $group) {
            // Separar estrictamente inyectables (AMP) de presentaciones no inyectables
            $groupIsInjectable = $this->groupHasInjectableMarker($normName);
            if ($targetIsInjectable !== $groupIsInjectable) {
                continue;
            }

            $groupMolecules = $this->extractMoleculeTokens($normName);
            if (empty($groupMolecules)) {
                continue;
            }

            // Cada molécula del objetivo debe encontrar un equivalente en el grupo (o viceversa)
            $matchedTarget = 0.0;
            foreach ($targetMolecules as $tMol) {
                $bestMolSim = 0.0;
                foreach ($groupMolecules as $gMol) {
                    $sim = $this->tokenSimilarity($tMol, $gMol);
                    if ($sim > $bestMolSim) {
                        $bestMolSim = $sim;
                    }
                }
                if ($bestMolSim >= 0.78) {
                    $matchedTarget += $bestMolSim;
                }
            }

            $coverageTarget = $matchedTarget / count($targetMolecules);
            if ($coverageTarget < 0.78) {
                continue;
            }

            // Verificar también cobertura inversa para evitar que un grupo con moléculas extra gane erróneamente
            $matchedGroup = 0.0;
            foreach ($groupMolecules as $gMol) {
                $bestMolSim = 0.0;
                foreach ($targetMolecules as $tMol) {
                    $sim = $this->tokenSimilarity($gMol, $tMol);
                    if ($sim > $bestMolSim) {
                        $bestMolSim = $sim;
                    }
                }
                if ($bestMolSim >= 0.78) {
                    $matchedGroup += $bestMolSim;
                }
            }
            $coverageGroup = $matchedGroup / count($groupMolecules);
            if ($coverageGroup < 0.75) {
                continue;
            }

            $score = ($coverageTarget * 0.55) + ($coverageGroup * 0.25);

            // Evaluar coincidencia de dosis (bonifica si coinciden, penaliza fuerte si hay dosis conflictivas)
            $groupDosages = $this->extractDosageTokens($normName);
            if (!empty($groupDosages) && !empty($targetDosages)) {
                $commonDosages = array_intersect($groupDosages, $targetDosages);
                if (count($commonDosages) === count($groupDosages)) {
                    $score += 0.20;
                } elseif (count($commonDosages) > 0) {
                    $score += 0.08 * (count($commonDosages) / count($groupDosages));
                } else {
                    // Si ambos tienen dosis explícitas y ninguna coincide, descartar candidato
                    continue;
                }
            } elseif (!empty($groupDosages) && empty($targetDosages)) {
                // Grupo tiene dosis específica pero el producto no indica dosis
                $score -= 0.10;
            }

            if ($score > $bestScore && $score >= 0.75) {
                $bestScore = $score;
                $best = [
                    'id' => $group['id'],
                    'name' => $group['name'],
                    'score' => round($score, 4),
                ];
            }
        }

        return $best;
    }

    /**
     * Extrae tokens alfabéticos de moléculas ignorando sales, conectores y formas farmacéuticas.
     *
     * @return array<int, string>
     */
    private function extractMoleculeTokens(string $text): array
    {
        $norm = $this->normalize($text);
        $norm = preg_replace('/\b\d+(?:\.\d+)?(?:\/\d+(?:\.\d+)?)?\s*(?:MG|MCG|UG|ML|CC|UI|MEQ|G|%)(?:\/\d*(?:ML|CC|G|L))?\b/u', ' ', $norm) ?? $norm;
        $norm = preg_replace('/[^A-ZÑ\s]/u', ' ', $norm) ?? $norm;
        $parts = preg_split('/\s+/u', trim($norm), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $ignored = array_flip(self::IGNORED_MOLECULE_WORDS);
        $tokens = [];
        foreach ($parts as $word) {
            if (mb_strlen($word, 'UTF-8') < 4 || isset($ignored[$word])) {
                continue;
            }
            $tokens[] = $word;
        }

        return array_values(array_unique($tokens));
    }

    /**
     * Extrae concentraciones/dosis normalizadas (ej. ["650MG", "4MG"]).
     *
     * @return array<int, string>
     */
    private function extractDosageTokens(string $normalizedText): array
    {
        if (!preg_match_all('/\b(\d+(?:\.\d+)?)\s*(MG|MCG|UG|ML|CC|UI|MEQ|G|%)\b/u', $normalizedText, $matches, PREG_SET_ORDER)) {
            return [];
        }

        $dosages = [];
        foreach ($matches as $m) {
            $dosages[] = $m[1] . $m[2];
        }

        return array_values(array_unique($dosages));
    }

    /**
     * Calcula similitud entre dos tokens (exacta = 1.0, difusa usando similar_text).
     */
    private function tokenSimilarity(string $a, string $b): float
    {
        if ($a === $b) {
            return 1.0;
        }

        $percent = 0.0;
        similar_text($a, $b, $percent);
        return $percent / 100.0;
    }
}
