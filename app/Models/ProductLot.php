<?php

namespace App\Models;

use App\Enums\ProductLotStatusEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductLot extends Model
{
    use HasFactory;

    /**
     * El nombre de la tabla asociada con el modelo.
     *
     * @var string
     */
    protected $table = 'product_lots';

    /**
     * Los atributos que son asignables masivamente.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'product_id',
        'product_variant_id',
        'supplier_id',
        'invoice_id',
        'lot_number',
        'expiration_date',
        'quantity',
        'location',
        'status',
        'status_reason',
        'unit_cost',
        'amount_usd',
    ];

    /**
     * Los atributos que deben ser convertidos a tipos nativos.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'expiration_date' => 'datetime',
        'quantity' => 'float',
        'status' => 'string',
    ];

    /**
     * Normaliza alias como due_date y convierte cadenas vacías en null para expiration_date.
     */
    public function fill(array $attributes)
    {
        if (empty($attributes['expiration_date']) && !empty($attributes['due_date'])) {
            $attributes['expiration_date'] = $attributes['due_date'];
        }

        if (array_key_exists('expiration_date', $attributes) && is_string($attributes['expiration_date']) && trim($attributes['expiration_date']) === '') {
            $attributes['expiration_date'] = null;
        }

        return parent::fill($attributes);
    }

    /**
     * Garantiza valores por defecto en inserción incluso si se ejecuta dentro de withoutEvents().
     */
    protected function performInsert(Builder $query): bool
    {
        if (array_key_exists('expiration_date', $this->attributes) && is_string($this->attributes['expiration_date']) && trim($this->attributes['expiration_date']) === '') {
            $this->attributes['expiration_date'] = null;
        }
        if (empty($this->attributes['lot_number'])) {
            $this->attributes['lot_number'] = 'LOT-INICIAL';
        }
        if (empty($this->attributes['status'])) {
            $this->attributes['status'] = ProductLotStatusEnum::AVAILABLE->value;
        }

        return parent::performInsert($query);
    }

    /**
     * =================================================================================================
     * RELACIONES
     * =================================================================================================
     */

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function statusLogs(): HasMany
    {
        return $this->hasMany(ProductLotStatusLog::class, 'product_lot_id')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    public function expirations()
    {
        return $this->hasMany(Expiration::class, 'product_lot_id');
    }

    public function productCounts()
    {
        return $this->hasMany(ProductCount::class);
    }

    public function inventoryMovements()
    {
        return $this->hasMany(InventoryMovement::class);
    }

    /**
     * Nueva relación: Muchos a muchos con ExpirationOffer
     */
    public function expirationOffers(): BelongsToMany
    {
        return $this->belongsToMany(
            ExpirationOffer::class,
            'expiration_offer_product_lot',
            'product_lot_id',
            'expiration_offer_id'
        )->withTimestamps();
    }

    /**
     * Accesor para verificar si el lote está vencido por fecha o estado.
     */
    public function getIsExpiredAttribute(): bool
    {
        if ($this->status === ProductLotStatusEnum::EXPIRED->value) {
            return true;
        }

        if (!$this->expiration_date) {
            return false;
        }

        return $this->expiration_date->copy()->startOfDay()->lt(now()->startOfDay());
    }

    /**
     * Accesor para verificar si el lote está próximo a expirar
     */
    public function getIsExpiringSoonAttribute(): bool
    {
        if (!$this->expiration_date) {
            return false;
        }

        return $this->months_to_expiration <= 6; // Considerar próximo a expirar si tiene 6 meses o menos
    }

    /**
     * Accesor para obtener meses hasta la expiración
     */
    public function getMonthsToExpirationAttribute(): int
    {
        if (!$this->expiration_date) {
            return 999; // Valor alto para lotes sin fecha de expiración
        }

        $now = now();
        $diffMonths = ($this->expiration_date->year - $now->year) * 12 + $this->expiration_date->month - $now->month + 1;
        return max(1, $diffMonths);
    }

    /**
     * Scope para lotes que expiran en X meses
     */
    public function scopeExpiringInMonths($query, $months)
    {
        $monthsInt = (int) $months;
        $startDate = now()->startOfMonth()->toDateString();
        $endDate = now()->startOfMonth()->addMonths($monthsInt - 1)->endOfMonth()->toDateString();

        return $query->whereNotNull('expiration_date')
            ->whereBetween('expiration_date', [$startDate, $endDate]);
    }

    /**
     * Scope para lotes con stock disponible
     */
    public function scopeWithStock($query)
    {
        return $query->where('quantity', '>', 0);
    }

    /**
     * Scope para lotes sin ofertas activas
     */
    public function scopeWithoutActiveOffers($query)
    {
        return $query->whereDoesntHave('expirationOffers', function ($q) {
            $q->where('is_active', true);
        });
    }

    /**
     * Scope para lotes disponibles para la venta.
     */
    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where('product_lots.status', ProductLotStatusEnum::AVAILABLE->value)
                ->orWhereNull('product_lots.status');
        });
    }

    /**
     * Scope para lotes bloqueados en cuarentena o retirados del mercado.
     */
    public function scopeQuarantinedOrRecalled(Builder $query): Builder
    {
        return $query->whereIn('product_lots.status', [
            ProductLotStatusEnum::QUARANTINE->value,
            ProductLotStatusEnum::RECALLED->value,
        ]);
    }

    /**
     * Scope para filtrar lotes por un estado específico.
     */
    public function scopeByStatus(Builder $query, string $status): Builder
    {
        return $query->where('product_lots.status', $status);
    }

    /**
     * Indica si el lote está disponible para la venta normal.
     */
    public function isAvailableForSale(): bool
    {
        $status = $this->status ?: ProductLotStatusEnum::AVAILABLE->value;

        return $status === ProductLotStatusEnum::AVAILABLE->value;
    }

    /**
     * Indica si el lote se encuentra en cuarentena o retirado.
     */
    public function isQuarantinedOrRecalled(): bool
    {
        return in_array($this->status, [
            ProductLotStatusEnum::QUARANTINE->value,
            ProductLotStatusEnum::RECALLED->value,
        ], true);
    }
}
