<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\ExchangeRate;
use App\Services\Resources\ResourceService;
use Illuminate\Support\Facades\DB;

class Order extends Model
{
    use HasFactory;

    const PENDING = 'Pending';
    const ABANDONED = 'Abandoned';
    const RESERVED = 'Reserved';
    const CLOSED = 'closed';
    const CANCELLED = 'Cancelled';
    const COMPLETED = 'Completed';

    protected $fillable = [
        'client_id',
        'seller_id',
        'cash_closing_id',
        'total_amount',
        'money_returns',
        'change_delivered_usd',
        'change_delivered_cop',
        'change_delivered_bs',
        'change_rounding_surplus_usd',
        'currency',
        'total_cost',
        'taxable_base',
        'spe_surcharge_rate',
        'spe_surcharge_amount',
        'order_date',
        'status',
        'has_multiple_currencies',
        'payment_methods',
        'usd_conversion',
        'total_amount_usd',
        'dining_table_id',
        'parent_order_id',
        'quotation_id',
        'quoted_by',
        'guests_count',
        'service_charge_percentage',
        'service_charge_amount',
        'service_charge_amount_usd',
        'pre_bill_printed_at',
        'b2b_workflow_status',
        'delivery_route_id',
        'packages_count',
        'cold_boxes_count',
        'assigned_picker_id',
        'assigned_checker_id',
        'parent_b2b_order_id',
        'credit_term_days',
        'applied_coupon_code',
    ];

    protected $casts = [
        'payment_methods' => 'array',
        'money_returns' => 'decimal:2',
        'change_delivered_usd' => 'decimal:2',
        'change_delivered_cop' => 'decimal:2',
        'change_delivered_bs' => 'decimal:2',
        'change_rounding_surplus_usd' => 'decimal:2',
        'has_multiple_currencies' => 'boolean',
        'order_date' => 'datetime',
        'taxable_base' => 'decimal:2',
        'spe_surcharge_rate' => 'decimal:2',
        'spe_surcharge_amount' => 'decimal:2',
        'guests_count' => 'integer',
        'service_charge_percentage' => 'decimal:2',
        'service_charge_amount' => 'decimal:2',
        'service_charge_amount_usd' => 'decimal:2',
        'pre_bill_printed_at' => 'datetime',
        'packages_count' => 'integer',
        'cold_boxes_count' => 'integer',
        'credit_term_days' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (Order $order): void {
            if (empty($order->order_date)) {
                $order->order_date = now();
            }
        });
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function seller()
    {
        return $this->belongsTo(User::class);
    }

    public function quotation()
    {
        return $this->belongsTo(Quotation::class, 'quotation_id');
    }

    public function quotedBy()
    {
        return $this->belongsTo(User::class, 'quoted_by');
    }

    public function cashClosing()
    {
        return $this->belongsTo(CashClosing::class);
    }

    public function credit()
    {
        return $this->hasOne(Credit::class);
    }

    public function fiscalHistory()
    {
        return $this->hasOne(FiscalHistory::class);
    }

    public function returns()
    {
        return $this->hasMany(ReturnEntry::class);
    }

    public function details()
    {
        return $this->hasMany(OrderDetail::class);
    }

    public function inventoryMovements()
    {
        return $this->hasMany(InventoryMovement::class);
    }

    public function psychotropicControls()
    {
        return $this->hasMany(PsychotropicControl::class);
    }


    /**
     * Accesor para limpiar pagos corruptos en tiempo de ejecución
     */
    public function getPaymentMethodsAttribute($value)
    {
        $data = is_array($value) ? $value : json_decode($value, true);

        if (empty($data) || !is_array($data)) {
            return [];
        }
        return array_values(array_filter($data, function ($payment) {
            return is_array($payment) &&
                isset($payment['amount']) &&
                !is_null($payment['amount']) &&
                $payment['amount'] > 0;
        }));
    }


    public function updateTotals()
    {
        return $this->recalculateTotals();
    }

    public function recalculateTotals()
    {
        // Recalcular promociones generales antes de sumar los totales
        app(\App\Services\Order\OrderActionService::class)->applyGeneralPromotions($this);

        // Sumamos (precio unitario * cantidad) de los detalles vinculados incluyendo IVA en productos o platos gravados
        $withRelations = ['product:id,iva'];
        if (\Illuminate\Support\Facades\Schema::hasTable('dishes')) {
            $dishColumns = ['id'];
            if (\Illuminate\Support\Facades\Schema::hasColumn('dishes', 'iva')) {
                $dishColumns[] = 'iva';
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('dishes', 'tax_rate')) {
                $dishColumns[] = 'tax_rate';
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('dishes', 'designated_price')) {
                $dishColumns[] = 'designated_price';
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('dishes', 'designated_price_cop')) {
                $dishColumns[] = 'designated_price_cop';
            }
            $withRelations[] = 'dish:' . implode(',', $dishColumns);
        }

        $details = $this->details()->with($withRelations)->get();
        $newTotal = 0;
        $totalCost = 0;

        $isCopOrder = strtoupper((string)$this->currency) === 'COP';
        $copRate = 0.0;
        if ($isCopOrder) {
            $copRate = (float) (app(ResourceService::class)->getExchangeRate('COP') ?: 1);
        }

        foreach ($details as $detail) {
            $qty = (float) ($detail->quantity ?? 0);
            $price = (float) ($detail->price ?? 0);
            $unitCost = (float) ($detail->unit_cost ?? 0);

            // Blindaje: si la orden es en COP pero el detalle tiene precio unitario en USD
            if ($isCopOrder && $copRate > 1 && $price < 100) {
                $designatedCop = $detail->product_type === 'dish' ? (float) ($detail->dish?->designated_price_cop ?? 0) : 0;
                if ($designatedCop > 0) {
                    $baseUsd = (float) ($detail->dish?->designated_price ?? 0);
                    $unitUsd = (float) ($detail->unit_price_usd ?? 0);
                    $extraUsd = max(0.0, $unitUsd - $baseUsd);
                    $extraCop = $extraUsd > 0 ? (ceil(round($extraUsd * $copRate) / 100) * 100) : 0.0;
                    $price = $designatedCop + $extraCop;
                } else {
                    $unitUsd = (float) ($detail->unit_price_usd ?? 0);
                    if ($unitUsd > 0) {
                        $price = ceil(($unitUsd * $copRate) / 100) * 100;
                    } elseif ($price > 0) {
                        $price = ceil(($price * $copRate) / 100) * 100;
                    }
                }
            }
            
            $isTaxable = false;
            $taxRatePct = 16.0;

            if ($detail->product_type === 'dish') {
                if ($detail->dish && (bool) ($detail->dish->iva ?? false)) {
                    $isTaxable = true;
                    $taxRatePct = (float) ($detail->dish->tax_rate ?? 16.0);
                }
            } elseif ($detail->product_type !== 'court') {
                if ((int) ($detail->product?->iva ?? 0) === 1) {
                    $isTaxable = true;
                    $taxRatePct = 16.0;
                }
            }

            $lineSubtotal = $price * $qty;
            $lineIva = $isTaxable ? ($lineSubtotal * ($taxRatePct / 100)) : 0;

            $newTotal += ($lineSubtotal + $lineIva);
            $totalCost += ($unitCost * $qty);
        }

        // Redondeo específico para COP al total (no por unidad) para evitar discrepancias
        if (strtoupper($this->currency) === 'COP') {
            $newTotal = ceil($newTotal / 100) * 100;
        } else {
            $newTotal = round($newTotal, 2);
        }

        $totalUsd = 0;
        if (strtoupper($this->currency) === 'USD') {
            $totalUsd = $newTotal;
        } else {
            // Buscamos la tasa de cambio más reciente para la moneda de la orden
            $exchangeRate = ExchangeRate::where('currency_code', $this->currency)
                ->latest()
                ->first();
            if ($exchangeRate && $exchangeRate->rate > 0) {
                $totalUsd = $newTotal / $exchangeRate->rate;
            }
        }

        $this->update([
            'total_amount' => $newTotal,
            'total_amount_usd' => $totalUsd,
            'total_cost' => $totalCost,
        ]);
    }

    public function diningTable()
    {
        return $this->belongsTo(DiningTable::class, 'dining_table_id');
    }

    public function parentOrder()
    {
        return $this->belongsTo(Order::class, 'parent_order_id');
    }

    public function childOrders()
    {
        return $this->hasMany(Order::class, 'parent_order_id');
    }

    public function deliveryRoute()
    {
        return $this->belongsTo(DeliveryRoute::class, 'delivery_route_id');
    }

    public function parentB2BOrder()
    {
        return $this->belongsTo(Order::class, 'parent_b2b_order_id');
    }

    public function childB2BOrders()
    {
        return $this->hasMany(Order::class, 'parent_b2b_order_id');
    }

    public function picker()
    {
        return $this->belongsTo(User::class, 'assigned_picker_id');
    }

    public function checker()
    {
        return $this->belongsTo(User::class, 'assigned_checker_id');
    }
}
