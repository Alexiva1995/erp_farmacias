<?php

namespace App\Models;

use App\Enums\QuotationStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Quotation extends Model
{
    use HasFactory;

    /**
     * La tabla asociada con el modelo.
     *
     * @var string
     */
    protected $table = 'quotations';

    /**
     * Los atributos que se pueden asignar masivamente.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'currency',            // Moneda de la cotización
        'tax_exempt',          // Indica si la cotización está exenta de impuestos
        'vat',                 // Valor del IVA aplicado
        'total',               // Monto total de la cotización
        'status',              // Estado del ciclo de vida (open, in_checkout, completed, cancelled, expired)
        'created_by',          // ID del usuario que creó la cotización
        'client_id',           // ID cliente al que pertenece la cotización
        'order_id',            // ID de la orden vinculada en TPV
        'locked_by',           // ID del usuario que tomó la cotización en caja
        'locked_at',           // Fecha/hora de bloqueo en caja
        'completed_at',        // Fecha/hora en que se cobró
        'cancelled_at',        // Fecha/hora de anulación
        'parent_quotation_id', // ID de la cotización origen cuando es un complemento
        'notes',               // Observaciones opcionales
    ];

    /**
     * Conversiones de atributos.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'status' => QuotationStatus::class,
        'locked_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    /**
     * Normaliza la moneda para almacenamiento en base de datos.
     */
    public static function normalizeCurrencyForDb(?string $currency): string
    {
        $upper = strtoupper(trim((string) $currency));

        return match ($upper) {
            'BS', 'VES', 'BS.' => 'Bs',
            'COP' => 'COP',
            default => 'USD',
        };
    }

    /**
     * Normaliza la moneda para el frontend/TPV (siempre en mayúsculas).
     */
    public static function normalizeCurrencyForApi(?string $currency): string
    {
        $upper = strtoupper(trim((string) $currency));

        return match ($upper) {
            'BS', 'VES', 'BS.' => 'BS',
            'COP' => 'COP',
            default => 'USD',
        };
    }

    /**
     * Define la relación: Una cotización pertenece a un creador (usuario).
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Define la relación: Una cotización tiene muchos productos de cotización.
     */
    public function products(): HasMany
    {
        return $this->hasMany(QuotationProduct::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    /**
     * Orden del TPV asociada a esta cotización.
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * Usuario que mantiene tomada la cotización en caja.
     */
    public function lockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    /**
     * Cotización padre si esta es un complemento de una cobrada previamente.
     */
    public function parentQuotation(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_quotation_id');
    }

    /**
     * Cotizaciones complementarias creadas a partir de esta.
     */
    public function childQuotations(): HasMany
    {
        return $this->hasMany(self::class, 'parent_quotation_id');
    }
}
