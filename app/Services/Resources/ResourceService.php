<?php

declare(strict_types=1);

namespace App\Services\Resources;

use App\Models\GroupsLaboratory;
use App\Models\Category;
use App\Models\Laboratory;
use App\Models\Origin;
use App\Models\Supplier;
use App\Models\ExchangeRate;
use App\Models\Product;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class ResourceService
{
    /**
     * Construye el identificador de aislamiento de caché usando tenant, conexión y base de datos real.
     */
    private static function cacheScope(): string
    {
        $isTenant = function_exists('tenancy') && tenancy()->initialized && tenant() !== null;
        $tenantId = $isTenant ? (string) tenant('id') : 'central';
        $conn = \Illuminate\Support\Facades\DB::getDefaultConnection();
        $rawDatabase = (string) (config("database.connections.{$conn}.database") ?? $conn);
        $database = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $rawDatabase) ?: $conn;

        return "{$tenantId}.{$conn}.{$database}";
    }

    /**
     * Limpia la caché de laboratorios para la conexión/tenant actual y variantes conocidas.
     */
    public static function clearLaboratoriesCache(): void
    {
        $conn = \Illuminate\Support\Facades\DB::getDefaultConnection();
        Cache::forget('resources.laboratories');
        Cache::forget('resources.laboratories.mysql');
        Cache::forget('resources.laboratories.master_catalog');
        Cache::forget('resources.laboratories.tenant');
        if ($conn) {
            Cache::forget("resources.laboratories.{$conn}");
        }
        $scope = self::cacheScope();
        Cache::forget('resources.laboratories.' . $scope);
        Cache::forget('resources.laboratories.with_stock.' . $scope);
    }

    /**
     * Obtiene una lista de laboratorios con su grupo y conteo de productos, utilizando caché.
     * Cuando $onlyWithStock es true, devuelve únicamente laboratorios con al menos 1 unidad en lotes.
     */
    public function getLaboratories(?string $search = null, ?int $limit = null, bool $onlyWithStock = false): Collection
    {
        $applyStockFilter = static function ($query): void {
            $query->whereHas('products', function ($productQuery): void {
                $productQuery->whereHas('lots', function ($lotQuery): void {
                    $lotQuery->where('quantity', '>', 0);
                });
            });
        };

        if ($search !== null && trim($search) !== '') {
            $safeLimit = max(1, min($limit ?? 30, 100));

            $query = Laboratory::withCount('products')
                ->where('name', 'like', '%' . trim($search) . '%');

            if ($onlyWithStock) {
                $applyStockFilter($query);
            }

            return $query->orderBy('name')
                ->limit($safeLimit)
                ->get(['id', 'name', 'group_id']);
        }

        if ($onlyWithStock) {
            // Caché corta (5 min) para reflejar cambios recientes de inventario
            return Cache::remember('resources.laboratories.with_stock.' . self::cacheScope(), now()->addMinutes(5), function () use ($applyStockFilter) {
                $query = Laboratory::withCount('products');
                $applyStockFilter($query);

                return $query->orderBy('name')
                    ->get(['id', 'name', 'group_id']);
            });
        }

        return Cache::remember('resources.laboratories.' . self::cacheScope(), now()->addDay(), function () {
            return Laboratory::withCount('products')
                ->orderBy('name')
                ->get(['id', 'name', 'group_id']);
        });
    }

    /**
     * Obtiene una lista de todos los grupos de laboratorios, utilizando caché.
     */
    public function getLaboratoryGroups(): Collection
    {
        return Cache::remember('resources.laboratory_groups.' . self::cacheScope(), now()->addDay(), function () {
            return GroupsLaboratory::orderBy('name')->get(['id', 'name']);
        });
    }

    /**
     * Obtiene una lista de todos los orígenes, utilizando caché.
     */
    public function getOrigins(): Collection
    {
        return Cache::remember('resources.origins.' . self::cacheScope(), now()->addDay(), function () {
            return Origin::orderBy('name')->get(['id', 'name']);
        });
    }

    /**
     * Obtiene una lista de todos los proveedores, utilizando caché.
     */
    public function getSuppliers(): Collection
    {
        $suppliers = Cache::remember('resources.suppliers.' . self::cacheScope(), now()->addDay(), function () {
            return Supplier::orderBy('name')->get(['id', 'name']);
        });

        // Evitar evaluar appends (debt, latest_score_value, score_breakdown) que causan N+1
        // y fallan en master_catalog por tablas operativas inexistentes (invoices, supplier_scores).
        $suppliers->each(static function (Supplier $supplier): void {
            $supplier->setAppends([]);
        });

        return $suppliers;
    }

    /**
     * Obtiene una lista de todas las categorías aplicando filtros por tipo (dishes, inventory o all).
     */
    public function getCategories(array $filters = []): Collection
    {
        $hasTypeCol = Category::ensureTypeColumn();
        $hasPhotoCol = (new Category())->getConnection()->getSchemaBuilder()->hasColumn('categories', 'photo_url');
        $columns = ['id', 'name'];
        if ($hasTypeCol) {
            $columns[] = 'type';
        }
        if ($hasPhotoCol) {
            $columns[] = 'photo_url';
        }
        $requestedType = $filters['type'] ?? 'inventory';

        if (in_array($requestedType, ['dishes', 'dish'], true)) {
            if ($hasTypeCol) {
                return Category::forDishes()
                    ->orderBy('name')
                    ->get($columns);
            }

            return Category::whereHas('dishes')
                ->orWhereDoesntHave('products')
                ->orderBy('name')
                ->get($columns);
        }

        if ($requestedType === 'all') {
            return Category::orderBy('name')->get($columns);
        }

        return Category::forInventory()
            ->orderBy('name')
            ->get($columns);
    }

    public function getAllProducts(): Collection
    {
        return Cache::remember('resources.products.' . self::cacheScope(), now()->addDay(), function () {
            return Product::orderBy('name')->get();
        });
    }

    /**
     * Clave de caché de una tasa individual, aislada por conexión (inquilino).
     */
    public static function exchangeRateCacheKey(string $currencyCode, bool $fallback = false): string
    {
        $key = 'resources.exchange_rate.' . self::cacheScope() . ".{$currencyCode}";

        return $fallback ? "{$key}.fallback" : $key;
    }

    /**
     * Clave de caché del listado de tasas, aislada por conexión (inquilino).
     */
    public static function allExchangeRatesCacheKey(): string
    {
        return 'resources.all_exchange_rates.' . self::cacheScope();
    }

    /**
     * Obtiene una sola tasa, utilizando caché y una estrategia robusta de recuperación (Fallback Cache).
     */
    public function getExchangeRate(string $currencyCode): float
    {
        if ($currencyCode === 'BS' || $currencyCode === 'VES') {
            $setting = \App\Models\GeneralSetting::first();
            $tpvRateType = $setting?->tpv_rate_type;

            if ($tpvRateType === 'binance') {
                $currencyCode = 'BINANCE';
            } elseif ($tpvRateType === 'eur') {
                $currencyCode = 'EUR';
            } elseif ($tpvRateType === 'bcv') {
                $currencyCode = 'BS';
            } else {
                $isRestaurant = $setting?->business_type === 'restaurant';
                $currencyCode = $isRestaurant ? 'BINANCE' : 'EUR';
            }
        }

        $cacheKey = self::exchangeRateCacheKey($currencyCode);
        $fallbackKey = self::exchangeRateCacheKey($currencyCode, true);

        try {
            // Intentar obtener la tasa fresca o desde la caché con expiración
            $rate = Cache::remember($cacheKey, now()->addHours(1), function () use ($currencyCode, $fallbackKey) {
                if ($currencyCode === 'COP' || $currencyCode === 'COPC') {
                    $exchangeRate = ExchangeRate::where('currency_code', $currencyCode)
                        ->where('rate', '>=', 100)
                        ->orderByDesc('updated_at')
                        ->orderByDesc('created_at')
                        ->orderByDesc('id')
                        ->first();

                    if (!$exchangeRate && $currencyCode === 'COP') {
                        $exchangeRate = ExchangeRate::where('currency_code', 'COPC')
                            ->where('rate', '>=', 100)
                            ->orderByDesc('updated_at')
                            ->orderByDesc('created_at')
                            ->orderByDesc('id')
                            ->first();
                    }
                } else {
                    $exchangeRate = ExchangeRate::where('currency_code', $currencyCode)
                        ->orderByDesc('updated_at')
                        ->orderByDesc('created_at')
                        ->orderByDesc('id')
                        ->first();
                    if (!$exchangeRate && ($currencyCode === 'BCV' || $currencyCode === 'BS')) {
                        $exchangeRate = ExchangeRate::whereIn('currency_code', ['BS', 'BCV', 'VES'])
                            ->orderByDesc('updated_at')
                            ->orderByDesc('created_at')
                            ->orderByDesc('id')
                            ->first();
                    }
                }

                if ($exchangeRate) {
                    $val = (float) $exchangeRate->rate;
                    // Almacenar en caché persistente (sin expiración) como fallback de seguridad
                    Cache::forever($fallbackKey, $val);
                    return $val;
                }

                // Si no hay registro fresco pero hay fallback, usarlo
                if (Cache::has($fallbackKey)) {
                    $cachedFallback = (float) Cache::get($fallbackKey);
                    if ($currencyCode !== 'COP' && $currencyCode !== 'COPC' || $cachedFallback >= 100) {
                        return $cachedFallback;
                    }
                }

                return ($currencyCode === 'COP' || $currencyCode === 'COPC') ? 3300.0 : 1.0;
            });

            return $rate;
        } catch (\Exception $e) {
            // Registrar el error para observabilidad detallando el fallo de base de datos/caché
            Log::error("Fallo al recuperar tasa de cambio para '{$currencyCode}' en ResourceService::getExchangeRate. Se utilizará fallback.", [
                'currency_code' => $currencyCode,
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            // Fallback ante cualquier error de red, timeout o fallo de base de datos
            if (Cache::has($fallbackKey)) {
                $cachedFallback = (float) Cache::get($fallbackKey);
                if ($currencyCode !== 'COP' && $currencyCode !== 'COPC' || $cachedFallback >= 100) {
                    return $cachedFallback;
                }
            }
            return ($currencyCode === 'COP' || $currencyCode === 'COPC') ? 3300.0 : 1.0;
        }
    }

    /**
     * Obtiene todas las tasas, utilizando caché o filtradas por fecha histórica.
     */
    public function getAllExchangeRate(?string $date = null): Collection
    {
        if (!empty($date)) {
            try {
                $parsedDate = \Carbon\Carbon::parse($date)->endOfDay();
                $currencyCodes = ExchangeRate::query()
                    ->where('created_at', '<=', $parsedDate)
                    ->distinct()
                    ->pluck('currency_code');

                $historicalRates = new Collection();
                foreach ($currencyCodes as $code) {
                    $latest = ExchangeRate::query()
                        ->where('currency_code', $code)
                        ->where('created_at', '<=', $parsedDate)
                        ->orderByDesc('created_at')
                        ->orderByDesc('updated_at')
                        ->orderByDesc('id')
                        ->first(['currency_code', 'rate', 'source']);

                    if ($latest) {
                        $historicalRates->push($latest);
                    }
                }

                if ($historicalRates->isNotEmpty()) {
                    return new Collection($historicalRates->sortBy('currency_code')->values()->all());
                }
            } catch (\Throwable $e) {
                Log::warning("Error al consultar tasas para fecha '{$date}': " . $e->getMessage());
            }
        }

        return Cache::remember(self::allExchangeRatesCacheKey(), now()->addHours(1), function () {
            $currencyCodes = ExchangeRate::query()
                ->distinct()
                ->pluck('currency_code');

            $rates = new Collection();
            foreach ($currencyCodes as $code) {
                $latest = ExchangeRate::query()
                    ->where('currency_code', $code)
                    ->orderByDesc('updated_at')
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->first(['currency_code', 'rate', 'source']);

                if ($latest) {
                    $rates->push($latest);
                }
            }

            // Proteger las tasas de COP y COPC si hay valores anómalos menores a 100
            foreach ($rates as $item) {
                if (in_array($item->currency_code, ['COP', 'COPC']) && floatval($item->rate) < 100) {
                    $validRate = ExchangeRate::where('currency_code', $item->currency_code)
                        ->where('rate', '>=', 100)
                        ->orderByDesc('updated_at')
                        ->orderByDesc('created_at')
                        ->orderByDesc('id')
                        ->value('rate');
                    $item->rate = $validRate ?: 3300.0;
                }
            }

            return new Collection($rates->sortBy('currency_code')->values()->all());
        });
    }

    /**
     * Obtiene una lista de todas las categorías, utilizando caché.
     */
    public function getProductByBarcode(string $barcode): Product
    {
        $foundProduct = null;
        $matchedVariant = null;

        // Priorizar la búsqueda exacta por código de barras de variante activa
        if (\Illuminate\Support\Facades\Schema::hasTable('product_variants')) {
            $matchedVariant = \App\Models\ProductVariant::query()
                ->where('barcode', $barcode)
                ->where('is_active', true)
                ->first();

            if ($matchedVariant) {
                $foundProduct = Product::find($matchedVariant->product_id);
            }
        }

        if (!$foundProduct) {
            $foundProduct = Product::where('barcode', $barcode)->first();
        }

        if (!$foundProduct && \Illuminate\Support\Facades\Schema::hasTable('product_barcodes')) {
            $altBarcode = \App\Models\ProductBarcode::where('barcode', $barcode)->first();
            if ($altBarcode) {
                $foundProduct = Product::find($altBarcode->product_id);
            }
        }

        if (!$foundProduct) {
            throw new ModelNotFoundException("Producto con código de barras '{$barcode}' no encontrado.");
        }

        $product = $this->loadProductDetails($foundProduct);

        if ($matchedVariant) {
            // Adjuntar la variante coincidente para agregar directo en TPV
            $product->setAttribute('selected_variant_id', $matchedVariant->id);
            $product->setAttribute('matched_variant', $matchedVariant);
            $product->setAttribute('matched_variant_id', $matchedVariant->id);
        }

        return $product;
    }

    public function loadProductDetails(Product $product): Product
    {
        if (!$product) {
            throw new ModelNotFoundException("Producto no encontrado.");
        }

        $relations = ['laboratory'];
        if (\Illuminate\Support\Facades\Schema::hasTable('product_variants')) {
            $relations['variants'] = fn ($q) => $q->where('is_active', true)->orderBy('id');
        }

        $product->load($relations);

        $product->loadSum('lots', 'quantity');

        // Incluir todo lote con stock positivo (incluso vencidos) para mostrarlo y permitir venta en TPV
        $validStockSum = $product->lots()
            ->where('quantity', '>', 0)
            ->sum('quantity');

        $product->setAttribute('valid_stock_sum', (int) ($validStockSum ?? 0));

        // Calcular stock real por variante activa desde product_lots (fallback a product_variants.stock)
        if ($product->relationLoaded('variants') && $product->variants->isNotEmpty()) {
            $hasLotVariantCol = \Illuminate\Support\Facades\Schema::hasColumn('product_lots', 'product_variant_id');
            $lotStockByVariant = [];

            if ($hasLotVariantCol) {
                $lotStockByVariant = \App\Models\ProductLot::query()
                    ->available()
                    ->select('product_variant_id', \Illuminate\Support\Facades\DB::raw('SUM(quantity) as total_qty'))
                    ->whereIn('product_variant_id', $product->variants->pluck('id')->all())
                    ->where('quantity', '>', 0)
                    ->groupBy('product_variant_id')
                    ->pluck('total_qty', 'product_variant_id')
                    ->all();
            }

            $product->variants->each(function (\App\Models\ProductVariant $variant) use ($hasLotVariantCol, $lotStockByVariant): void {
                $realStock = $hasLotVariantCol && array_key_exists($variant->id, $lotStockByVariant)
                    ? max(0, (int) floor((float) $lotStockByVariant[$variant->id]))
                    : ($hasLotVariantCol ? 0 : max(0, (int) $variant->stock));

                $variant->setAttribute('stock', $realStock);
                $variant->setAttribute('available_stock', $realStock);
            });
        }

        return $product;
    }
}
