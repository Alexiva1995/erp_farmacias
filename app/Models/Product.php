<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use App\Services\Resources\ResourceService;
use Illuminate\Support\Str;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    protected static array $designatedPriceSchemaEnsured = [];

    /**
     * Contexto opcional de origen para el historial de precios (no se persiste en products).
     */
    public ?string $priceHistorySource = null;
    public ?string $priceHistoryNotes = null;

    /**
     * Asegura que las columnas de precio designado existan en la conexión activa (soporte multi-tenant).
     */
    public static function ensureDesignatedPriceSchema($connection = null): void
    {
        try {
            $conn = $connection ?? (new static())->getConnection();
            $connName = $conn->getName() . ':' . (function_exists('tenancy') && tenancy()->initialized ? (string) tenancy()->tenant?->id : 'central');

            if (!empty(static::$designatedPriceSchemaEnsured[$connName])) {
                return;
            }

            if ($conn->transactionLevel() > 0) {
                return;
            }

            static::$designatedPriceSchemaEnsured[$connName] = true;
            $schema = $conn->getSchemaBuilder();

            if ($schema->hasTable('products')) {
                $missingDesignatedUsd = !$schema->hasColumn('products', 'designated_price');
                $missingDesignatedCop = !$schema->hasColumn('products', 'designated_price_cop');

                if ($missingDesignatedUsd || $missingDesignatedCop) {
                    $schema->table('products', function (\Illuminate\Database\Schema\Blueprint $table) use ($missingDesignatedUsd, $missingDesignatedCop) {
                        if ($missingDesignatedUsd) {
                            $table->decimal('designated_price', 15, 4)->nullable()->after('sale_price');
                        }
                        if ($missingDesignatedCop) {
                            $afterCol = $missingDesignatedUsd ? 'designated_price' : 'sale_price';
                            $table->decimal('designated_price_cop', 14, 2)->nullable()->after($afterCol);
                        }
                    });
                }
            }
        } catch (\Throwable $e) {
            // Ignorar errores de concurrencia o permisos DDL restringidos
        }
    }

    /**
     * El "booted" método del modelo.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('not_pending', function ($builder) {
            $model = $builder->getModel();
            $connectionName = $model->getConnectionName() ?: (string) config('database.default');
            static $hasColumnCache = [];

            if (!isset($hasColumnCache[$connectionName])) {
                try {
                    $hasColumn = \Illuminate\Support\Facades\Schema::connection($connectionName)
                        ->hasColumn($model->getTable(), 'is_pending_approval');
                    if ($hasColumn || !app()->runningUnitTests()) {
                        $hasColumnCache[$connectionName] = $hasColumn;
                    }
                } catch (\Throwable) {
                    $hasColumn = false;
                }
            } else {
                $hasColumn = $hasColumnCache[$connectionName];
            }

            if ($hasColumn) {
                $builder->where($model->qualifyColumn('is_pending_approval'), false);
            }
        });

        static::saving(function ($product) {
            $checkColumns = ['is_chronic', 'treatment_duration_days', 'consumption_type', 'purchase_unit_name', 'pack_unit_name', 'purchase_cost', 'designated_price', 'designated_price_cop'];
            foreach ($checkColumns as $col) {
                if (array_key_exists($col, $product->attributes) && !\Illuminate\Support\Facades\Schema::hasColumn('products', $col)) {
                    unset($product->attributes[$col]);
                }
            }
        });

        static::updated(function (Product $product) {
            $oldCostRaw = $product->getOriginal('unit_cost');
            $newCostRaw = $product->getAttribute('unit_cost');
            $oldPriceRaw = $product->getOriginal('sale_price');
            $newPriceRaw = $product->getAttribute('sale_price');

            $costChanged = round((float) ($oldCostRaw ?? 0), 4) !== round((float) ($newCostRaw ?? 0), 4);
            $priceChanged = round((float) ($oldPriceRaw ?? 0), 4) !== round((float) ($newPriceRaw ?? 0), 4);

            if (!$costChanged && !$priceChanged) {
                return;
            }

            try {
                $conn = $product->getConnection();
                if (!$conn->getSchemaBuilder()->hasTable('product_price_histories')) {
                    return;
                }

                ProductPriceHistory::create([
                    'product_id' => $product->id,
                    'user_id' => auth()->id(),
                    'old_unit_cost' => $oldCostRaw !== null ? round((float) $oldCostRaw, 4) : null,
                    'new_unit_cost' => $newCostRaw !== null ? round((float) $newCostRaw, 4) : null,
                    'old_sale_price' => $oldPriceRaw !== null ? round((float) $oldPriceRaw, 4) : null,
                    'new_sale_price' => $newPriceRaw !== null ? round((float) $newPriceRaw, 4) : null,
                    'source' => $product->priceHistorySource ?: 'manual',
                    'notes' => $product->priceHistoryNotes,
                ]);
            } catch (\Throwable $e) {
                // Silenciar si la tabla aún no existe en entornos heredados o migraciones en curso
            }
        });

        static::updated(function (Product $product): void {
            if (!$product->wasChanged('group_id')) {
                return;
            }
            if (!function_exists('tenancy') || !tenancy()->initialized) {
                return;
            }
            try {
                $masterConn = 'master_catalog';
                if (!config("database.connections.{$masterConn}") || !\Illuminate\Support\Facades\Schema::connection($masterConn)->hasTable('products')) {
                    return;
                }

                // Exigir coincidencia por código de barra para evitar pisar un producto ajeno por colisión de ID
                $barcode = trim((string) ($product->barcode ?? ''));
                if ($barcode === '') {
                    \Illuminate\Support\Facades\Log::warning("Product::updated omitió sincronizar group_id hacia master_catalog: producto #{$product->id} sin barcode.");
                    return;
                }

                $masterProduct = \Illuminate\Support\Facades\DB::connection($masterConn)
                    ->table('products')
                    ->where('id', (int) $product->id)
                    ->first(['id', 'barcode']);

                $targetMasterId = null;
                if ($masterProduct && trim((string) ($masterProduct->barcode ?? '')) === $barcode) {
                    $targetMasterId = (int) $masterProduct->id;
                } else {
                    $matchedByBarcode = \Illuminate\Support\Facades\DB::connection($masterConn)
                        ->table('products')
                        ->where('barcode', $barcode)
                        ->value('id');
                    if ($matchedByBarcode) {
                        $targetMasterId = (int) $matchedByBarcode;
                    }
                }

                if ($targetMasterId === null) {
                    return;
                }

                $masterGroupId = null;
                $localGroupId = $product->group_id !== null ? (int) $product->group_id : null;
                if ($localGroupId !== null && \Illuminate\Support\Facades\Schema::connection($masterConn)->hasTable('groups_products')) {
                    $localGroup = \Illuminate\Support\Facades\DB::table('groups_products')->where('id', $localGroupId)->first();
                    if ($localGroup) {
                        $normalizedName = mb_substr(trim((string) $localGroup->name), 0, 255);
                        $lowerName = mb_strtolower($normalizedName);

                        $masterGroupByName = \Illuminate\Support\Facades\DB::connection($masterConn)
                            ->table('groups_products')
                            ->whereRaw('LOWER(TRIM(name)) = ?', [$lowerName])
                            ->first(['id']);

                        if ($masterGroupByName) {
                            $masterGroupId = (int) $masterGroupByName->id;
                        } else {
                            $existingGroupById = \Illuminate\Support\Facades\DB::connection($masterConn)
                                ->table('groups_products')
                                ->where('id', (int) $localGroup->id)
                                ->first(['id', 'name']);

                            if ($existingGroupById) {
                                \Illuminate\Support\Facades\Log::warning("Colisión de ID en master_catalog.groups_products para id={$localGroup->id} (local='{$normalizedName}', master='{$existingGroupById->name}').");
                                return;
                            }

                            $masterGroupId = (int) \Illuminate\Support\Facades\DB::connection($masterConn)
                                ->table('groups_products')
                                ->insertGetId([
                                    'name' => $normalizedName,
                                    'created_at' => now(),
                                    'updated_at' => now(),
                                ]);
                        }
                    }
                }

                \Illuminate\Support\Facades\DB::connection($masterConn)
                    ->table('products')
                    ->where('id', $targetMasterId)
                    ->update([
                        'group_id' => $masterGroupId,
                        'updated_at' => now(),
                    ]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Error sincronizando group_id de producto #{$product->id} hacia master_catalog: " . $e->getMessage());
            }
        });
    }

    /**
     * La tabla asociada con el modelo.
     *
     * @var string
     */
    protected $table = 'products';

    /**
     * Los atributos que se pueden asignar masivamente.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'id',
        'name',
        'description',
        'active_ingredient',
        'laboratory_id',
        'origin_id',
        'category_id',
        'group_id',
        'unit_cost',
        'lotification_completed',
        'sale_price',
        'designated_price',
        'designated_price_cop',
        'iva',
        'is_colombian_origin',
        'psychotropic',
        'barcode',
        'photo_url',
        'sales_average',
        'sales_average_weighted',
        'cycle_id',
        'is_ordered',
        'is_scarce',
        'is_pending_approval',
        'is_active',
        'no_pvp',
        'stock',
        'ignore_until',
        'manual_solicitar',
        'is_unified_group',
        'is_novaventa',
        'presentation',
        'unit_of_measure',
        'is_favorite',
        'is_chronic',
        'consumption_type',
        'treatment_duration_days',
        'price_lock_baseline',
        'sales_average_updated_at',
        'external_accumulated_sales',
        'external_sales_date',
        'credit_days',
        'allow_early_payment_discount',
        'max_units_per_order',
        'max_units_per_client_day',
        'max_units_per_client_month',
        'min_wholesale_units',
        'units_per_inner_pack',
        'units_per_master_box',
        'purchase_unit_name',
        'pack_unit_name',
        'purchase_cost',
        'requires_cold_chain',
        'sanitary_registration',
        'is_sub_recipe',
        'yield_percentage',
        'exclude_from_promotions',
        'min_stock',
        'max_stock',
        'reorder_point',
        'allow_fractional_sale',
        'fraction_unit_name',
        'fractions_per_box',
        'fraction_sale_price',
    ];

    /**
     * Los valores por defecto de los atributos del modelo.
     *
     * @var array
     */
    protected $attributes = [
        'stock' => 0,
    ];

    protected $appends = ['formatted_details', 'price_bs', 'price_cop', 'sale_price_cop', 'unit_cost_cop', 'discount_percentage', 'discount_type', 'discount_source_id'];

    /**
     * Los atributos que deben ser convertidos a tipos nativos.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'exclude_from_promotions' => 'boolean',
        'is_colombian_origin' => 'boolean',
        'is_novaventa' => 'boolean',
        'psychotropic' => 'boolean',
        'is_pending_approval' => 'boolean',
        'sale_price' => 'float',
        'designated_price' => 'float',
        'designated_price_cop' => 'float',
        'is_ordered' => 'boolean',
        'is_scarce' => 'boolean',
        'ignore_until' => 'datetime',
        'is_unified_group' => 'boolean',
        'no_pvp' => 'boolean',
        'stock' => 'float',
        'is_favorite' => 'boolean',
        'is_chronic' => 'boolean',
        'treatment_duration_days' => 'integer',
        'price_lock_baseline' => 'float',
        'external_accumulated_sales' => 'float',
        'sales_average' => 'float',
        'sales_average_weighted' => 'float',
        'credit_days' => 'integer',
        'allow_early_payment_discount' => 'boolean',
        'max_units_per_order' => 'integer',
        'max_units_per_client_day' => 'integer',
        'max_units_per_client_month' => 'integer',
        'min_wholesale_units' => 'integer',
        'units_per_inner_pack' => 'float',
        'purchase_cost' => 'float',
        'units_per_master_box' => 'integer',
        'requires_cold_chain' => 'boolean',
        'is_sub_recipe' => 'boolean',
        'min_stock' => 'float',
        'max_stock' => 'float',
        'reorder_point' => 'float',
        'allow_fractional_sale' => 'boolean',
        'fractions_per_box' => 'integer',
        'fraction_sale_price' => 'float',
    ];


    /**
     * =================================================================================================
     * RELACIONES
     * =================================================================================================
     */

    /**
     * Un producto pertenece a un laboratorio.
     */
    public function laboratory(): BelongsTo
    {
        return $this->belongsTo(Laboratory::class);
    }

    /**
     * Un producto puede tener múltiples códigos de barras alternos.
     */
    public function barcodes(): HasMany
    {
        return $this->hasMany(ProductBarcode::class);
    }

    /**
     * Historial de cambios de costos y precios del producto.
     */
    public function priceHistories(): HasMany
    {
        return $this->hasMany(ProductPriceHistory::class)
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * Un producto puede tener muchas variantes de e-commerce.
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    /**
     * Accesor para la URL de la foto.
     * Si 'photo_url' existe, devuelve la URL accesible públicamente, de lo contrario, null.
     */
    protected function photoUrl(): Attribute
    {
        return Attribute::make(
            get: function () {
                $url = $this->attributes['photo_url'] ?? null;
                if (!$url) return null;
                if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
                    return $url;
                }
                // Limpiar prefijo de storage si ya existe para evitar duplicación
                if (str_starts_with($url, '/storage/')) {
                    $url = substr($url, 9);
                } elseif (str_starts_with($url, 'storage/')) {
                    $url = substr($url, 8);
                }

                if (function_exists('tenancy') && tenancy()->initialized && function_exists('tenant_asset')) {
                    return tenant_asset($url);
                }

                return \Illuminate\Support\Facades\Storage::url($url);
            }
        );
    }

    /**
     * Un producto tiene un origen.
     */
    public function origin(): BelongsTo
    {
        return $this->belongsTo(Origin::class);
    }

    /**
     * Un producto pertenece a una categoría.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * Un producto pertenece a un grupo de productos.
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(GroupsProduct::class, 'group_id');
    }

    /**
     * Un producto tiene muchos lotes.
     */
    public function lots(): HasMany
    {
        return $this->hasMany(ProductLot::class);
    }

    /**
     * Lotes con stock positivo que vencen dentro de los próximos N días.
     * Umbral por defecto: 120 días (4 meses).
     * Se usa para la regla de Bloqueo de Compras.
     */
    public function expiringLots(int $days = 120): HasMany
    {
        return $this->hasMany(ProductLot::class)
            ->where('quantity', '>', 0)
            ->whereNotNull('expiration_date')
            ->where('expiration_date', '<=', now()->addDays($days));
    }

    /**
     * Verifica si el producto tiene lotes próximos a vencer dentro de N días.
     * Retorna true → producto BLOQUEADO para nuevas compras.
     */
    public function hasExpiringLots(int $days = 120): bool
    {
        return $this->hasMany(ProductLot::class)
            ->where('quantity', '>', 0)
            ->whereNotNull('expiration_date')
            ->where('expiration_date', '<=', now()->addDays($days))
            ->exists();
    }

    /**
     * Un producto puede tener múltiples asociaciones con proveedores (ej. precios específicos por proveedor).
     */
    public function productSuppliers(): HasMany
    {
        return $this->hasMany(ProductSupplier::class);
    }

    /**
     * Un producto tiene muchas fechas de expiración asociadas.
     */
    public function expirations(): HasMany
    {
        return $this->hasMany(Expiration::class);
    }

    /**
     * Un producto puede tener múltiples ofertas individuales.
     */
    public function individualOffers(): HasMany
    {
        return $this->hasMany(IndividualOffer::class);
    }

    /**
     * Un producto puede estar asociado a múltiples entradas de devoluciones.
     */
    public function returns(): HasMany
    {
        return $this->hasMany(ReturnEntry::class);
    }

    /**
     * Un producto puede estar en múltiples enlaces de cotización.
     */
    public function quotationLinks(): HasMany
    {
        return $this->hasMany(QuotationProduct::class);
    }

    /**
     * Un producto tiene una rentabilidad asociada.
     */
    public function profitability(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ProductProfitability::class);
    }

    /**
     * Un producto puede tener múltiples conteos de inventario.
     */
    public function productCounts(): HasMany
    {
        return $this->hasMany(ProductCount::class);
    }

    /**
     * Un producto puede estar en los detalles de múltiples órdenes.
     */
    public function orderDetails(): HasMany
    {
        return $this->hasMany(OrderDetail::class);
    }

    /**
     * Un producto puede tener múltiples movimientos de inventario.
     */
    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }

    /**
     * Un producto puede estar en los detalles de múltiples facturas.
     */
    public function invoiceDetails(): HasMany
    {
        return $this->hasMany(InvoiceDetail::class);
    }

    /**
     * Un producto puede tener múltiples controles psicotrópicos.
     */
    public function psychotropicControls(): HasMany
    {
        return $this->hasMany(PsychotropicControl::class);
    }

    public function invoiceCounts(): HasMany
    {
        return $this->hasMany(InvoiceCount::class);
    }


    public function saleCounts()
    {
        return $this->hasMany(SaleCount::class);
    }

    /**
     * Un producto puede estar asignado a muchos empleados.
     * Un empleado puede tener asignados muchos productos.
     */
    public function employees(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'employee_product')
            ->withTimestamps();
    }

    /**
     * =================================================================================================
     * ACCESORES Y MUTADORES
     * =================================================================================================
     */

    /**
     * Helper param obtener el mejor descuento disponible.
     */
    public function getBestProductDiscount(): ?array
    {
        try {
            $now = now();

            // 1. Individual Offer
            $individualOffer = $this->individualOffers()
                ->where('start_date', '<=', $now)
                ->where('end_date', '>=', $now)
                ->orderByDesc('discount_percent')
                ->first();

            $indPercent = $individualOffer ? (float) $individualOffer->discount_percent : 0;

            // 2. Expiration Offer (Dynamic)
            $expPercent = 0;
            $expirationOffer = null;
            $nextLot = $this->next_expiring_lot;

            if ($nextLot) {
                $monthsToExpiration = $nextLot->months_to_expiration;

                // Find active offers that cover this expiration time (Offer Months >= Lot Months)
                $expirationOffer = \App\Models\ExpirationOffer::where('is_active', true)
                    ->where('months_to_expiration', '>=', $monthsToExpiration)
                    ->whereDoesntHave('excludedProducts', function ($q) {
                        $q->where('product_id', $this->id);
                    })
                    ->orderByDesc('discount_percentage')
                    ->first();

                $expPercent = $expirationOffer ? (float) $expirationOffer->discount_percentage : 0;
            }

            // 3. Category Offer
            $catPercent = 0;
            $categoryOffer = null;

            if ($this->category) {
                $categoryOffer = $this->category->offers()
                    ->where('is_active', true)
                    ->where('start_date', '<=', $now)
                    ->where('end_date', '>=', $now)
                    ->orderByDesc('discount_percentage')
                    ->first();
                $catPercent = $categoryOffer ? (float) $categoryOffer->discount_percentage : 0;
            }

            // Compare logic: Return the highest discount
            $maxPercent = max($indPercent, $expPercent, $catPercent);

            if ($maxPercent <= 0) {
                return null;
            }

            if ($maxPercent === $indPercent) {
                return [
                    'percentage' => $indPercent,
                    'type' => 'Individual',
                    'source_id' => $individualOffer->id
                ];
            } elseif ($maxPercent === $expPercent) {
                return [
                    'percentage' => $expPercent,
                    'type' => 'Expiration',
                    'source_id' => $expirationOffer->id
                ];
            } else {
                return [
                    'percentage' => $catPercent,
                    'type' => 'Category',
                    'source_id' => $categoryOffer->id
                ];
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("[ProductDiscount] Error al calcular mejor descuento para producto {$this->id}: {$e->getMessage()}");
            return null;
        }
    }

    public function getDiscountPercentageAttribute()
    {
        $best = $this->getBestProductDiscount();
        return $best ? $best['percentage'] : 0;
    }

    public function getDiscountTypeAttribute()
    {
        $best = $this->getBestProductDiscount();
        return $best ? $best['type'] : null;
    }

    public function getDiscountSourceIdAttribute()
    {
        $best = $this->getBestProductDiscount();
        return $best ? $best['source_id'] : null;
    }

    /**
     * Accesor para obtener los detalles formateados del producto.
     * Combina el ingrediente activo y el nombre del laboratorio.
     */
    public function getFormattedDetailsAttribute(): string
    {
        return $this->active_ingredient . ($this->laboratory ? ' - ' . $this->laboratory->name : '');
    }

    /**
     * Método auxiliar para obtener la tasa de cambio de un servicio.
     * Utiliza el servicio `ResourceService` para obtener la tasa de cambio.
     */
    protected function getServiceExchangeRate(string $currencyCode): float
    {
        $resourceService = app(ResourceService::class);
        return $resourceService->getExchangeRate($currencyCode);
    }

    protected function priceBs(): Attribute
    {
        return Attribute::make(
            get: fn() => round($this->sale_price * $this->getServiceExchangeRate('BS'), 2),
        );
    }

    /**
     * Accesor para el precio en Pesos Colombianos (COP).
     * Si existe un precio designado exacto en COP, lo retorna directamente sin redondeos; de lo contrario calcula con la tasa activa.
     */
    protected function priceCop(): Attribute
    {
        return Attribute::make(
            get: function () {
                $designatedCop = $this->attributes['designated_price_cop'] ?? null;
                if ($designatedCop !== null && (float) $designatedCop > 0) {
                    return (float) round((float) $designatedCop);
                }

                return ceil($this->sale_price * $this->getServiceExchangeRate('COP') / 100) * 100;
            },
        );
    }

    protected function salePriceCop(): Attribute
    {
        return Attribute::make(
            get: function () {
                $designatedCop = $this->attributes['designated_price_cop'] ?? null;
                if ($designatedCop !== null && (float) $designatedCop > 0) {
                    return (float) round((float) $designatedCop);
                }

                return ceil($this->sale_price * $this->getServiceExchangeRate('COP') / 100) * 100;
            },
        );
    }

    protected function unitCostCop(): Attribute
    {
        return Attribute::make(
            get: fn() => ceil($this->unit_cost * $this->getServiceExchangeRate('COP') / 100) * 100,
        );
    }

    /**
     * Mutador para el atributo 'name'.
     * Convierte el nombre a mayúsculas antes de guardarlo en la base de datos.
     */
    public function setNameAttribute($value): void
    {
        $this->attributes['name'] = Str::upper($value);
    }

    /**
     * Obtener la fecha de expiración más próxima del producto
     */
    public function getNextExpirationAttribute()
    {
        $nextLot = $this->lots()
            ->withStock()
            ->orderBy('expiration_date')
            ->first();

        return $nextLot ? $nextLot->expiration_date : null;
    }

    /**
     * Obtener el lote con la fecha de expiración más próxima
     */
    public function getNextExpiringLotAttribute()
    {
        return $this->lots()
            ->withStock()
            ->orderBy('expiration_date')
            ->first();
    }

    /**
     * Obtener todos los lotes con stock disponibles, ordenados por expiración
     */
    public function getAvailableLotsAttribute()
    {
        return $this->lots()
            ->withStock()
            ->orderBy('expiration_date')
            ->get();
    }

    /**
     * Verificar si el producto tiene stock disponible
     */
    public function getHasStockAttribute(): bool
    {
        return $this->stock > 0;
    }

    /**
     * Obtener el stock total disponible
     */
    /**
     * Obtener las ubicaciones únicas de los lotes del producto.
     */
    public function getIsChronicAttribute($value): bool
    {
        return (bool) $value;
    }

    public function getTreatmentDurationDaysAttribute($value): int
    {
        return (int) ($value ?: 30);
    }

        public function getLotLocationsAttribute(): array
    {
        $locations = [];
        if ($this->relationLoaded('lots')) {
            $locations = $this->lots
                ->pluck('location')
                ->filter(fn($loc) => !empty(trim((string)$loc)))
                ->unique()
                ->values()
                ->toArray();
        } else {
            $locations = $this->lots()
                ->whereNotNull('location')
                ->where('location', '!=', '')
                ->pluck('location')
                ->unique()
                ->values()
                ->toArray();
        }

        return $locations;
    }

    /**
     * Determina si el producto es vendible (tiene PVP > 0 o está marcado como no_pvp).
     */
    public function isSellable(): bool
    {
        return (bool) $this->no_pvp || (float) ($this->sale_price ?? 0) > 0;
    }

    /**
     * Mensaje estándar cuando un producto no tiene precio de venta configurado.
     */
    public function unsellableMessage(): string
    {
        return "El producto '{$this->name}' no tiene precio de venta configurado.";
    }
}
